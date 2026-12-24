<?php
/**
 * Keeps a deleted WooCommerce product attribute, and puts it back.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Integrations;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Service;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use AryanX\Axle\CategoryTagTrash\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Product attributes.
 *
 * `wc_delete_attribute()` removes the attribute's row, deletes every term and
 * unregisters the taxonomy. The terms are trashed one by one as any term is;
 * this files them under one item for the attribute, so the attribute can be
 * created again first and the terms restored into it.
 */
final class WooAttributes implements Service {

	/**
	 * Products named in the "edited since" note at most.
	 */
	private const EDITED_NAMED = 20;

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Restores the terms.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Deletes that are running: the attribute's trash item, its ID and data, keyed by taxonomy.
	 *
	 * @var array<string, array{item_id: int, attribute: array<string, mixed>}>
	 */
	private array $open = array();

	/**
	 * Products whose terms came back in this request, keyed by ID.
	 *
	 * @var array<int, bool>
	 */
	private array $dirty = array();

	/**
	 * Sets up the integration.
	 *
	 * @param Trash    $trash    Trashed terms.
	 * @param Restorer $restorer Restores the terms.
	 */
	public function __construct( Trash $trash, Restorer $restorer ) {
		$this->trash    = $trash;
		$this->restorer = $restorer;
	}

	/**
	 * Whether WooCommerce, with product attributes, is running.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return function_exists( 'wc_delete_attribute' ) && function_exists( 'wc_create_attribute' );
	}

	/**
	 * Hooks into attribute deletion and the restore of attribute terms.
	 */
	public function register(): void {
		if ( ! function_exists( 'wc_delete_attribute' ) ) {
			return;
		}

		add_action( 'woocommerce_before_attribute_delete', array( $this, 'capture' ), 10, 3 );
		add_action( 'axle_category_tag_trash_trashed', array( $this, 'file_term' ), 10, 2 );
		add_action( 'woocommerce_attribute_deleted', array( $this, 'commit' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'close_open' ) );
		add_action( 'shutdown', array( $this, 'flush_products' ) );
		add_action( 'axle_category_tag_trash_objects_restored', array( $this, 'refresh_products' ), 10, 3 );
		add_action( 'axle_category_tag_trash_restore_complete', array( $this, 'refresh_taxonomy_data' ), 10, 2 );
	}

	/**
	 * Saves the attribute before WooCommerce deletes it.
	 *
	 * @param mixed $id       Attribute ID.
	 * @param mixed $name     Attribute slug.
	 * @param mixed $taxonomy Attribute taxonomy.
	 */
	public function capture( $id, $name, $taxonomy ): void {
		global $wpdb;

		$this->close_open();

		$taxonomy = (string) $taxonomy;
		if ( ! $name || ! $this->trash->supports( $taxonomy ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's cached list may not have every column, and the row is about to go.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_id = %d", (int) $id ) );
		if ( ! $row ) {
			return;
		}

		$attribute = array(
			'id'            => (int) $row->attribute_id,
			'slug'          => (string) $row->attribute_name,
			'label'         => (string) ( '' !== (string) $row->attribute_label ? $row->attribute_label : $row->attribute_name ),
			'type'          => (string) $row->attribute_type,
			'order_by'      => (string) $row->attribute_orderby,
			'public'        => (int) $row->attribute_public,
			'taxonomy'      => $taxonomy,
			'product_count' => $this->count_objects( $taxonomy ),
		);

		/**
		 * Filters whether a deleted product attribute is kept in Axle Category & Tag Trash.
		 *
		 * When false, its terms still go to the trash one by one.
		 *
		 * @param bool                 $keep      Whether to keep the attribute. Default true.
		 * @param array<string, mixed> $attribute id, slug, label, type, order_by, public, taxonomy and product_count.
		 */
		if ( ! apply_filters( 'axle_category_tag_trash_keep_attribute', true, $attribute ) ) {
			return;
		}

		$item_id = $this->trash->add_attribute( $attribute );
		if ( $item_id ) {
			$this->open[ $taxonomy ] = array(
				'item_id'   => $item_id,
				'attribute' => $attribute,
			);
		}
	}

	/**
	 * Files a term trashed while its attribute is being deleted.
	 *
	 * @param int   $item_id  Trash item of the term.
	 * @param mixed $snapshot The term, a Snapshot.
	 */
	public function file_term( $item_id, $snapshot ): void {
		if ( $snapshot instanceof Snapshot && isset( $this->open[ $snapshot->taxonomy ] ) ) {
			$this->trash->link( (int) $item_id, $this->open[ $snapshot->taxonomy ]['item_id'] );
		}
	}

	/**
	 * Closes the run once WooCommerce has deleted the attribute.
	 *
	 * @param mixed $id       Attribute ID.
	 * @param mixed $name     Attribute slug.
	 * @param mixed $taxonomy Attribute taxonomy.
	 */
	public function commit( $id, $name, $taxonomy ): void {
		$run = $this->open[ (string) $taxonomy ] ?? null;
		if ( ! $run ) {
			return;
		}
		unset( $this->open[ (string) $taxonomy ] );
		$this->announce( $run );
	}

	/**
	 * Tidies up runs that never closed: WooCommerce refused the delete, or the request died.
	 */
	public function close_open(): void {
		global $wpdb;

		foreach ( $this->open as $run ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must see the row as it is now.
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_id = %d", $run['attribute']['id'] ) );
			if ( $exists && ! $this->trash->count_children( $run['item_id'] ) ) {
				$this->trash->remove( $run['item_id'] );
				continue;
			}
			$this->announce( $run );
		}
		$this->open = array();
	}

	/**
	 * Says that an attribute is in the trash.
	 *
	 * @param array{item_id: int, attribute: array<string, mixed>} $run The finished run.
	 */
	private function announce( array $run ): void {
		/**
		 * Fires after a deleted product attribute lands in Axle Category & Tag Trash, with its terms.
		 *
		 * @param int                  $item_id   Trash item of the attribute.
		 * @param array<string, mixed> $attribute id, slug, label, type, order_by, public, taxonomy and product_count.
		 */
		do_action( 'axle_category_tag_trash_attribute_trashed', $run['item_id'], $run['attribute'] );
	}

	/**
	 * Trashed terms of a deleted attribute that have no attribute item, such as
	 * ones trashed by an earlier version of this plugin.
	 *
	 * @param string $taxonomy Attribute taxonomy.
	 * @return int[] Trash item IDs.
	 */
	public function orphans( string $taxonomy ): array {
		$ids  = array();
		$page = 1;
		do {
			$found = $this->trash->find(
				array(
					'taxonomy' => $taxonomy,
					'per_page' => Trash::MAX_PER_PAGE,
					'page'     => $page++,
				)
			);
			foreach ( $found['ids'] as $item_id ) {
				if ( ! get_post_meta( $item_id, Trash::PARENT_KEY, true ) ) {
					$ids[] = $item_id;
				}
			}
			$fetched = count( $found['ids'] );
		} while ( Trash::MAX_PER_PAGE === $fetched );

		return $ids;
	}

	/**
	 * What a restore would do.
	 *
	 * @param array<string, mixed> $attribute The attribute, or orphan_attribute().
	 * @param int[]                $children  Trash items of its terms.
	 * @param int                  $deleted   When it was deleted, as a Unix time. 0 skips the edited-since check.
	 * @return array{terms: int, products: int, existing: bool, matching: string[], edited: int[]}
	 */
	public function preview( array $attribute, array $children, int $deleted = 0 ): array {
		$existing = $this->exists( $attribute );
		$objects  = $this->objects_of( $children );
		$matching = array();

		if ( $existing ) {
			foreach ( $children as $child_id ) {
				$snapshot = $this->trash->get( $child_id );
				if ( $snapshot && get_term_by( 'slug', $snapshot->slug, $snapshot->taxonomy ) ) {
					$matching[] = $snapshot->name;
				}
			}
		}

		return array(
			'terms'    => count( $children ),
			'products' => $attribute['product_count'] ? (int) $attribute['product_count'] : count( $this->products( $objects ) ),
			'existing' => $existing,
			'matching' => $matching,
			'edited'   => $deleted ? $this->edited_products( $objects, (string) $attribute['taxonomy'], $deleted ) : array(),
		);
	}

	/**
	 * Stand-in attribute for terms that were trashed without one.
	 *
	 * @param string $taxonomy Attribute taxonomy, "pa_" and the slug.
	 * @return array{id: int, slug: string, label: string, type: string, order_by: string, public: int, taxonomy: string, product_count: int}
	 */
	public static function orphan_attribute( string $taxonomy ): array {
		$slug = (string) substr( $taxonomy, 3 );

		return array(
			'id'            => 0,
			'slug'          => $slug,
			'label'         => $slug,
			'type'          => 'select',
			'order_by'      => 'menu_order',
			'public'        => 0,
			'taxonomy'      => $taxonomy,
			'product_count' => 0,
		);
	}

	/**
	 * Whether an attribute with the same slug is there now.
	 *
	 * @param array<string, mixed> $attribute Attribute.
	 * @return bool
	 */
	public function exists( array $attribute ): bool {
		return self::active() && (bool) wc_attribute_taxonomy_id_by_name( (string) $attribute['slug'] );
	}

	/**
	 * Whether the current user may restore an attribute.
	 *
	 * @param string $taxonomy Attribute taxonomy.
	 * @return bool
	 */
	public static function user_can_restore( string $taxonomy ): bool {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		return current_user_can( 'manage_product_terms' ) && Access::can( $taxonomy, Access::RESTORE );
	}

	/**
	 * Restores a deleted attribute from its trash item: the attribute, then its terms.
	 *
	 * @param int  $item_id       Trash item of the attribute.
	 * @param bool $into_existing Restore the terms into the attribute that has the slug now.
	 * @param bool $finish_now    Restore everything in this request, without checking the user. WP-CLI uses this.
	 * @return array{restored: int[], notes: string[], errors: string[], queued: int, edited: int[]}|\WP_Error
	 */
	public function restore( int $item_id, bool $into_existing = false, bool $finish_now = false ) {
		if ( ! $this->restorer->lock( $item_id ) ) {
			return new \WP_Error( 'axle_category_tag_trash_busy', __( 'That attribute is already being restored.', 'axle-category-tag-trash' ) );
		}

		try {
			wp_cache_delete( $item_id, 'posts' );
			wp_cache_delete( $item_id, 'post_meta' );

			$attribute = $this->trash->attribute( $item_id );
			if ( ! $attribute || Trash::STATUS_TRASHED !== get_post_status( $item_id ) ) {
				return new \WP_Error( 'axle_category_tag_trash_missing', __( 'That attribute is no longer in Category & Tag Trash.', 'axle-category-tag-trash' ) );
			}

			$deleted = (int) get_post_time( 'U', true, $item_id );
			$result  = $this->bring_back( $attribute, $this->trash->children( $item_id ), $deleted, $into_existing, $finish_now );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			// Terms still queued, or that failed, show in the list on their own from here.
			$this->trash->unlink_children( $item_id );
			$this->trash->remove( $item_id );

			return $result;
		} finally {
			$this->restorer->unlock( $item_id );
		}
	}

	/**
	 * Creates the attribute of terms that were trashed without one, and restores them.
	 *
	 * @param string $taxonomy   Attribute taxonomy.
	 * @param bool   $finish_now Restore everything in this request, without checking the user.
	 * @return array{restored: int[], notes: string[], errors: string[], queued: int, edited: int[]}|\WP_Error
	 */
	public function restore_orphans( string $taxonomy, bool $finish_now = false ) {
		$orphans = 0 === strpos( $taxonomy, 'pa_' ) ? $this->orphans( $taxonomy ) : array();
		if ( ! $orphans ) {
			return new \WP_Error( 'axle_category_tag_trash_missing', __( 'There are no trashed terms for that attribute.', 'axle-category-tag-trash' ) );
		}

		return $this->bring_back( self::orphan_attribute( $taxonomy ), $orphans, 0, true, $finish_now );
	}

	/**
	 * Creates the attribute unless it is there, then restores the terms.
	 *
	 * @param array<string, mixed> $attribute     Attribute.
	 * @param int[]                $children      Trash items of its terms.
	 * @param int                  $deleted       When it was deleted, as a Unix time, or 0.
	 * @param bool                 $into_existing Whether an attribute with the slug may already be there.
	 * @param bool                 $finish_now    Restore everything now, without checking the user.
	 * @return array{restored: int[], notes: string[], errors: string[], queued: int, edited: int[]}|\WP_Error
	 */
	private function bring_back( array $attribute, array $children, int $deleted, bool $into_existing, bool $finish_now ) {
		if ( ! self::active() ) {
			return new \WP_Error( 'axle_category_tag_trash_woocommerce', __( 'Turn WooCommerce on to restore a product attribute.', 'axle-category-tag-trash' ) );
		}

		$taxonomy = (string) $attribute['taxonomy'];
		$exists   = $this->exists( $attribute );
		if ( $exists && ! $into_existing ) {
			return new \WP_Error(
				'axle_category_tag_trash_attribute_exists',
				sprintf(
					/* translators: %s: attribute slug. */
					__( 'A product attribute with the slug "%s" exists now. You can restore the terms into it.', 'axle-category-tag-trash' ),
					$attribute['slug']
				)
			);
		}

		$attribute_id = $exists ? (int) wc_attribute_taxonomy_id_by_name( (string) $attribute['slug'] ) : $this->create( $attribute );
		if ( is_wp_error( $attribute_id ) ) {
			return $attribute_id;
		}

		$this->ensure_registered( $attribute );
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new \WP_Error( 'axle_category_tag_trash_taxonomy', __( 'The attribute was created, but WooCommerce has not registered it yet. Restore again.', 'axle-category-tag-trash' ) );
		}

		$edited = $deleted ? $this->edited_products( $this->objects_of( $children ), $taxonomy, $deleted ) : array();

		if ( $exists ) {
			foreach ( $children as $child_id ) {
				update_post_meta( $child_id, Restorer::INTO_KEY, 1 );
			}
		}

		if ( $finish_now ) {
			$result = array(
				'restored' => array(),
				'notes'    => array(),
				'errors'   => array(),
				'queued'   => 0,
			);
			foreach ( $children as $child_id ) {
				$restored = $this->restorer->restore( $child_id, true );
				if ( is_wp_error( $restored ) ) {
					$result['errors'][] = $restored->get_error_message();
					continue;
				}
				$result['restored'][] = $restored['term_id'];
				$result['notes']      = array_merge( $result['notes'], $restored['notes'] );
			}
		} else {
			$result = $this->restorer->restore_many( $children, Restorer::items_now() );
		}

		if ( $edited ) {
			$result['notes'][] = self::edited_note( count( $edited ) );
		}
		$result['edited'] = array_slice( $edited, 0, self::EDITED_NAMED );

		/**
		 * Fires after a product attribute is restored from Axle Category & Tag Trash.
		 *
		 * @param int                  $attribute_id The attribute's ID. A new one, unless it was there already.
		 * @param string               $taxonomy     Attribute taxonomy.
		 * @param array<string, mixed> $stats        restored (term IDs), notes, errors, queued and edited (product IDs).
		 */
		do_action( 'axle_category_tag_trash_attribute_restored', (int) $attribute_id, $taxonomy, $result );

		return $result;
	}

	/**
	 * Creates the attribute again, with its own slug.
	 *
	 * @param array<string, mixed> $attribute Attribute.
	 * @return int|\WP_Error New attribute ID.
	 */
	private function create( array $attribute ) {
		$args = array(
			'name'         => (string) $attribute['label'],
			'slug'         => (string) $attribute['slug'],
			'type'         => (string) $attribute['type'],
			'order_by'     => (string) $attribute['order_by'],
			'has_archives' => (bool) $attribute['public'],
		);

		/**
		 * Filters what a restored product attribute is created with. The slug cannot be changed:
		 * products and variations find the attribute by it.
		 *
		 * @param array<string, mixed> $args      Arguments for wc_create_attribute().
		 * @param array<string, mixed> $attribute What was saved.
		 */
		$args = (array) apply_filters( 'axle_category_tag_trash_attribute_args', $args, $attribute );

		$args['slug'] = (string) $attribute['slug'];
		unset( $args['id'], $args['old_slug'] );

		// wc_create_attribute() unslashes what it is given.
		return wc_create_attribute( wp_slash( $args ) );
	}

	/**
	 * Registers the taxonomy for this request. WooCommerce 11.4 does it in
	 * wc_create_attribute(); older versions only on the next request.
	 *
	 * @param array<string, mixed> $attribute Attribute.
	 */
	private function ensure_registered( array $attribute ): void {
		global $wc_product_attributes; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's global.

		$taxonomy = (string) $attribute['taxonomy'];
		if ( taxonomy_exists( $taxonomy ) ) {
			return;
		}

		$public = 1 === (int) $attribute['public'];
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- WooCommerce's list of attributes.
		$wc_product_attributes[ $taxonomy ] = (object) array(
			'attribute_id'      => (int) wc_attribute_taxonomy_id_by_name( (string) $attribute['slug'] ),
			'attribute_name'    => $attribute['slug'],
			'attribute_label'   => $attribute['label'],
			'attribute_type'    => $attribute['type'],
			'attribute_orderby' => $attribute['order_by'],
			'attribute_public'  => (int) $public,
		);

		$args = array(
			'hierarchical'          => false,
			'update_count_callback' => '_update_post_term_count',
			'labels'                => array(
				'name'          => $attribute['label'],
				'singular_name' => $attribute['label'],
			),
			'show_ui'               => true,
			'show_in_quick_edit'    => false,
			'show_in_menu'          => false,
			'meta_box_cb'           => false,
			'query_var'             => $public,
			'rewrite'               => false,
			'sort'                  => false,
			'public'                => $public,
			'show_in_nav_menus'     => false,
			'capabilities'          => array(
				'manage_terms' => 'manage_product_terms',
				'edit_terms'   => 'edit_product_terms',
				'delete_terms' => 'delete_product_terms',
				'assign_terms' => 'assign_product_terms',
			),
		);

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filters.
		/** This filter is documented in woocommerce/includes/class-wc-post-types.php */
		$object_types = (array) apply_filters( "woocommerce_taxonomy_objects_{$taxonomy}", array( 'product' ) );
		/** This filter is documented in woocommerce/includes/class-wc-post-types.php */
		$args = (array) apply_filters( "woocommerce_taxonomy_args_{$taxonomy}", $args );
		// phpcs:enable

		register_taxonomy( $taxonomy, $object_types, $args );
	}

	/**
	 * Notes products whose attribute terms came back, to rebuild what WooCommerce keeps about them.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @param int[]  $ids      Objects re-attached.
	 */
	public function refresh_products( $term_id, $taxonomy, $ids ): void {
		if ( 0 === strpos( (string) $taxonomy, 'pa_' ) ) {
			foreach ( (array) $ids as $id ) {
				$this->dirty[ (int) $id ] = true;
			}
		}
	}

	/**
	 * Rebuilds them once, when every term of the request is back.
	 */
	public function flush_products(): void {
		$ids         = array_keys( $this->dirty );
		$this->dirty = array();

		$store = null;
		$class = 'Automattic\\WooCommerce\\Internal\\ProductAttributesLookup\\LookupDataStore';
		if ( $ids && function_exists( 'wc_get_container' ) && class_exists( $class ) ) {
			$store = wc_get_container()->get( $class );
		}

		foreach ( $ids as $id ) {
			if ( 'product' !== get_post_type( $id ) ) {
				continue;
			}
			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $id );
			}
			// WooCommerce's own job fills its lookup table. Never write the table here.
			if ( $store && method_exists( $store, 'on_product_changed' ) ) {
				$store->on_product_changed( $id );
			}
		}
	}

	/**
	 * Clears filter counts, and has WooCommerce redo variation summaries, once a term is fully back.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function refresh_taxonomy_data( $term_id, $taxonomy ): void {
		$taxonomy = (string) $taxonomy;
		if ( 0 !== strpos( $taxonomy, 'pa_' ) ) {
			return;
		}

		delete_transient( 'wc_layered_nav_counts_' . sanitize_title( $taxonomy ) );

		if ( has_action( 'wc_regenerate_attribute_variation_summaries' ) && function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'wc_regenerate_attribute_variation_summaries', array( $taxonomy ) ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, 'wc_regenerate_attribute_variation_summaries', array( $taxonomy ) );
		}
	}

	/**
	 * The note about products that need the attribute added again.
	 *
	 * @param int $count Number of products.
	 * @return string
	 */
	public static function edited_note( int $count ): string {
		return sprintf(
			/* translators: %s: number of products. */
			_n( '%s product was edited since and needs the attribute added again.', '%s products were edited since and need the attribute added again.', $count, 'axle-category-tag-trash' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * Products saved since the delete that no longer have the attribute's line.
	 *
	 * @param int[]  $object_ids Objects the terms were on.
	 * @param string $taxonomy   Attribute taxonomy.
	 * @param int    $deleted    When the attribute was deleted, as a Unix time.
	 * @return int[]
	 */
	private function edited_products( array $object_ids, string $taxonomy, int $deleted ): array {
		$edited = array();
		$key    = sanitize_title( $taxonomy );

		foreach ( $this->products( $object_ids ) as $id ) {
			$lines = get_post_meta( $id, '_product_attributes', true );
			if ( ( ! is_array( $lines ) || ! isset( $lines[ $key ] ) ) && (int) get_post_modified_time( 'U', true, $id ) >= $deleted ) {
				$edited[] = $id;
			}
		}

		return $edited;
	}

	/**
	 * The products among some objects.
	 *
	 * @param int[] $object_ids Object IDs.
	 * @return int[]
	 */
	private function products( array $object_ids ): array {
		$products = array();
		foreach ( array_chunk( $object_ids, 500 ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );
			foreach ( $chunk as $id ) {
				if ( 'product' === get_post_type( $id ) ) {
					$products[] = $id;
				}
			}
		}

		return $products;
	}

	/**
	 * Every object the trashed terms were on, each once.
	 *
	 * @param int[] $children Trash items of terms.
	 * @return int[]
	 */
	private function objects_of( array $children ): array {
		$ids = array();
		foreach ( $children as $child_id ) {
			$snapshot = $this->trash->get( $child_id );
			if ( ! $snapshot ) {
				continue;
			}
			$chunks = $this->trash->chunks( $child_id, $snapshot, Trash::OBJECTS_KEY, 0, 100000 );
			foreach ( $chunks as $chunk ) {
				foreach ( Snapshot::unpack_pairs( $chunk ) as $pair ) {
					$ids[ $pair[0] ] = true;
				}
			}
		}

		return array_keys( $ids );
	}

	/**
	 * Number of objects that have a term of the taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return int
	 */
	private function count_objects( string $taxonomy ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once, just before the delete.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT tr.object_id) FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tt.taxonomy = %s",
				$taxonomy
			)
		);
	}
}
