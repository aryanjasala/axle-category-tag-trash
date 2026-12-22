<?php
/**
 * Clean up unused terms in one go, with one Undo.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Finds terms with no posts (or hardly any) and deletes them in a batch.
 *
 * Every term goes through wp_delete_term(), so each one lands in the trash with
 * its full snapshot and can be restored. The trash items of one run are kept
 * together, so a single Undo brings the whole run back.
 */
final class Cleanup {

	/**
	 * Terms loaded into the cache with one query.
	 */
	private const PRIME_CHUNK = 500;

	/**
	 * Trash.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Sets up the cleanup.
	 *
	 * @param Trash $trash Trashed terms.
	 */
	public function __construct( Trash $trash ) {
		$this->trash = $trash;
	}

	/**
	 * Most terms one run deletes, so a request does not time out.
	 *
	 * @return int
	 */
	public static function batch_limit(): int {
		/**
		 * Filters how many terms one clean-up run deletes. Run it again for the rest.
		 *
		 * @param int $limit Default 500.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_cleanup_limit', 500 ) );
	}

	/**
	 * The most posts a term can have and still count as unused.
	 *
	 * @param int $requested What the person asked for: 0 for no posts, 1 for at most one.
	 * @return int
	 */
	public static function max_posts( int $requested ): int {
		/**
		 * Filters the highest post count the clean-up accepts.
		 *
		 * @param int $max Default 1. Anything above is lowered to this.
		 */
		$ceiling = max( 0, (int) apply_filters( 'axle_category_tag_trash_cleanup_max_posts', 1 ) );

		return max( 0, min( $requested, $ceiling ) );
	}

	/**
	 * Whether a taxonomy can be cleaned up by the current user.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public function allowed( string $taxonomy ): bool {
		// No user means WP-CLI or a cron job: the person at the shell has every right.
		return $this->trash->supports( $taxonomy ) && ( 0 === get_current_user_id() || Access::can( $taxonomy, Access::DELETE ) );
	}

	/**
	 * Term IDs that must never be cleaned up, even when unused.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<int, true> Keyed by term ID.
	 */
	private function kept( string $taxonomy ): array {
		global $wpdb;

		$kept = array();

		// Navigation menu links to the term.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No core function finds menu items by linked term across all menus.
		$menu_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT object.meta_value FROM {$wpdb->postmeta} object
				INNER JOIN {$wpdb->postmeta} kind ON kind.post_id = object.post_id AND kind.meta_key = '_menu_item_object' AND kind.meta_value = %s
				WHERE object.meta_key = '_menu_item_object_id'",
				$taxonomy
			)
		);
		foreach ( $menu_ids as $term_id ) {
			$kept[ (int) $term_id ] = true;
		}

		// Query Loops, Latest Posts blocks and navigation links that use the term, in templates, patterns, navigation menus and content.
		foreach ( array_keys( ( new Usage() )->referenced_ids( $taxonomy ) ) as $term_id ) {
			$kept[ (int) $term_id ] = true;
		}

		// Targets of redirects: an old address leads to them.
		foreach ( Redirects::all() as $entry ) {
			if ( $entry['taxonomy'] === $taxonomy && $entry['term'] ) {
				$kept[ (int) $entry['term'] ] = true;
			}
		}

		/**
		 * Filters term IDs the clean-up keeps even though they are unused.
		 *
		 * Menu links, redirect targets and terms that Query Loops, Latest Posts blocks and navigation
		 * links use are kept already. Add terms that widgets or other code on your site refer to by ID.
		 *
		 * @param array<int, true> $kept     Term IDs as keys.
		 * @param string           $taxonomy Taxonomy name.
		 */
		return (array) apply_filters( 'axle_category_tag_trash_cleanup_keep', $kept, $taxonomy );
	}

	/**
	 * Finds unused terms.
	 *
	 * @param string $taxonomy  Taxonomy name.
	 * @param int    $max_posts At most this many posts (0 or 1).
	 * @param int    $limit     Most IDs to return. 0 for the batch limit.
	 * @return array{ids: int[], total: int}|\WP_Error IDs the current user may delete, and how many unused terms there are in all.
	 */
	public function find( string $taxonomy, int $max_posts = 0, int $limit = 0 ) {
		global $wpdb;

		$taxonomy = Access::taxonomy_name( $taxonomy );
		if ( ! taxonomy_exists( $taxonomy ) || ! $this->allowed( $taxonomy ) ) {
			return new \WP_Error( 'axle_category_tag_trash_cleanup_taxonomy', __( 'You cannot clean up this taxonomy, or terms of it are not kept in the trash.', 'axle-category-tag-trash' ), array( 'status' => 403 ) );
		}

		$max_posts = self::max_posts( $max_posts );
		$limit     = $limit > 0 ? $limit : self::batch_limit();

		// Real relationships, not the cached count column: drafts and private posts count as use.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed read; core has no "terms with at most N objects" query.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt
				WHERE tt.taxonomy = %s
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->term_taxonomy} child WHERE child.parent = tt.term_id AND child.taxonomy = tt.taxonomy )
				AND ( SELECT COUNT(*) FROM {$wpdb->term_relationships} r WHERE r.term_taxonomy_id = tt.term_taxonomy_id ) <= %d
				ORDER BY tt.term_id ASC
				LIMIT %d",
				$taxonomy,
				$max_posts,
				self::scan_limit()
			)
		);

		$kept  = $this->kept( $taxonomy );
		$found = array();
		$total = 0;

		foreach ( $ids as $position => $term_id ) {
			$term_id = (int) $term_id;

			// One query per 500 terms instead of one per term: get_term() and the capability check read the cache.
			if ( 0 === $position % self::PRIME_CHUNK ) {
				_prime_term_caches( array_map( 'intval', array_slice( $ids, $position, self::PRIME_CHUNK ) ), false );
			}

			$term = get_term( $term_id, $taxonomy );

			if ( isset( $kept[ $term_id ] ) || ! $term instanceof \WP_Term || Merger::is_default_term( $term ) || ( get_current_user_id() > 0 && ! current_user_can( 'delete_term', $term_id ) ) ) {
				continue;
			}

			/**
			 * Filters whether one unused term is cleaned up.
			 *
			 * @param bool     $clean Whether to delete it. Default true.
			 * @param \WP_Term $term  The term.
			 */
			if ( ! apply_filters( 'axle_category_tag_trash_cleanup_term', true, $term ) ) {
				continue;
			}

			++$total;
			if ( count( $found ) < $limit ) {
				$found[] = $term_id;
			}
		}

		return array(
			'ids'   => $found,
			'total' => $total,
		);
	}

	/**
	 * How many unused terms are looked at in one find.
	 *
	 * @return int
	 */
	private static function scan_limit(): int {
		/**
		 * Filters how many candidate terms one clean-up looks at.
		 *
		 * @param int $limit Default 20000.
		 */
		return max( 100, (int) apply_filters( 'axle_category_tag_trash_cleanup_scan_limit', 20000 ) );
	}

	/**
	 * Deletes unused terms; each goes to the trash.
	 *
	 * @param string $taxonomy  Taxonomy name.
	 * @param int    $max_posts At most this many posts (0 or 1).
	 * @return array{items: int[], deleted: int, remaining: int}|\WP_Error Trash item IDs of this run, which restore together as one Undo.
	 */
	public function run( string $taxonomy, int $max_posts = 0 ) {
		$taxonomy = Access::taxonomy_name( $taxonomy );
		$found    = $this->find( $taxonomy, $max_posts );
		if ( is_wp_error( $found ) ) {
			return $found;
		}

		$items   = array();
		$collect = static function ( $item_id ) use ( &$items ): void {
			$items[] = (int) $item_id;
		};

		/**
		 * Fires before a clean-up deletes terms.
		 *
		 * @param string $taxonomy Taxonomy name.
		 * @param int[]  $term_ids Terms about to be deleted.
		 */
		do_action( 'axle_category_tag_trash_before_cleanup', $taxonomy, $found['ids'] );

		add_action( 'axle_category_tag_trash_trashed', $collect );
		Snapshotter::quiet( true );

		$deleted = 0;
		foreach ( $found['ids'] as $term_id ) {
			$result   = wp_delete_term( $term_id, $taxonomy );
			$deleted += true === $result ? 1 : 0;
		}

		Snapshotter::quiet( false );
		remove_action( 'axle_category_tag_trash_trashed', $collect );

		/**
		 * Fires after a clean-up deleted terms.
		 *
		 * @param string $taxonomy Taxonomy name.
		 * @param int[]  $items    Trash item IDs of this run. Restore them all to undo it.
		 */
		do_action( 'axle_category_tag_trash_cleaned', $taxonomy, $items );

		return array(
			'items'     => $items,
			'deleted'   => $deleted,
			'remaining' => max( 0, $found['total'] - count( $found['ids'] ) ),
		);
	}
}
