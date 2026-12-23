<?php
/**
 * Checkpoints: the whole tree of a taxonomy, saved so it can be compared and gone back to.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Saves the terms of one taxonomy (names, slugs, parents) and which objects have which, before a big job.
 *
 * A checkpoint can be compared with the site as it is now, and gone back to. Going back restores the terms that
 * were deleted, puts names, slugs and parents back, and fixes which posts have which term. Terms and posts
 * created since are left alone. A checkpoint is taken first, so going back can be undone.
 */
final class Checkpoints implements Service {

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Sets up the service.
	 *
	 * @param Trash $trash Trashed terms, so a deleted term that is in the trash is restored from there.
	 */
	public function __construct( Trash $trash ) {
		$this->trash = $trash;
	}

	/**
	 * Post type that holds the checkpoints.
	 */
	public const POST_TYPE = 'axle_ctt_check';

	/**
	 * Summary of a checkpoint.
	 */
	private const META = '_axle_ctt_check';

	/**
	 * Chunks of terms, as JSON.
	 */
	private const TERMS_KEY = '_axle_ctt_check_terms';

	/**
	 * Chunks of "term taxonomy ID:object ID" pairs.
	 */
	private const LINKS_KEY = '_axle_ctt_check_links';

	/**
	 * Terms per stored chunk.
	 */
	private const TERM_CHUNK = 500;

	/**
	 * Pairs per stored chunk.
	 */
	private const LINK_CHUNK = 5000;

	/**
	 * Registers the post type and the automatic checkpoints.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'axle_category_tag_trash_before_cleanup', array( $this, 'before_cleanup' ), 5, 1 );
		add_action( 'axle_category_tag_trash_before_move', array( $this, 'before_move' ), 5, 2 );
		add_action( 'axle_category_tag_trash_before_merge', array( $this, 'before_merge' ), 5, 1 );
	}

	/**
	 * Registers the hidden post type.
	 */
	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'            => __( 'Category & Tag checkpoints', 'axle-category-tag-trash' ),
				'public'           => false,
				'show_ui'          => false,
				'rewrite'          => false,
				'query_var'        => false,
				'can_export'       => false,
				'supports'         => array( 'title', 'author' ),
				'delete_with_user' => false,
			)
		);
	}

	/**
	 * Most terms of one taxonomy a checkpoint holds.
	 *
	 * @return int
	 */
	public static function term_limit(): int {
		/**
		 * Filters how many terms of one taxonomy a checkpoint can hold. A larger taxonomy gets no checkpoint.
		 *
		 * @param int $limit Default 20000, at least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_checkpoint_term_limit', 20000 ) );
	}

	/**
	 * Most post-to-term links a checkpoint holds.
	 *
	 * @return int
	 */
	public static function link_limit(): int {
		/**
		 * Filters how many links between objects and terms a checkpoint can hold. A taxonomy with more gets no checkpoint.
		 *
		 * @param int $limit Default 500000, at least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_checkpoint_link_limit', 500000 ) );
	}

	/**
	 * Most changes one go back makes in one request.
	 *
	 * @return int
	 */
	public static function change_limit(): int {
		/**
		 * Filters how many changes going back makes in one request. WP-CLI has no limit.
		 *
		 * @param int $limit Default 20000, at least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_checkpoint_change_limit', 20000 ) );
	}

	/**
	 * Checkpoints kept per taxonomy.
	 *
	 * @return int
	 */
	public static function keep(): int {
		/**
		 * Filters how many checkpoints are kept per taxonomy. The oldest automatic ones go first.
		 *
		 * @param int $count Default 10, at least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_checkpoint_keep', 10 ) );
	}

	/**
	 * Seconds that must pass before another automatic checkpoint of the same taxonomy.
	 *
	 * @return int
	 */
	public static function auto_gap(): int {
		/**
		 * Filters the time between two automatic checkpoints of one taxonomy, so a bulk job takes one.
		 *
		 * @param int $seconds Default 600.
		 */
		return max( 0, (int) apply_filters( 'axle_category_tag_trash_checkpoint_auto_gap', 600 ) );
	}

	/**
	 * Automatic checkpoint before a clean-up.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function before_cleanup( $taxonomy ): void {
		$this->auto( (string) $taxonomy, __( 'a clean-up', 'axle-category-tag-trash' ) );
	}

	/**
	 * Automatic checkpoint of both taxonomies before a move.
	 *
	 * @param string $from Taxonomy the terms leave.
	 * @param string $to   Taxonomy they go to.
	 */
	public function before_move( $from, $to ): void {
		$this->auto( (string) $from, __( 'a move', 'axle-category-tag-trash' ) );
		$this->auto( (string) $to, __( 'a move', 'axle-category-tag-trash' ) );
	}

	/**
	 * Automatic checkpoint before a merge, so one bulk merge takes one.
	 *
	 * @param mixed $source The term merged away.
	 */
	public function before_merge( $source ): void {
		if ( $source instanceof \WP_Term ) {
			$this->auto( $source->taxonomy, __( 'a merge', 'axle-category-tag-trash' ) );
		}
	}

	/**
	 * Takes a checkpoint before a job, unless one was taken a moment ago or the taxonomy is too big.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $reason   What is about to happen, as text.
	 */
	public function auto( string $taxonomy, string $reason ): void {
		/**
		 * Filters whether a checkpoint is taken before a clean-up, a merge or a move.
		 *
		 * @param bool   $take     Default true.
		 * @param string $taxonomy Taxonomy name.
		 * @param string $reason   The job, as text.
		 */
		if ( ! apply_filters( 'axle_category_tag_trash_checkpoint_auto', true, $taxonomy, $reason ) || ! taxonomy_exists( $taxonomy ) ) {
			return;
		}

		foreach ( $this->all( $taxonomy ) as $checkpoint ) {
			if ( $checkpoint['auto'] && time() - $checkpoint['time'] < self::auto_gap() ) {
				return;
			}
		}

		$this->take(
			$taxonomy,
			sprintf(
				/* translators: %s: what is about to happen, such as "a clean-up". */
				__( 'Before %s', 'axle-category-tag-trash' ),
				$reason
			),
			true
		);
	}

	/**
	 * Reads the terms and the links of a taxonomy as they are now.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array{terms: array<int, array<string, mixed>>, links: array<int, int[]>, max: int}|\WP_Error
	 */
	public function capture( string $taxonomy ) {
		global $wpdb;

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new \WP_Error( 'axle_category_tag_trash_taxonomy', __( 'That taxonomy does not exist.', 'axle-category-tag-trash' ) );
		}

		$limit = self::term_limit();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads whole tables; the term API cannot page this far.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.parent, tt.description
				FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				WHERE tt.taxonomy = %s ORDER BY t.term_id ASC LIMIT %d",
				$taxonomy,
				$limit + 1
			),
			ARRAY_A
		);

		if ( count( (array) $rows ) > $limit ) {
			return new \WP_Error( 'axle_category_tag_trash_too_big', __( 'This taxonomy has too many terms for a checkpoint.', 'axle-category-tag-trash' ) );
		}

		$terms = array();
		$by_tt = array();
		foreach ( (array) $rows as $row ) {
			$terms[ (int) $row['term_id'] ]          = array(
				'name'        => (string) $row['name'],
				'slug'        => (string) $row['slug'],
				'group'       => (int) $row['term_group'],
				'tt'          => (int) $row['term_taxonomy_id'],
				'parent'      => (int) $row['parent'],
				'description' => (string) $row['description'],
			);
			$by_tt[ (int) $row['term_taxonomy_id'] ] = (int) $row['term_id'];
		}

		$links = array();
		$total = 0;
		$max   = self::link_limit();
		if ( $by_tt ) {
			$tt      = 0;
			$last    = 0;
			$fetched = 0;
			do {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated.
				$batch = (array) $wpdb->get_results(
					$wpdb->prepare(
						"SELECT term_taxonomy_id, object_id FROM {$wpdb->term_relationships}
						WHERE term_taxonomy_id IN ( SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s )
						AND ( term_taxonomy_id > %d OR ( term_taxonomy_id = %d AND object_id > %d ) )
						ORDER BY term_taxonomy_id ASC, object_id ASC LIMIT %d",
						$taxonomy,
						$tt,
						$tt,
						$last,
						self::LINK_CHUNK
					),
					ARRAY_N
				);

				foreach ( $batch as $row ) {
					$tt             = (int) $row[0];
					$last           = (int) $row[1];
					$links[ $tt ][] = $last;
					++$total;
				}

				if ( $total > $max ) {
					return new \WP_Error( 'axle_category_tag_trash_too_big', __( 'This taxonomy has too many posts with terms for a checkpoint.', 'axle-category-tag-trash' ) );
				}
				$fetched = count( $batch );
			} while ( self::LINK_CHUNK === $fetched );
		}

		$newest = (int) $wpdb->get_var( "SELECT MAX( ID ) FROM {$wpdb->posts}" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return array(
			'terms' => $terms,
			'links' => $links,
			'max'   => $newest,
		);
	}

	/**
	 * Saves a checkpoint of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $label    Name shown in the list. Empty for the date.
	 * @param bool   $auto     Whether the plugin took it before a job.
	 * @return int|\WP_Error Checkpoint ID.
	 */
	public function take( string $taxonomy, string $label = '', bool $auto = false ) {
		$state = $this->capture( $taxonomy );
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		$label = trim( wp_strip_all_tags( $label ) );
		$id    = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => wp_slash( '' !== $label ? $label : __( 'Checkpoint', 'axle-category-tag-trash' ) ),
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$links = 0;
		$pairs = array();
		foreach ( $state['links'] as $tt => $objects ) {
			foreach ( $objects as $object_id ) {
				$pairs[] = array( $tt, $object_id );
				++$links;
			}
		}

		foreach ( array_chunk( array_map( 'strval', array_keys( $state['terms'] ) ), self::TERM_CHUNK ) as $ids ) {
			$chunk = array();
			foreach ( $ids as $term_id ) {
				$chunk[ $term_id ] = $state['terms'][ (int) $term_id ];
			}
			add_post_meta( $id, self::TERMS_KEY, wp_slash( (string) wp_json_encode( $chunk ) ) );
		}
		foreach ( array_chunk( $pairs, self::LINK_CHUNK ) as $chunk ) {
			add_post_meta( $id, self::LINKS_KEY, Snapshot::pack_pairs( $chunk ) );
		}

		update_post_meta(
			$id,
			self::META,
			array(
				'taxonomy' => $taxonomy,
				'terms'    => count( $state['terms'] ),
				'links'    => $links,
				'max'      => $state['max'],
				'auto'     => $auto,
				'time'     => time(),
			)
		);

		$this->trim( $taxonomy );

		/**
		 * Fires after a checkpoint is saved.
		 *
		 * @param int    $id       Checkpoint ID.
		 * @param string $taxonomy Taxonomy name.
		 * @param bool   $auto     Whether the plugin took it before a job.
		 */
		do_action( 'axle_category_tag_trash_checkpoint_taken', (int) $id, $taxonomy, $auto );

		return (int) $id;
	}

	/**
	 * Checkpoints, newest first.
	 *
	 * @param string $taxonomy Only this taxonomy. Empty for all.
	 * @return array<int, array{id: int, title: string, taxonomy: string, terms: int, links: int, max: int, auto: bool, time: int}>
	 */
	public function all( string $taxonomy = '' ): array {
		$ids = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => 100,
				'orderby'     => 'ID',
				'order'       => 'DESC',
				'fields'      => 'ids',
			)
		);

		$list = array();
		foreach ( $ids as $id ) {
			$one = $this->summary( (int) $id );
			if ( $one && ( '' === $taxonomy || $one['taxonomy'] === $taxonomy ) ) {
				$list[] = $one;
			}
		}

		return $list;
	}

	/**
	 * One checkpoint's summary.
	 *
	 * @param int $id Checkpoint ID.
	 * @return array{id: int, title: string, taxonomy: string, terms: int, links: int, max: int, auto: bool, time: int}|null
	 */
	public function summary( int $id ): ?array {
		if ( self::POST_TYPE !== get_post_type( $id ) ) {
			return null;
		}

		$meta = get_post_meta( $id, self::META, true );
		if ( ! is_array( $meta ) || empty( $meta['taxonomy'] ) ) {
			return null;
		}

		return array(
			'id'       => $id,
			'title'    => (string) get_the_title( $id ),
			'taxonomy' => (string) $meta['taxonomy'],
			'terms'    => (int) ( $meta['terms'] ?? 0 ),
			'links'    => (int) ( $meta['links'] ?? 0 ),
			'max'      => (int) ( $meta['max'] ?? 0 ),
			'auto'     => ! empty( $meta['auto'] ),
			'time'     => (int) ( $meta['time'] ?? 0 ),
		);
	}

	/**
	 * The state a checkpoint holds.
	 *
	 * @param int $id Checkpoint ID.
	 * @return array{terms: array<int, array<string, mixed>>, links: array<int, int[]>, max: int}|null
	 */
	public function load( int $id ): ?array {
		$summary = $this->summary( $id );
		if ( ! $summary ) {
			return null;
		}

		$terms = array();
		foreach ( (array) get_post_meta( $id, self::TERMS_KEY, false ) as $json ) {
			$chunk = json_decode( (string) $json, true );
			foreach ( is_array( $chunk ) ? $chunk : array() as $term_id => $term ) {
				$terms[ (int) $term_id ] = $term;
			}
		}

		$links = array();
		foreach ( (array) get_post_meta( $id, self::LINKS_KEY, false ) as $packed ) {
			foreach ( Snapshot::unpack_pairs( (string) $packed ) as $pair ) {
				$links[ $pair[0] ][] = $pair[1];
			}
		}

		return array(
			'terms' => $terms,
			'links' => $links,
			'max'   => $summary['max'],
		);
	}

	/**
	 * What is different between a checkpoint and the site now.
	 *
	 * Terms and posts created since the checkpoint are not part of it.
	 *
	 * @param array $then State of the checkpoint.
	 * @param array $now  State now.
	 * @return array{deleted: int[], added: int[], changed: array<int, array<string, array>>, links: array<int, array{gain: int, lose: int}>}
	 */
	public static function compare( array $then, array $now ): array {
		$result = array(
			'deleted' => array(),
			'added'   => array(),
			'changed' => array(),
			'links'   => array(),
		);

		$then_terms = (array) $then['terms'];
		$now_terms  = (array) $now['terms'];
		$max        = (int) $then['max'];

		foreach ( $then_terms as $term_id => $term ) {
			$term_id = (int) $term_id;
			if ( ! isset( $now_terms[ $term_id ] ) ) {
				$result['deleted'][] = $term_id;
			} else {
				foreach ( array( 'name', 'slug', 'parent', 'description', 'group' ) as $field ) {
					if ( (string) ( $term[ $field ] ?? '' ) !== (string) $now_terms[ $term_id ][ $field ] ) {
						$result['changed'][ $term_id ][ $field ] = array( $term[ $field ] ?? '', $now_terms[ $term_id ][ $field ] );
					}
				}
			}

			$was  = (array) ( $then['links'][ (int) $term['tt'] ] ?? array() );
			$is   = isset( $now_terms[ $term_id ] ) ? (array) ( $now['links'][ (int) $now_terms[ $term_id ]['tt'] ] ?? array() ) : array();
			$is   = array_filter(
				$is,
				static function ( $object_id ) use ( $max ): bool {
					return (int) $object_id <= $max;
				}
			);
			$gain = count( array_diff( $was, $is ) );
			$lose = count( array_diff( $is, $was ) );
			if ( $gain || $lose ) {
				$result['links'][ $term_id ] = array(
					'gain' => $gain,
					'lose' => $lose,
				);
			}
		}

		foreach ( array_keys( $now_terms ) as $term_id ) {
			if ( ! isset( $then_terms[ $term_id ] ) ) {
				$result['added'][] = (int) $term_id;
			}
		}

		return $result;
	}

	/**
	 * How many changes going back would make.
	 *
	 * @param array $diff Result of compare().
	 * @return int
	 */
	public static function change_count( array $diff ): int {
		$count = count( $diff['deleted'] ) + count( $diff['changed'] );
		foreach ( $diff['links'] as $links ) {
			$count += $links['gain'] + $links['lose'];
		}

		return $count;
	}

	/**
	 * Compares a checkpoint with the site now.
	 *
	 * @param int $id Checkpoint ID.
	 * @return array|\WP_Error See compare(), plus `now` and `then` for the names.
	 */
	public function diff( int $id ) {
		$summary = $this->summary( $id );
		$then    = $summary ? $this->load( $id ) : null;
		if ( ! $summary || ! $then ) {
			return new \WP_Error( 'axle_category_tag_trash_checkpoint_gone', __( 'That checkpoint no longer exists.', 'axle-category-tag-trash' ) );
		}

		$now = $this->capture( $summary['taxonomy'] );
		if ( is_wp_error( $now ) ) {
			return $now;
		}

		return self::compare( $then, $now ) + array(
			'then' => $then['terms'],
			'now'  => $now['terms'],
		);
	}

	/**
	 * Goes back to a checkpoint.
	 *
	 * @param int  $id         Checkpoint ID.
	 * @param bool $finish_now Ignore the limit on changes in one request. WP-CLI does.
	 * @return array{recreated: int, updated: int, gained: int, lost: int, notes: string[], safety: int}|\WP_Error
	 */
	public function restore( int $id, bool $finish_now = false ) {
		global $wpdb;

		$summary = $this->summary( $id );
		$then    = $summary ? $this->load( $id ) : null;
		if ( ! $summary || ! $then ) {
			return new \WP_Error( 'axle_category_tag_trash_checkpoint_gone', __( 'That checkpoint no longer exists.', 'axle-category-tag-trash' ) );
		}

		$taxonomy = $summary['taxonomy'];
		$object   = get_taxonomy( $taxonomy );
		$now      = $this->capture( $taxonomy );
		if ( ! $object || is_wp_error( $now ) ) {
			return is_wp_error( $now ) ? $now : new \WP_Error( 'axle_category_tag_trash_taxonomy', __( 'That taxonomy is not registered.', 'axle-category-tag-trash' ) );
		}

		$diff = self::compare( $then, $now );
		$todo = self::change_count( $diff );
		if ( ! $finish_now && $todo > self::change_limit() ) {
			return new \WP_Error(
				'axle_category_tag_trash_checkpoint_big',
				sprintf(
					/* translators: %s: number of changes. */
					__( 'Going back would make %s changes, too many for one request. Run it with WP-CLI: wp axle-category-tag-trash checkpoint restore', 'axle-category-tag-trash' ),
					number_format_i18n( $todo )
				)
			);
		}

		// The way back: a checkpoint of now, before anything changes. Without it nothing changes.
		$safety = $this->take(
			$taxonomy,
			sprintf(
				/* translators: %s: title of the checkpoint. */
				__( 'Before going back to "%s"', 'axle-category-tag-trash' ),
				$summary['title']
			)
		);
		if ( is_wp_error( $safety ) ) {
			return $safety;
		}

		$stats = array(
			'recreated' => 0,
			'updated'   => 0,
			'gained'    => 0,
			'lost'      => 0,
			'notes'     => array(),
			'safety'    => (int) $safety,
		);

		/**
		 * Fires before going back to a checkpoint.
		 *
		 * @param int    $id       Checkpoint ID.
		 * @param string $taxonomy Taxonomy name.
		 */
		do_action( 'axle_category_tag_trash_before_checkpoint_restore', $id, $taxonomy );

		$ids      = array();
		$tts      = array();
		$in_trash = 0;
		$taken    = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Core has no function that writes a term under a chosen ID, or puts a parent back without its checks.
		foreach ( $diff['deleted'] as $term_id ) {
			if ( $this->in_trash( $term_id, $taxonomy ) ) {
				++$in_trash;
				continue;
			}

			$term = $then['terms'][ $term_id ];
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE term_id = %d", $term_id ) ) || term_exists( $term['slug'], $taxonomy ) ) {
				++$taken;
				continue;
			}

			$wpdb->insert(
				$wpdb->terms,
				array(
					'term_id'    => $term_id,
					'name'       => $term['name'],
					'slug'       => $term['slug'],
					'term_group' => $term['group'],
				)
			);
			$row = array(
				'term_id'     => $term_id,
				'taxonomy'    => $taxonomy,
				'description' => $term['description'],
				'parent'      => 0,
				'count'       => 0,
			);
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $term['tt'] ) ) ) {
				$row['term_taxonomy_id'] = $term['tt'];
			}
			$wpdb->insert( $wpdb->term_taxonomy, $row );

			$tt                                    = isset( $row['term_taxonomy_id'] ) ? (int) $row['term_taxonomy_id'] : (int) $wpdb->insert_id;
			$now['terms'][ $term_id ]              = array(
				'tt'     => $tt,
				'parent' => 0,
			) + $term;
			$diff['changed'][ $term_id ]['parent'] = array( $term['parent'], 0 );
			++$stats['recreated'];
		}

		foreach ( $diff['changed'] as $term_id => $fields ) {
			$term = $then['terms'][ $term_id ];
			$tt   = (int) $now['terms'][ $term_id ]['tt'];

			if ( isset( $fields['slug'] ) ) {
				$other = term_exists( $term['slug'], $taxonomy );
				$other = is_array( $other ) ? (int) $other['term_id'] : (int) $other;
				if ( $other && $other !== $term_id ) {
					++$taken;
					unset( $fields['slug'] );
				}
			}

			$parent = (int) $term['parent'];
			if ( isset( $fields['parent'] ) && $parent && ! isset( $now['terms'][ $parent ] ) ) {
				// Its old parent is in the trash or gone: the term stays where it is.
				unset( $fields['parent'] );
			}

			$terms_row = array();
			foreach ( array(
				'name'  => 'name',
				'slug'  => 'slug',
				'group' => 'term_group',
			) as $field => $column ) {
				if ( isset( $fields[ $field ] ) ) {
					$terms_row[ $column ] = $term[ $field ];
				}
			}
			$tax_row = array();
			if ( isset( $fields['parent'] ) ) {
				$tax_row['parent'] = $parent;
			}
			if ( isset( $fields['description'] ) ) {
				$tax_row['description'] = $term['description'];
			}

			if ( $terms_row ) {
				$wpdb->update( $wpdb->terms, $terms_row, array( 'term_id' => $term_id ) );
			}
			if ( $tax_row ) {
				$wpdb->update( $wpdb->term_taxonomy, $tax_row, array( 'term_taxonomy_id' => $tt ) );
			}
			if ( $terms_row || $tax_row ) {
				++$stats['updated'];
				$ids[] = $term_id;
			}
		}

		// Which objects have which term. Only for taxonomies of posts, and only for posts that still exist.
		$post_types = array_filter( (array) $object->object_type, 'post_type_exists' );
		if ( $post_types && count( $post_types ) === count( (array) $object->object_type ) ) {
			$max = (int) $then['max'];
			foreach ( $then['terms'] as $term_id => $term ) {
				if ( ! isset( $now['terms'][ $term_id ] ) ) {
					continue;
				}
				$tt   = (int) $now['terms'][ $term_id ]['tt'];
				$was  = (array) ( $then['links'][ (int) $term['tt'] ] ?? array() );
				$is   = (array) ( $now['links'][ $tt ] ?? array() );
				$is   = array_filter(
					$is,
					static function ( $object_id ) use ( $max ): bool {
						return (int) $object_id <= $max;
					}
				);
				$gain = array_values( array_diff( $was, $is ) );
				$lose = array_values( array_diff( $is, $was ) );

				foreach ( array_chunk( $gain, 1000 ) as $chunk ) {
					$in    = implode( ',', array_map( 'intval', $chunk ) );
					$alive = (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ( {$in} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
					if ( ! $alive ) {
						continue;
					}
					$values = array();
					foreach ( $alive as $object_id ) {
						array_push( $values, (int) $object_id, $tt, 0 );
					}
					$placeholders = implode( ',', array_fill( 0, count( $alive ), '(%d, %d, %d)' ) );
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built from the chunk size.
					$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} ( object_id, term_taxonomy_id, term_order ) VALUES {$placeholders}", $values ) );
					$stats['gained'] += count( $alive );
					$ids[]            = $term_id;
					clean_object_term_cache( array_map( 'intval', $alive ), $post_types );
				}

				foreach ( array_chunk( $lose, 1000 ) as $chunk ) {
					$in = implode( ',', array_map( 'intval', $chunk ) );
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d AND object_id IN ( {$in} )", $tt ) );
					$stats['lost'] += count( $chunk );
					$ids[]          = $term_id;
					clean_object_term_cache( array_map( 'intval', $chunk ), $post_types );
				}
			}
		} elseif ( $diff['links'] ) {
			$stats['notes'][] = __( 'This taxonomy does not belong to posts, so which items have which term was left as it is.', 'axle-category-tag-trash' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$ids = array_unique( $ids );
		foreach ( $ids as $term_id ) {
			if ( isset( $now['terms'][ $term_id ] ) ) {
				$tts[] = (int) $now['terms'][ $term_id ]['tt'];
			}
		}
		if ( $stats['recreated'] ) {
			$ids = array_unique( array_merge( $ids, array_keys( array_diff_key( $now['terms'], $then['terms'] ) ) ) );
		}
		if ( $ids ) {
			clean_term_cache( $ids, $taxonomy, false );
			delete_option( $taxonomy . '_children' );
			if ( $tts ) {
				wp_update_term_count_now( $tts, $taxonomy );
			}
		}

		if ( $in_trash ) {
			$stats['notes'][] = sprintf(
				/* translators: %s: number of terms. */
				_n( '%s deleted term is in the trash. Restore it from there.', '%s deleted terms are in the trash. Restore them from there.', $in_trash, 'axle-category-tag-trash' ),
				number_format_i18n( $in_trash )
			);
		}
		if ( $taken ) {
			$stats['notes'][] = sprintf(
				/* translators: %s: number of changes. */
				_n( '%s change was skipped because its ID or slug is used by another term now.', '%s changes were skipped because their ID or slug is used by another term now.', $taken, 'axle-category-tag-trash' ),
				number_format_i18n( $taken )
			);
		}
		if ( $diff['added'] ) {
			$stats['notes'][] = sprintf(
				/* translators: %s: number of terms. */
				_n( '%s term made since the checkpoint was left as it is.', '%s terms made since the checkpoint were left as they are.', count( $diff['added'] ), 'axle-category-tag-trash' ),
				number_format_i18n( count( $diff['added'] ) )
			);
		}

		/**
		 * Fires after going back to a checkpoint.
		 *
		 * @param int    $id       Checkpoint ID.
		 * @param string $taxonomy Taxonomy name.
		 * @param array  $stats    What changed: recreated, updated, gained, lost, notes and the ID of the checkpoint taken first.
		 */
		do_action( 'axle_category_tag_trash_checkpoint_restored', $id, $taxonomy, $stats );

		return $stats;
	}

	/**
	 * Whether a deleted term is in the trash, where Restore brings it back with its own data.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private function in_trash( int $term_id, string $taxonomy ): bool {
		return $this->trash->find_latest_for_term( $term_id, $taxonomy ) > 0;
	}

	/**
	 * Deletes a checkpoint.
	 *
	 * @param int $id Checkpoint ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		if ( ! $this->summary( $id ) ) {
			return false;
		}

		return (bool) wp_delete_post( $id, true );
	}

	/**
	 * Drops the oldest checkpoints of a taxonomy past the limit, automatic ones first.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	private function trim( string $taxonomy ): void {
		$list  = $this->all( $taxonomy );
		$extra = count( $list ) - self::keep();
		if ( $extra <= 0 ) {
			return;
		}

		// Oldest first, automatic ones before the ones a person took.
		$list = array_reverse( $list );
		$auto = array_filter(
			$list,
			static function ( array $one ): bool {
				return $one['auto'];
			}
		);
		$list = array_merge( $auto, array_diff_key( $list, $auto ) );
		foreach ( array_slice( $list, 0, $extra ) as $old ) {
			$this->delete( $old['id'] );
		}
	}
}
