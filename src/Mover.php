<?php
/**
 * Moving terms to another taxonomy.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Turns tags into categories (or back) and keeps the posts and the old addresses.
 *
 * A term keeps its ID, its name, its slug, its meta and every post it has: only the
 * taxonomy of its term_taxonomy row changes. The old archive address redirects to
 * the new one, and every move is written to a record so one Undo reverses it.
 */
final class Mover {

	/**
	 * Option with the records of recent moves, keyed by move ID. Not autoloaded.
	 */
	public const OPTION = 'axle_category_tag_trash_moves';

	/**
	 * Old addresses of terms.
	 *
	 * @var Redirects
	 */
	private Redirects $redirects;

	/**
	 * Sets up the mover.
	 *
	 * @param Redirects $redirects Old addresses of terms.
	 */
	public function __construct( Redirects $redirects ) {
		$this->redirects = $redirects;
	}

	/**
	 * Most terms one move handles.
	 *
	 * @return int
	 */
	public static function limit(): int {
		/**
		 * Filters how many terms one move handles.
		 *
		 * @param int $limit Default 200.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_move_limit', 200 ) );
	}

	/**
	 * Most moves kept for Undo. The oldest go first.
	 *
	 * @return int
	 */
	public static function keep_records(): int {
		/**
		 * Filters how many past moves can still be undone.
		 *
		 * @param int $count Default 20.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_move_records', 20 ) );
	}

	/**
	 * Checks that terms may move from one taxonomy to another.
	 *
	 * @param string $from Taxonomy the terms are in.
	 * @param string $to   Taxonomy they go to.
	 * @return \WP_Taxonomy[]|\WP_Error Both taxonomy objects, keyed from and to.
	 */
	public function validate( string $from, string $to ) {
		$from = Access::taxonomy_name( $from );
		$to   = Access::taxonomy_name( $to );
		$a    = get_taxonomy( $from );
		$b    = get_taxonomy( $to );

		if ( ! $a || ! $b ) {
			return new \WP_Error( 'axle_category_tag_trash_taxonomy', __( 'That taxonomy does not exist.', 'axle-category-tag-trash' ) );
		}

		if ( $from === $to ) {
			return new \WP_Error( 'axle_category_tag_trash_same_taxonomy', __( 'Pick two different taxonomies.', 'axle-category-tag-trash' ) );
		}

		if ( ! array_intersect( (array) $a->object_type, (array) $b->object_type ) ) {
			return new \WP_Error( 'axle_category_tag_trash_no_shared_type', __( 'These taxonomies are used on different kinds of content, so the posts would not show the terms.', 'axle-category-tag-trash' ) );
		}

		if ( get_current_user_id() > 0 ) {
			$allowed = Access::can( $from, Access::MERGE ) && Access::can( $to, Access::REDIRECTS );

			/**
			 * Filters whether the current user may move terms from one taxonomy to another.
			 *
			 * Runs after the capabilities of both taxonomies.
			 *
			 * @param bool   $allowed Whether the move is allowed.
			 * @param string $from    Taxonomy the terms leave.
			 * @param string $to      Taxonomy they go to.
			 */
			if ( ! apply_filters( 'axle_category_tag_trash_can_move', $allowed, $from, $to ) ) {
				return new \WP_Error( 'axle_category_tag_trash_forbidden', __( 'Sorry, you are not allowed to move these terms.', 'axle-category-tag-trash' ), array( 'status' => 403 ) );
			}
		}

		return array(
			'from' => $a,
			'to'   => $b,
		);
	}

	/**
	 * What a move would do, per term, without doing it.
	 *
	 * @param string $from     Taxonomy the terms are in.
	 * @param string $to       Taxonomy they go to.
	 * @param int[]  $term_ids Terms.
	 * @return array<int, array<string, mixed>>|\WP_Error One row per term: name, posts, children, old and new address, problem.
	 */
	public function preview( string $from, string $to, array $term_ids ) {
		$valid = $this->validate( $from, $to );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$rows = array();
		foreach ( $this->term_set( $term_ids ) as $term_id ) {
			$term = get_term( $term_id, $from );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$problem  = $this->problem( $term, $to );
			$old      = Redirects::term_path( $term );
			$children = get_terms(
				array(
					'taxonomy'   => $from,
					'parent'     => $term_id,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);

			$rows[ $term_id ] = array(
				'term_id'  => $term_id,
				'name'     => $term->name,
				'slug'     => $term->slug,
				'posts'    => $this->object_count( $term ),
				'children' => is_array( $children ) ? count( $children ) : 0,
				'old_path' => $old,
				'problem'  => $problem,
			);
		}

		return $rows;
	}

	/**
	 * Cleans a list of term IDs and applies the limit.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @return int[]
	 */
	private function term_set( array $term_ids ): array {
		return array_slice( array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) ), 0, self::limit() );
	}

	/**
	 * Every relationship of a term, as the move carries them all.
	 *
	 * @param \WP_Term $term Term.
	 * @return int
	 */
	public function object_count( \WP_Term $term ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts every relationship, drafts included; the cached count only has published posts.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d", $term->term_taxonomy_id ) );
	}

	/**
	 * Why a term cannot move, or an empty string.
	 *
	 * @param \WP_Term $term Term in the source taxonomy.
	 * @param string   $to   Taxonomy it would go to.
	 * @return string
	 */
	private function problem( \WP_Term $term, string $to ): string {
		global $wpdb;

		if ( get_current_user_id() > 0 && ( ! current_user_can( 'edit_term', $term->term_id ) || ! current_user_can( 'delete_term', $term->term_id ) ) ) {
			return __( 'You are not allowed to change this term.', 'axle-category-tag-trash' );
		}

		if ( Merger::is_default_term( $term ) ) {
			return __( 'This is the default term and stays where it is.', 'axle-category-tag-trash' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A term row can sit in two taxonomies; core has no check for it.
		$has_row = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", $term->term_id, $to ) );
		$same    = get_term_by( 'slug', $term->slug, $to );

		if ( $has_row || $same instanceof \WP_Term ) {
			return __( 'A term with this address name already exists in the new taxonomy. Merge them instead.', 'axle-category-tag-trash' );
		}

		return '';
	}

	/**
	 * Moves terms and their posts to another taxonomy.
	 *
	 * @param string $from     Taxonomy the terms are in.
	 * @param string $to       Taxonomy they go to.
	 * @param int[]  $term_ids Terms to move.
	 * @return array{id: string, moved: int[], notes: string[], errors: string[]}|\WP_Error The id is for undo(). Empty when nothing moved.
	 */
	public function move( string $from, string $to, array $term_ids ) {
		global $wpdb;

		$valid = $this->validate( $from, $to );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$from    = $valid['from']->name;
		$to      = $valid['to']->name;
		$hier_to = ! empty( $valid['to']->hierarchical );
		$set     = $this->term_set( $term_ids );
		$moving  = array_flip( $set );
		$result  = array(
			'id'     => '',
			'moved'  => array(),
			'notes'  => array(),
			'errors' => array(),
		);
		$records = array();
		$parents = array();

		/**
		 * Fires before terms move to another taxonomy.
		 *
		 * @param string $from     Taxonomy the terms leave.
		 * @param string $to       Taxonomy they go to.
		 * @param int[]  $term_ids Terms asked to move.
		 */
		do_action( 'axle_category_tag_trash_before_move', $from, $to, $set );

		foreach ( $set as $term_id ) {
			$term = get_term( $term_id, $from );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$problem = $this->problem( $term, $to );
			if ( '' !== $problem ) {
				$result['errors'][] = sprintf(
					/* translators: 1: term name, 2: reason. */
					__( '"%1$s" was not moved. %2$s', 'axle-category-tag-trash' ),
					$term->name,
					$problem
				);
				continue;
			}

			$old_path = (string) Redirects::term_path( $term );
			$tt_id    = (int) $term->term_taxonomy_id;

			// A parent that moves along keeps its child in a hierarchical target; otherwise the term is top level.
			$new_parent = ( $hier_to && isset( $moving[ (int) $term->parent ] ) ) ? (int) $term->parent : 0;

			// Children that stay behind go up to the nearest ancestor that stays, as when a term is deleted.
			$up = (int) $term->parent;
			while ( $up && isset( $moving[ $up ] ) ) {
				$ancestor = get_term( $up, $from );
				$up       = $ancestor instanceof \WP_Term ? (int) $ancestor->parent : 0;
			}

			$kids   = get_terms(
				array(
					'taxonomy'   => $from,
					'parent'     => $term_id,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			$stayed = array();
			foreach ( is_array( $kids ) ? $kids : array() as $child_id ) {
				if ( ! isset( $moving[ (int) $child_id ] ) ) {
					$stayed[ (int) $child_id ] = $up;
				}
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core has no function that changes the taxonomy of an existing term row.
			$wpdb->update(
				$wpdb->term_taxonomy,
				array(
					'taxonomy' => $to,
					'parent'   => $new_parent,
				),
				array( 'term_taxonomy_id' => $tt_id )
			);
			foreach ( $stayed as $child_id => $parent_id ) {
				$wpdb->update(
					$wpdb->term_taxonomy,
					array( 'parent' => $parent_id ),
					array(
						'term_id'  => $child_id,
						'taxonomy' => $from,
					)
				);
			}
			// phpcs:enable

			$menu_links = $this->retarget_menu_links( $term_id, $from, $to );

			$parents[ $term_id ] = array(
				'term'   => $term,
				'tt_id'  => $tt_id,
				'old'    => $old_path,
				'parent' => (int) $term->parent,
				'stayed' => $stayed,
				'new'    => $new_parent,
				'menu'   => $menu_links,
				'ids'    => array_merge( array( $term_id ), array_keys( $stayed ) ),
			);
		}

		if ( ! $parents ) {
			return $result;
		}

		$all_ids = array();
		foreach ( $parents as $info ) {
			$all_ids = array_merge( $all_ids, $info['ids'] );
		}
		clean_term_cache( $all_ids, $from, false );
		clean_term_cache( $all_ids, $to, false );
		delete_option( $from . '_children' );
		delete_option( $to . '_children' );
		if ( function_exists( 'wp_update_term_count_now' ) ) {
			wp_update_term_count_now( wp_list_pluck( $parents, 'tt_id' ), $to );
			wp_update_term_count_now( wp_list_pluck( $parents, 'tt_id' ), $from );
		}

		foreach ( $parents as $term_id => $info ) {
			$moved = get_term( $term_id, $to );
			$key   = '';

			if ( $moved instanceof \WP_Term && '' !== $info['old'] && $this->redirects->record( $info['old'], $moved, Redirects::KIND_MOVE ) ) {
				$key = Redirects::normalize( $info['old'] );
			}

			$records[]         = array(
				'term_id' => $term_id,
				'tt_id'   => $info['tt_id'],
				'parent'  => $info['parent'],
				'new'     => $info['new'],
				'stayed'  => $info['stayed'],
				'menu'    => $info['menu'],
				'path'    => $key,
			);
			$result['moved'][] = $term_id;
		}

		$id = strtolower( wp_generate_password( 10, false ) );
		$this->save_record(
			$id,
			array(
				'from'  => $from,
				'to'    => $to,
				'time'  => time(),
				'user'  => get_current_user_id(),
				'terms' => $records,
			) 
		);
		$result['id'] = $id;

		/**
		 * Fires after terms moved to another taxonomy.
		 *
		 * Adapters can carry data stored outside the term, such as per-term SEO settings.
		 *
		 * @param string $id       Move ID, for Undo.
		 * @param string $from     Taxonomy the terms left.
		 * @param string $to       Taxonomy they are in now.
		 * @param int[]  $term_ids Terms that moved.
		 */
		do_action( 'axle_category_tag_trash_moved', $id, $from, $to, $result['moved'] );

		/**
		 * Filters the notes shown after a move.
		 *
		 * @param string[] $notes Notes so far.
		 * @param string   $id    Move ID.
		 */
		$result['notes'] = array_values( (array) apply_filters( 'axle_category_tag_trash_move_notes', $result['notes'], $id ) );

		return $result;
	}

	/**
	 * Points the menu links of a moved term at its new taxonomy.
	 *
	 * Core reads a menu link's term from its taxonomy and drops the link as invalid when the
	 * term is not there, so a link left on the old taxonomy would vanish from the front end.
	 *
	 * @param int    $term_id Term ID.
	 * @param string $from    Taxonomy the term left.
	 * @param string $to      Taxonomy it went to.
	 * @return int[] Menu item IDs that were changed.
	 */
	private function retarget_menu_links( int $term_id, string $from, string $to ): array {
		/**
		 * Filters how many menu links of one moved term are pointed at the new taxonomy.
		 *
		 * @param int $limit Default 500.
		 */
		$limit = max( 1, (int) apply_filters( 'axle_category_tag_trash_move_menu_links', 500 ) );
		$links = get_posts(
			array(
				'post_type'   => 'nav_menu_item',
				'post_status' => 'any',
				'numberposts' => $limit,
				'fields'      => 'ids',
				// Menu items keep their target in meta; there is no other index.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_menu_item_type',
						'value' => 'taxonomy',
					),
					array(
						'key'   => '_menu_item_object',
						'value' => $from,
					),
					array(
						'key'   => '_menu_item_object_id',
						'value' => $term_id,
					),
				),
			)
		);

		$changed = array();
		foreach ( $links as $link_id ) {
			update_post_meta( (int) $link_id, '_menu_item_object', $to );
			$changed[] = (int) $link_id;
		}

		return $changed;
	}

	/**
	 * Stores the record of a move, and drops the oldest ones.
	 *
	 * @param string               $id     Move ID.
	 * @param array<string, mixed> $record Record.
	 */
	private function save_record( string $id, array $record ): void {
		$all        = self::records();
		$all[ $id ] = $record;
		update_option( self::OPTION, array_slice( $all, -self::keep_records(), null, true ), false );
	}

	/**
	 * The records of recent moves.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function records(): array {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * A record, if it can still be undone.
	 *
	 * @param string $id Move ID.
	 * @return array<string, mixed>|null
	 */
	public static function record( string $id ): ?array {
		$all = self::records();

		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Puts the terms of a move back in their old taxonomy, with their old parents and addresses.
	 *
	 * @param string $id Move ID.
	 * @return array{restored: int[], errors: string[]}|\WP_Error
	 */
	public function undo( string $id ) {
		global $wpdb;

		$record = self::record( $id );
		if ( ! $record ) {
			return new \WP_Error( 'axle_category_tag_trash_move_gone', __( 'This move can no longer be undone.', 'axle-category-tag-trash' ) );
		}

		$from = (string) $record['from'];
		$to   = (string) $record['to'];

		if ( get_current_user_id() > 0 && ! ( Access::can( $from, Access::MERGE ) && Access::can( $to, Access::REDIRECTS ) ) ) {
			return new \WP_Error( 'axle_category_tag_trash_forbidden', __( 'Sorry, you are not allowed to undo this move.', 'axle-category-tag-trash' ), array( 'status' => 403 ) );
		}

		$result = array(
			'restored' => array(),
			'errors'   => array(),
		);
		$keys   = array();
		$ids    = array();
		$tts    = array();

		$moved = array_map( 'intval', wp_list_pluck( (array) $record['terms'], 'term_id' ) );

		foreach ( (array) $record['terms'] as $item ) {
			$term_id = (int) $item['term_id'];
			$tt_id   = (int) $item['tt_id'];
			$term    = get_term( $term_id, $to );

			if ( ! $term instanceof \WP_Term || (int) $term->term_taxonomy_id !== $tt_id ) {
				$result['errors'][] = sprintf(
					/* translators: %d: term ID. */
					__( 'Term %d is no longer in the new taxonomy, so it was left alone.', 'axle-category-tag-trash' ),
					$term_id
				);
				continue;
			}

			// A parent deleted since the move would leave the term hanging off nothing, and out of the list.
			$parent = (int) $item['parent'];
			if ( $parent > 0 && ! in_array( $parent, $moved, true ) && ! get_term( $parent, $from ) instanceof \WP_Term ) {
				$parent             = 0;
				$result['errors'][] = sprintf(
					/* translators: %d: term ID. */
					__( 'The old parent of term %d no longer exists, so it was put back at the top level.', 'axle-category-tag-trash' ),
					$term_id
				);
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core has no function that changes the taxonomy of an existing term row.
			$wpdb->update(
				$wpdb->term_taxonomy,
				array(
					'taxonomy' => $from,
					'parent'   => $parent,
				),
				array( 'term_taxonomy_id' => $tt_id )
			);
			foreach ( (array) $item['stayed'] as $child_id => $parent_id ) {
				// Only a child still where the move left it goes back under its parent.
				$wpdb->update(
					$wpdb->term_taxonomy,
					array( 'parent' => $term_id ),
					array(
						'term_id'  => (int) $child_id,
						'taxonomy' => $from,
						'parent'   => (int) $parent_id,
					)
				);
				$ids[] = (int) $child_id;
			}
			// phpcs:enable

			// Menu links this move re-pointed go back with the term; one changed since is left alone.
			foreach ( (array) ( $item['menu'] ?? array() ) as $link_id ) {
				if ( get_post_meta( (int) $link_id, '_menu_item_object', true ) === $to ) {
					update_post_meta( (int) $link_id, '_menu_item_object', $from );
				}
			}

			$ids[]                = $term_id;
			$tts[]                = $tt_id;
			$result['restored'][] = $term_id;
			if ( ! empty( $item['path'] ) ) {
				$keys[] = (string) $item['path'];
			}
		}

		if ( $result['restored'] ) {
			clean_term_cache( $ids, $from, false );
			clean_term_cache( $ids, $to, false );
			delete_option( $from . '_children' );
			delete_option( $to . '_children' );
			if ( function_exists( 'wp_update_term_count_now' ) ) {
				wp_update_term_count_now( $tts, $from );
				wp_update_term_count_now( $tts, $to );
			}

			// The old addresses work again by themselves, so their redirects go.
			$this->redirects->remove( $keys );
		}

		$all = self::records();
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );

		/**
		 * Fires after a move was undone.
		 *
		 * @param string $id       Move ID.
		 * @param string $from     Taxonomy the terms are back in.
		 * @param string $to       Taxonomy they left.
		 * @param int[]  $term_ids Terms that went back.
		 */
		do_action( 'axle_category_tag_trash_move_undone', $id, $from, $to, $result['restored'] );

		return $result;
	}
}
