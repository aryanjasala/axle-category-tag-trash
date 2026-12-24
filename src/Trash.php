<?php
/**
 * Storage for trashed terms.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps each trashed term as a hidden post with its snapshot in post meta.
 */
final class Trash implements Service {

	public const POST_TYPE    = 'axle_ctt_item';
	public const SNAPSHOT_KEY = '_axle_category_tag_trash_snapshot';
	public const TAXONOMY_KEY = '_axle_category_tag_trash_taxonomy';
	public const TERM_KEY     = '_axle_category_tag_trash_term_id';
	public const OBJECTS_KEY  = '_axle_category_tag_trash_objects';
	public const FALLBACK_KEY = '_axle_category_tag_trash_fallback';
	public const STATE_KEY    = '_axle_category_tag_trash_restore_state';
	public const GAINED_KEY   = '_axle_category_tag_trash_merge_gained';
	public const MERGE_KEY    = '_axle_category_tag_trash_merge';

	/**
	 * What a deleted product attribute was, on its own trash item.
	 */
	public const ATTRIBUTE_KEY = '_axle_category_tag_trash_attribute';

	/**
	 * On a trashed term: the trash item of the attribute that took it along.
	 */
	public const PARENT_KEY = '_axle_category_tag_trash_parent';

	/**
	 * Cron hook that keeps deleting the terms of a big attribute for good.
	 */
	public const ATTRIBUTE_DELETE_HOOK = 'axle_category_tag_trash_delete_attribute';

	/**
	 * Post status of an attribute item whose terms are still being deleted for good.
	 */
	public const STATUS_DELETING = 'private';

	/**
	 * Terms of an attribute deleted for good per request or cron run.
	 */
	private const ATTRIBUTE_BATCH = 500;

	/**
	 * Post status of an item in the trash.
	 */
	public const STATUS_TRASHED = 'publish';

	/**
	 * Post status of an item whose objects are being re-attached in the background.
	 */
	public const STATUS_RESTORING = 'pending';

	/**
	 * Post status of a merge that is still moving objects to the target term.
	 */
	public const STATUS_MERGING = 'draft';

	/**
	 * Most items find() returns at once.
	 */
	public const MAX_PER_PAGE = 500;

	/**
	 * Bytes of meta written to a new item by one query. Stays well under MySQL's smallest default packet.
	 */
	private const INSERT_BYTES = 524288;

	/**
	 * Attribute items that terms trashed now are filed under, by taxonomy.
	 *
	 * @var array<string, int>
	 */
	private array $parents = array();

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up storage.
	 *
	 * @param Settings $settings Saved settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Registers the hidden post type.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( self::ATTRIBUTE_DELETE_HOOK, array( $this, 'continue_deleting_attribute' ) );
	}

	/**
	 * Registers the post type that holds trashed terms.
	 */
	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'            => __( 'Category & Tag Trash', 'axle-category-tag-trash' ),
				'public'           => false,
				'show_ui'          => false,
				'rewrite'          => false,
				'query_var'        => false,
				'can_export'       => false,
				'supports'         => array( 'title', 'author' ),
				// Deleting the user who deleted a term must not take the term with it.
				'delete_with_user' => false,
			)
		);
	}

	/**
	 * Saved settings.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Taxonomies whose deleted terms are kept.
	 *
	 * Only taxonomies people manage on a screen. Menus are excluded because
	 * deleting a menu removes its items before the menu term itself.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public function supports( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );
		$keep   = $object && $object->show_ui && 'nav_menu' !== $taxonomy;

		/**
		 * Filters whether deleted terms of a taxonomy go to Axle Category & Tag Trash.
		 *
		 * @param bool   $keep     Whether to keep deleted terms.
		 * @param string $taxonomy Taxonomy name.
		 */
		return (bool) apply_filters( 'axle_category_tag_trash_supports_taxonomy', $keep, $taxonomy );
	}

	/**
	 * Whether deleted product attributes are kept: whether WooCommerce is running.
	 *
	 * @return bool
	 */
	public function supports_attributes(): bool {
		return function_exists( 'wc_delete_attribute' );
	}

	/**
	 * Stores a snapshot.
	 *
	 * Called before WordPress deletes the term, once per term of a bulk delete, so
	 * it takes as few queries as it can: the post, then all its meta in one insert.
	 *
	 * @param Snapshot $snapshot Deleted term.
	 * @return int Trash item ID, or 0 on failure.
	 */
	public function add( Snapshot $snapshot ): int {
		$item_id = $this->insert_item( $snapshot->name );
		if ( ! $item_id ) {
			return 0;
		}

		$rows = array(
			array( self::SNAPSHOT_KEY, maybe_serialize( $snapshot->to_array() ) ),
			array( self::TAXONOMY_KEY, $snapshot->taxonomy ),
			array( self::TERM_KEY, (string) $snapshot->term_id ),
		);
		if ( isset( $this->parents[ $snapshot->taxonomy ] ) ) {
			$rows[] = array( self::PARENT_KEY, (string) $this->parents[ $snapshot->taxonomy ] );
		}
		foreach ( $snapshot->object_chunks as $chunk ) {
			$rows[] = array( self::OBJECTS_KEY, $chunk );
		}
		foreach ( $snapshot->fallback_chunks as $chunk ) {
			$rows[] = array( self::FALLBACK_KEY, $chunk );
		}

		if ( ! $this->insert_meta( $item_id, $rows ) ) {
			// Better no item than one that would restore half a term.
			wp_delete_post( $item_id, true );
			return 0;
		}

		return $item_id;
	}

	/**
	 * Files terms trashed from now on under an attribute item. 0 stops it.
	 *
	 * @param string $taxonomy  Attribute taxonomy.
	 * @param int    $parent_id Trash item of the attribute.
	 */
	public function file_under( string $taxonomy, int $parent_id ): void {
		if ( $parent_id ) {
			$this->parents[ $taxonomy ] = $parent_id;
		} else {
			unset( $this->parents[ $taxonomy ] );
		}
	}

	/**
	 * Creates the hidden post of a trashed term.
	 *
	 * Skips the lookups core does to keep addresses unique, which a post that has
	 * no address does not need.
	 *
	 * @param string $name Term name.
	 * @return int Post ID, or 0 on failure.
	 */
	private function insert_item( string $name ): int {
		$slug        = uniqid( 'axle-ctt-', true );
		$slug        = str_replace( '.', '-', $slug );
		$keep_slug   = static function ( $override, $wanted, $post_id, $status, $type ) {
			return self::POST_TYPE === $type ? $wanted : $override;
		};
		$skip_suffix = static function ( $add, $post_name ) use ( $slug ) {
			return $post_name === $slug ? false : $add;
		};
		// Only posts of type "post" count towards this cache, and ours never are.
		$authors = has_action( 'transition_post_status', '__clear_multi_author_cache' );

		add_filter( 'pre_wp_unique_post_slug', $keep_slug, 10, 5 );
		add_filter( 'add_trashed_suffix_to_trashed_posts', $skip_suffix, 10, 2 );
		if ( false !== $authors ) {
			remove_action( 'transition_post_status', '__clear_multi_author_cache', (int) $authors );
		}

		$item_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => self::STATUS_TRASHED,
				'post_title'  => wp_slash( $name ),
				'post_name'   => $slug,
				// Given, or core writes one with a second query.
				'guid'        => 'urn:' . $slug,
				'post_author' => get_current_user_id(),
			),
			true
		);

		remove_filter( 'pre_wp_unique_post_slug', $keep_slug, 10 );
		remove_filter( 'add_trashed_suffix_to_trashed_posts', $skip_suffix, 10 );
		if ( false !== $authors ) {
			add_action( 'transition_post_status', '__clear_multi_author_cache', (int) $authors );
		}

		return is_wp_error( $item_id ) ? 0 : (int) $item_id;
	}

	/**
	 * Writes the meta of a new item with as few queries as its size allows.
	 *
	 * @param int                                     $item_id Trash item ID.
	 * @param array<int, array{0: string, 1: string}> $rows Key and stored value, in order.
	 * @return bool Whether every row was stored.
	 */
	private function insert_meta( int $item_id, array $rows ): bool {
		$batch = array();
		$bytes = 0;
		$ok    = true;

		foreach ( $rows as $index => $row ) {
			$batch[] = $row;
			$bytes  += strlen( $row[1] );
			if ( $bytes >= self::INSERT_BYTES || count( $rows ) - 1 === $index ) {
				$ok    = $this->insert_rows( $item_id, $batch ) && $ok;
				$batch = array();
				$bytes = 0;
			}
		}

		wp_cache_delete( $item_id, 'post_meta' );

		return $ok;
	}

	/**
	 * Inserts some meta rows, one at a time if the database refuses them together.
	 *
	 * @param int                                     $item_id Trash item ID.
	 * @param array<int, array{0: string, 1: string}> $rows Key and stored value.
	 * @return bool
	 */
	private function insert_rows( int $item_id, array $rows ): bool {
		global $wpdb;

		$values = array();
		foreach ( $rows as $row ) {
			array_push( $values, $item_id, $row[0], $row[1] );
		}
		$placeholders = implode( ',', array_fill( 0, count( $rows ), '(%d, %s, %s)' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are built from the row count.
		if ( false !== $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES {$placeholders}", $values ) ) ) {
			return true;
		}

		foreach ( $rows as $row ) {
			// phpcs:disable WordPress.DB.SlowDBQuery -- An insert, not a query by meta.
			$single = array(
				'post_id'    => $item_id,
				'meta_key'   => $row[0],
				'meta_value' => $row[1],
			);
			// phpcs:enable WordPress.DB.SlowDBQuery
			if ( false === $wpdb->insert( $wpdb->postmeta, $single ) ) {
				return false;
			}
		}
		// phpcs:enable

		return true;
	}

	/**
	 * Stores a deleted product attribute. Call file_under() so its terms are linked to it.
	 *
	 * @param array<string, mixed> $attribute id, slug, label, type, order_by, public, taxonomy and product_count.
	 * @return int Trash item ID, or 0 on failure.
	 */
	public function add_attribute( array $attribute ): int {
		$item_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => self::STATUS_TRASHED,
				'post_title'  => wp_slash( (string) $attribute['label'] ),
				'post_author' => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $item_id ) ) {
			return 0;
		}

		update_post_meta( $item_id, self::ATTRIBUTE_KEY, wp_slash( array( 'kind' => 'attribute' ) + $attribute ) );
		update_post_meta( $item_id, self::TAXONOMY_KEY, wp_slash( (string) $attribute['taxonomy'] ) );

		return (int) $item_id;
	}

	/**
	 * The attribute kept in a trash item.
	 *
	 * @param int $item_id Trash item ID.
	 * @return array{id: int, slug: string, label: string, type: string, order_by: string, public: int, taxonomy: string, product_count: int}|null Null when the item is not an attribute.
	 */
	public function attribute( int $item_id ): ?array {
		if ( self::POST_TYPE !== get_post_type( $item_id ) ) {
			return null;
		}

		$data = get_post_meta( $item_id, self::ATTRIBUTE_KEY, true );
		if ( ! is_array( $data ) || empty( $data['slug'] ) || empty( $data['taxonomy'] ) ) {
			return null;
		}

		return array(
			'id'            => (int) ( $data['id'] ?? 0 ),
			'slug'          => (string) $data['slug'],
			'label'         => (string) ( $data['label'] ?? $data['slug'] ),
			'type'          => (string) ( $data['type'] ?? 'select' ),
			'order_by'      => (string) ( $data['order_by'] ?? 'menu_order' ),
			'public'        => (int) ( $data['public'] ?? 0 ),
			'taxonomy'      => (string) $data['taxonomy'],
			'product_count' => (int) ( $data['product_count'] ?? 0 ),
		);
	}

	/**
	 * Lets the terms of an attribute item show in the list on their own again.
	 *
	 * @param int $parent_id Trash item of the attribute.
	 */
	public function unlink_children( int $parent_id ): void {
		delete_metadata( 'post', 0, self::PARENT_KEY, (string) $parent_id, true );
	}

	/**
	 * Trashed terms filed under an attribute item, oldest first.
	 *
	 * @param int $parent_id Trash item of the attribute.
	 * @param int $limit     Most to return, -1 for all.
	 * @return int[]
	 */
	public function children( int $parent_id, int $limit = -1 ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => self::STATUS_TRASHED,
					'numberposts' => $limit,
					'fields'      => 'ids',
					'orderby'     => 'ID',
					'order'       => 'ASC',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Small, private post type.
					'meta_key'    => self::PARENT_KEY,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'meta_value'  => (string) $parent_id,
				)
			)
		);
	}

	/**
	 * Number of trashed terms filed under an attribute item.
	 *
	 * @param int $parent_id Trash item of the attribute.
	 * @return int
	 */
	public function count_children( int $parent_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count over meta, no API for it.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = %s",
				self::PARENT_KEY,
				(string) $parent_id,
				self::POST_TYPE
			)
		);
	}

	/**
	 * The newest trashed attribute with a taxonomy name.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return int Trash item ID, or 0.
	 */
	public function find_attribute( string $taxonomy ): int {
		$found = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => self::STATUS_TRASHED,
				'numberposts' => 1,
				'fields'      => 'ids',
				'orderby'     => 'ID',
				'order'       => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small, private post type.
				'meta_query'  => array(
					array(
						'key'     => self::ATTRIBUTE_KEY,
						'compare' => 'EXISTS',
					),
					array(
						'key'   => self::TAXONOMY_KEY,
						'value' => $taxonomy,
					),
				),
			)
		);

		return (int) ( $found[0] ?? 0 );
	}

	/**
	 * Deletes an attribute item and its terms for good.
	 *
	 * A big attribute is finished through WP-Cron, and leaves the list at once.
	 *
	 * @param int $parent_id Trash item of the attribute.
	 * @return bool
	 */
	private function delete_attribute( int $parent_id ): bool {
		$children = $this->children( $parent_id, self::ATTRIBUTE_BATCH );
		foreach ( $children as $child_id ) {
			$this->delete( $child_id );
		}

		if ( count( $children ) === self::ATTRIBUTE_BATCH && $this->count_children( $parent_id ) ) {
			wp_update_post(
				array(
					'ID'          => $parent_id,
					'post_status' => self::STATUS_DELETING,
				)
			);
			if ( ! wp_next_scheduled( self::ATTRIBUTE_DELETE_HOOK, array( $parent_id ) ) ) {
				wp_schedule_single_event( time(), self::ATTRIBUTE_DELETE_HOOK, array( $parent_id ) );
			}
			return true;
		}

		// Anything left, such as a term being restored right now, stands on its own.
		$this->unlink_children( $parent_id );

		return $this->remove( $parent_id );
	}

	/**
	 * Cron callback: keeps deleting a big attribute.
	 *
	 * @param int $parent_id Trash item of the attribute.
	 */
	public function continue_deleting_attribute( $parent_id ): void {
		if ( $this->attribute( (int) $parent_id ) && self::STATUS_DELETING === get_post_status( (int) $parent_id ) ) {
			$this->delete_attribute( (int) $parent_id );
		}
	}

	/**
	 * Packed chunks of a trash item's objects, oldest first.
	 *
	 * Reads one page of meta rows at a time, so a term on a million posts is
	 * never loaded into memory at once.
	 *
	 * @param int      $item_id  Trash item ID.
	 * @param Snapshot $snapshot The item's snapshot.
	 * @param string   $key      OBJECTS_KEY or FALLBACK_KEY.
	 * @param int      $offset   Chunks to skip.
	 * @param int      $limit    Chunks to return.
	 * @return string[]
	 */
	public function chunks( int $item_id, Snapshot $snapshot, string $key, int $offset, int $limit ): array {
		global $wpdb;

		if ( ! $this->chunk_count( $item_id, $key ) ) {
			if ( self::GAINED_KEY === $key ) {
				return array();
			}
			// Saved by 1.1.0 or earlier, with the objects inside the snapshot.
			$legacy = self::OBJECTS_KEY === $key ? $snapshot->legacy_object_chunks() : $snapshot->legacy_fallback_chunks();
			return array_slice( $legacy, $offset, $limit );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged read of rows that are read once, during a restore.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT %d OFFSET %d",
				$item_id,
				$key,
				$limit,
				$offset
			)
		);

		return array_map( 'strval', $rows );
	}

	/**
	 * Which of some objects got the default term from a term deleted after this item's one, and still in the trash.
	 *
	 * @param int    $item_id    Trash item ID. Later deletes have higher IDs.
	 * @param string $taxonomy   Taxonomy name.
	 * @param int[]  $object_ids Objects to look for.
	 * @return int[]
	 */
	public function fallen_since( int $item_id, string $taxonomy, array $object_ids ): array {
		global $wpdb;

		$wanted = array_fill_keys( array_map( 'intval', $object_ids ), true );
		$found  = array();
		$after  = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged read, during a restore only.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.meta_id, m.meta_value FROM {$wpdb->postmeta} m
					INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = %s AND p.post_status IN ( %s, %s )
					INNER JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = %s AND t.meta_value = %s
					WHERE m.meta_key = %s AND m.post_id > %d AND m.meta_id > %d ORDER BY m.meta_id ASC LIMIT 100",
					self::POST_TYPE,
					self::STATUS_TRASHED,
					self::STATUS_RESTORING,
					self::TAXONOMY_KEY,
					$taxonomy,
					self::FALLBACK_KEY,
					$item_id,
					$after
				),
				ARRAY_N
			);

			$rows = (array) $rows;
			$full = 100 === count( $rows );
			foreach ( $rows as $row ) {
				$after = (int) $row[0];
				foreach ( Snapshot::unpack_ids( (string) $row[1] ) as $id ) {
					if ( isset( $wanted[ $id ] ) ) {
						$found[] = $id;
						unset( $wanted[ $id ] );
					}
				}
			}
		} while ( $wanted && $full );

		return $found;
	}

	/**
	 * Number of packed chunk rows stored for a trash item.
	 *
	 * @param int    $item_id Trash item ID.
	 * @param string $key     OBJECTS_KEY or FALLBACK_KEY.
	 * @return int
	 */
	public function chunk_count( int $item_id, string $key ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count of rows read once, during a restore.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $item_id, $key ) );
	}

	/**
	 * Taxonomy of each trash item, in one query.
	 *
	 * @param int[] $item_ids Trash item IDs.
	 * @return array<int, string> Taxonomy name by item ID, in the given order. Items no longer in the trash are left out.
	 */
	public function taxonomies_of( array $item_ids ): array {
		global $wpdb;

		$found = array();
		foreach ( array_chunk( array_values( array_filter( array_map( 'intval', $item_ids ) ) ), 1000 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are built from the chunk size.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = %s
					WHERE pm.meta_key = %s AND pm.post_id IN ( {$placeholders} )",
					array_merge( array( self::POST_TYPE, self::TAXONOMY_KEY ), $chunk )
				),
				ARRAY_N
			);
			// phpcs:enable
			foreach ( $rows as $row ) {
				$found[ (int) $row[0] ] = (string) $row[1];
			}
		}

		$ordered = array();
		foreach ( $item_ids as $item_id ) {
			if ( isset( $found[ (int) $item_id ] ) ) {
				$ordered[ (int) $item_id ] = $found[ (int) $item_id ];
			}
		}

		return $ordered;
	}

	/**
	 * Whether a trash item's objects are still being re-attached in the background.
	 *
	 * @param int $item_id Trash item ID.
	 * @return bool
	 */
	public function is_restoring( int $item_id ): bool {
		return self::STATUS_RESTORING === get_post_status( $item_id );
	}

	/**
	 * Snapshot stored in a trash item.
	 *
	 * @param int $item_id Trash item ID.
	 * @return Snapshot|null
	 */
	public function get( int $item_id ): ?Snapshot {
		if ( self::POST_TYPE !== get_post_type( $item_id ) ) {
			return null;
		}

		$data = get_post_meta( $item_id, self::SNAPSHOT_KEY, true );

		return is_array( $data ) ? Snapshot::from_array( $data ) : null;
	}

	/**
	 * Trash item IDs, newest first.
	 *
	 * @param array $args {
	 *     Optional filters.
	 *
	 *     @type string   $taxonomy   Only this taxonomy.
	 *     @type string[] $taxonomies Only these taxonomies. An empty array finds nothing.
	 *     @type int    $term_id  Only this original term ID.
	 *     @type string $search   Name contains this text.
	 *     @type int    $per_page Items per page, at most MAX_PER_PAGE. Default 100.
	 *     @type int    $page     Page number. Default 1.
	 *     @type string $kind     'terms' (default) finds trashed terms only. 'list' finds what the trash
	 *                            screen shows: one item per deleted attribute, without its terms,
	 *                            unless searching. 'all' finds terms and attributes.
	 * }
	 * @return array{ids: int[], total: int}
	 */
	public function find( array $args = array() ): array {
		if ( isset( $args['taxonomies'] ) && ! array_filter( (array) $args['taxonomies'] ) ) {
			return array(
				'ids'   => array(),
				'total' => 0,
			);
		}

		$meta_query = array();
		if ( ! empty( $args['taxonomies'] ) ) {
			$meta_query[] = array(
				'key'     => self::TAXONOMY_KEY,
				'value'   => array_values( array_map( 'strval', (array) $args['taxonomies'] ) ),
				'compare' => 'IN',
			);
		}
		if ( ! empty( $args['taxonomy'] ) ) {
			$meta_query[] = array(
				'key'   => self::TAXONOMY_KEY,
				'value' => $args['taxonomy'],
			);
		}
		if ( ! empty( $args['term_id'] ) ) {
			$meta_query[] = array(
				'key'   => self::TERM_KEY,
				'value' => (int) $args['term_id'],
			);
		}

		$kind = (string) ( $args['kind'] ?? 'terms' );
		if ( 'terms' === $kind ) {
			$meta_query[] = array(
				'key'     => self::TERM_KEY,
				'compare' => 'EXISTS',
			);
		} elseif ( 'list' === $kind && empty( $args['search'] ) ) {
			$meta_query[] = array(
				'key'     => self::PARENT_KEY,
				'compare' => 'NOT EXISTS',
			);
		}

		$query = new \WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				// Items being restored in the background are no longer in the trash.
				'post_status'    => self::STATUS_TRASHED,
				'fields'         => 'ids',
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'posts_per_page' => max( 1, min( self::MAX_PER_PAGE, (int) ( $args['per_page'] ?? 100 ) ) ),
				'paged'          => $args['page'] ?? 1,
				's'              => $args['search'] ?? '',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small, private post type.
				'meta_query'     => $meta_query,
			)
		);

		return array(
			'ids'   => array_map( 'intval', $query->posts ),
			'total' => (int) $query->found_posts,
		);
	}

	/**
	 * Number of items the trash screen lists per taxonomy. A deleted attribute counts once, whatever its terms.
	 *
	 * @param string|null $context Only taxonomies the current user may use for this kind of access, see Access. Null counts them all.
	 * @return array<string, int>
	 */
	public function count_by_taxonomy( ?string $context = null ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Grouped count, no API for it.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS taxonomy, COUNT(*) AS total FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} parent ON parent.post_id = p.ID AND parent.meta_key = %s
				WHERE p.post_type = %s AND p.post_status = %s AND parent.meta_id IS NULL GROUP BY pm.meta_value",
				self::TAXONOMY_KEY,
				self::PARENT_KEY,
				self::POST_TYPE,
				self::STATUS_TRASHED
			)
		);

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ $row->taxonomy ] = (int) $row->total;
		}

		if ( null !== $context ) {
			$counts = array_intersect_key( $counts, array_flip( Access::filter( array_keys( $counts ), $context ) ) );
		}

		return $counts;
	}

	/**
	 * Taxonomies that have trashed terms and that the current user may use.
	 *
	 * @param string $context Access::LIST, RESTORE, DELETE or MERGE.
	 * @return string[]
	 */
	public function accessible_taxonomies( string $context = Access::LIST ): array {
		return array_keys( $this->count_by_taxonomy( $context ) );
	}

	/**
	 * Most recent trash item for an original term.
	 *
	 * @param int    $term_id  Original term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @return int Trash item ID, or 0.
	 */
	public function find_latest_for_term( int $term_id, string $taxonomy ): int {
		$found = $this->find(
			array(
				'term_id'  => $term_id,
				'taxonomy' => $taxonomy,
				'per_page' => 1,
			)
		);

		return $found['ids'][0] ?? 0;
	}

	/**
	 * Deletes a trash item for good.
	 *
	 * @param int $item_id Trash item ID.
	 * @return bool
	 */
	public function delete( int $item_id ): bool {
		if ( $this->attribute( $item_id ) ) {
			return $this->delete_attribute( $item_id );
		}

		$snapshot = $this->get( $item_id );
		if ( ! $snapshot ) {
			// A damaged item (its snapshot unreadable) can never be restored: let it go,
			// so the daily clean-up and Empty trash are not stuck on it.
			return $this->remove( $item_id );
		}

		/**
		 * Fires before a trashed term is deleted for good: Empty trash, Delete
		 * permanently, or the daily clean-up. Not when it is restored.
		 *
		 * @param int      $item_id  Trash item ID.
		 * @param Snapshot $snapshot What was saved.
		 */
		do_action( 'axle_category_tag_trash_deleted', $item_id, $snapshot );

		return $this->remove( $item_id );
	}

	/**
	 * Removes a trash item without announcing it, once its term is restored.
	 *
	 * @param int $item_id Trash item ID.
	 * @return bool
	 */
	public function remove( int $item_id ): bool {
		return self::POST_TYPE === get_post_type( $item_id ) && (bool) wp_delete_post( $item_id, true );
	}

	/**
	 * Whether the current user may see, restore or delete a trashed term.
	 *
	 * Asks the capabilities of the term's own taxonomy, see Access.
	 *
	 * @param Snapshot $snapshot Trashed term.
	 * @param string   $context  Access::LIST, RESTORE or DELETE.
	 * @return bool
	 */
	public function user_can_manage( Snapshot $snapshot, string $context = Access::LIST ): bool {
		return Access::can( $snapshot->taxonomy, $context );
	}

	/**
	 * The merge saved with a trash item, when the term was merged into another.
	 *
	 * @param int $item_id Trash item ID.
	 * @return array{target_id: int, target_tt_id: int, target_name: string, target_slug: string, moved: int, reparented: array, menu_items: int[], merged_at: int}|null
	 */
	public function merge_info( int $item_id ): ?array {
		$info = get_post_meta( $item_id, self::MERGE_KEY, true );

		return is_array( $info ) && ! empty( $info['target_id'] ) ? $info : null;
	}
}
