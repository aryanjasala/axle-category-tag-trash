<?php
/**
 * Puts trashed terms back.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Restores a term, its meta, its objects, its children and its menu links.
 *
 * Reuses the original term ID when it is still free, so links that store the
 * ID (navigation blocks, shortcodes, widgets) work again.
 *
 * The term itself, its meta, children and menu links come back at once. Its
 * objects come back in batches: the first batch during the request, the rest
 * through WP-Cron, so a term on a million posts never times out a request.
 * WP-CLI restores everything at once.
 */
final class Restorer implements Service {

	/**
	 * Cron hook that re-attaches the next batch of objects.
	 */
	public const HOOK = 'axle_category_tag_trash_restore_batch';

	/**
	 * Cron hook that restores the next items of a big bulk restore.
	 */
	public const QUEUE_HOOK = 'axle_category_tag_trash_restore_queue';

	/**
	 * Option that holds the items a big bulk restore still has to restore.
	 */
	public const QUEUE_OPTION = 'axle_category_tag_trash_restore_queue';

	/**
	 * Term meta on a restored term whose parent was still in the trash: the parent's original ID.
	 *
	 * When that parent is restored, the term moves back under it.
	 */
	public const WAITING_META = '_axle_category_tag_trash_waiting_parent';

	/**
	 * On a recreated menu item: an ID it had before, one row each.
	 */
	public const MENU_WAS_META = '_axle_category_tag_trash_menu_was';

	/**
	 * On a recreated menu item that sat under a link not back yet: that link's ID.
	 */
	public const MENU_WANTS_META = '_axle_category_tag_trash_menu_wants';

	/**
	 * On a trashed term: give its objects to the term that now has its slug, instead of making a second one.
	 */
	public const INTO_KEY = '_axle_category_tag_trash_into_existing';

	/**
	 * Seconds after which a background restore lock is treated as stale.
	 */
	private const LOCK_TTL = 600;

	/**
	 * Object IDs passed to axle_category_tag_trash_restored at most.
	 */
	private const REPORTED_IDS = 5000;

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Sets up restoring.
	 *
	 * @param Trash $trash Trashed terms.
	 */
	public function __construct( Trash $trash ) {
		$this->trash = $trash;
	}

	/**
	 * Hooks the background batches.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'continue_restore' ) );
		add_action( self::QUEUE_HOOK, array( $this, 'run_queue' ) );
		add_action( 'axle_category_tag_trash_deleted', array( $this, 'forget_waiting' ), 10, 2 );
	}

	/**
	 * Items a bulk restore handles in the request. The rest are restored in the background.
	 *
	 * @return int
	 */
	public static function items_now(): int {
		/**
		 * Filters how many terms a bulk restore or Undo brings back during the request.
		 * The rest are restored in the background through WP-Cron.
		 *
		 * @param int $items Default 50.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_restore_items_now', 50 ) );
	}

	/**
	 * Restores several trash items, parents before their children.
	 *
	 * @param int[] $item_ids     Trash item IDs.
	 * @param int   $now          Items to restore in this request at most; the rest go to the background. 0 restores them all.
	 * @param bool  $check_access Whether to check the current user's rights for each item's taxonomy. The background run was checked when it was queued.
	 * @return array{restored: int[], notes: string[], errors: string[], queued: int} Restored term IDs, notes, errors and items left for the background.
	 */
	public function restore_many( array $item_ids, int $now = 0, bool $check_access = true ): array {
		$result = array(
			'restored' => array(),
			'notes'    => array(),
			'errors'   => array(),
			'queued'   => 0,
		);

		$snapshots = array();
		foreach ( array_unique( array_map( 'intval', $item_ids ) ) as $item_id ) {
			$snapshots[ $item_id ] = $this->trash->get( $item_id );
		}

		$done  = array();
		$queue = array();
		$spent = 0;
		foreach ( self::parents_first( $snapshots ) as $item_id ) {
			$snapshot = $snapshots[ $item_id ];
			if ( $check_access && $snapshot && ! $this->trash->user_can_manage( $snapshot, Access::RESTORE ) ) {
				$result['errors'][] = sprintf(
					/* translators: %s: term name. */
					__( 'You are not allowed to restore "%s".', 'axle-category-tag-trash' ),
					$snapshot->name
				);
				continue;
			}

			// Keep a big batch from timing out the request: one item always, then up
			// to $now items or one batch of objects, whichever comes first.
			if ( $now && $done && ( count( $done ) >= $now || $spent >= $this->batch_size() ) ) {
				$queue[] = $item_id;
				continue;
			}

			$restored = $this->restore( $item_id );
			if ( is_wp_error( $restored ) ) {
				$result['errors'][] = $restored->get_error_message();
				continue;
			}

			$done[]               = array( $snapshot, $restored['term_id'] );
			$spent               += $snapshot ? $snapshot->total_objects() : 0;
			$result['restored'][] = $restored['term_id'];
			$result['notes']      = array_merge( $result['notes'], $restored['notes'] );
		}

		// A child restored after its parent in this batch: the parent could not move it
		// back under itself, because it was not there yet.
		foreach ( $done as $pair ) {
			if ( $pair[0] instanceof Snapshot ) {
				$this->restore_children( $pair[0], (int) $pair[1] );
			}
		}

		if ( $queue ) {
			$this->queue( $queue );
			$result['queued'] = count( $queue );
		}

		return $result;
	}

	/**
	 * Orders trash items so a parent comes before its children, keeping the given order otherwise.
	 *
	 * @param array<int, Snapshot|null> $snapshots Snapshots by trash item ID.
	 * @return int[] Trash item IDs.
	 */
	public static function parents_first( array $snapshots ): array {
		$by_term = array();
		foreach ( $snapshots as $item_id => $snapshot ) {
			if ( $snapshot ) {
				$by_term[ $snapshot->taxonomy . ':' . $snapshot->term_id ] = (int) $item_id;
			}
		}

		// The item each item has to wait for: its parent, or the term that lists it as a child.
		$after = array();
		foreach ( $snapshots as $item_id => $snapshot ) {
			if ( ! $snapshot ) {
				continue;
			}
			$parent = $by_term[ $snapshot->taxonomy . ':' . $snapshot->parent ] ?? 0;
			if ( $parent && $parent !== (int) $item_id ) {
				$after[ (int) $item_id ] = $parent;
			}
			foreach ( $snapshot->children as $child_id ) {
				$child = $by_term[ $snapshot->taxonomy . ':' . (int) $child_id ] ?? 0;
				if ( $child && $child !== (int) $item_id && ! isset( $after[ $child ] ) ) {
					$after[ $child ] = (int) $item_id;
				}
			}
		}

		$order = array();
		$seen  = array();
		$visit = static function ( int $item_id, int $depth ) use ( &$visit, &$order, &$seen, $after ): void {
			if ( isset( $seen[ $item_id ] ) ) {
				return;
			}
			$seen[ $item_id ] = true;
			if ( isset( $after[ $item_id ] ) && $depth < 100 ) {
				$visit( $after[ $item_id ], $depth + 1 );
			}
			$order[] = $item_id;
		};

		foreach ( array_keys( $snapshots ) as $item_id ) {
			$visit( (int) $item_id, 0 );
		}

		return $order;
	}

	/**
	 * Leaves trash items for the background, after the request restored what it could.
	 *
	 * @param int[] $item_ids Trash item IDs, already checked for the user's rights.
	 */
	private function queue( array $item_ids ): void {
		$queued = get_option( self::QUEUE_OPTION, array() );
		$queued = is_array( $queued ) ? array_map( 'intval', $queued ) : array();

		update_option( self::QUEUE_OPTION, array_values( array_unique( array_merge( $queued, $item_ids ) ) ), false );

		if ( ! wp_next_scheduled( self::QUEUE_HOOK ) ) {
			wp_schedule_single_event( time(), self::QUEUE_HOOK );
		}
	}

	/**
	 * Cron callback: restores the next items of a big bulk restore.
	 */
	public function run_queue(): void {
		$queued = get_option( self::QUEUE_OPTION, array() );
		$queued = is_array( $queued ) ? array_map( 'intval', $queued ) : array();
		$batch  = array_splice( $queued, 0, self::items_now() );

		if ( $queued ) {
			update_option( self::QUEUE_OPTION, $queued, false );
		} else {
			delete_option( self::QUEUE_OPTION );
		}

		if ( $batch ) {
			// Each item's rights were checked when it was queued. Items restored or
			// deleted since are skipped.
			$this->restore_many( $batch, 0, false );
		}

		if ( $queued && ! wp_next_scheduled( self::QUEUE_HOOK ) ) {
			wp_schedule_single_event( time(), self::QUEUE_HOOK );
		}
	}

	/**
	 * Number of items a big bulk restore still has to restore in the background.
	 *
	 * @return int
	 */
	public static function queued(): int {
		$queued = get_option( self::QUEUE_OPTION, array() );

		return is_array( $queued ) ? count( $queued ) : 0;
	}

	/**
	 * Puts a trashed term back the way it was.
	 *
	 * @param int  $item_id    Trash item ID.
	 * @param bool $finish_now Re-attach every object in this request instead of in the background. WP-CLI uses this.
	 * @return array{term_id: int, notes: string[], background: bool}|\WP_Error
	 */
	public function restore( int $item_id, bool $finish_now = false ) {
		// One restore of an item at a time: a double click on Undo, or the same
		// Undo in two tabs, must not put the term back twice.
		if ( ! $this->lock( $item_id ) ) {
			$snapshot = $this->trash->get( $item_id );
			/* translators: %s: term name. */
			return new \WP_Error( 'axle_category_tag_trash_busy', sprintf( __( '"%s" is already being restored.', 'axle-category-tag-trash' ), $snapshot ? $snapshot->name : '#' . $item_id ) );
		}

		try {
			return $this->restore_locked( $item_id, $finish_now );
		} finally {
			$this->unlock( $item_id );
		}
	}

	/**
	 * Puts a trashed term back, once the item's lock is taken.
	 *
	 * @param int  $item_id    Trash item ID.
	 * @param bool $finish_now Re-attach every object in this request.
	 * @return array{term_id: int, notes: string[], background: bool}|\WP_Error
	 */
	private function restore_locked( int $item_id, bool $finish_now ) {
		global $wpdb;

		// Another request may have restored it while this one waited: read it fresh.
		wp_cache_delete( $item_id, 'posts' );
		wp_cache_delete( $item_id, 'post_meta' );

		$snapshot = $this->trash->get( $item_id );
		if ( ! $snapshot ) {
			return new \WP_Error( 'axle_category_tag_trash_missing', __( 'That term is no longer in Category & Tag Trash.', 'axle-category-tag-trash' ) );
		}

		if ( $this->trash->is_restoring( $item_id ) ) {
			if ( $finish_now ) {
				return $this->finish_background( $item_id, $snapshot );
			}
			/* translators: %s: term name. */
			return new \WP_Error( 'axle_category_tag_trash_busy', sprintf( __( '"%s" is already being restored.', 'axle-category-tag-trash' ), $snapshot->name ) );
		}

		$taxonomy = $snapshot->taxonomy;
		if ( ! taxonomy_exists( $taxonomy ) && 0 === strpos( $taxonomy, 'pa_' ) && function_exists( 'wc_delete_attribute' ) ) {
			return new \WP_Error(
				'axle_category_tag_trash_attribute',
				sprintf(
					/* translators: 1: term name, 2: attribute slug. */
					__( '"%1$s" belongs to the "%2$s" product attribute, which was deleted. Restore the attribute first, under Tools > Category & Tag Trash.', 'axle-category-tag-trash' ),
					$snapshot->name,
					substr( $taxonomy, 3 )
				)
			);
		}

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new \WP_Error(
				'axle_category_tag_trash_taxonomy',
				sprintf(
					/* translators: %s: taxonomy name. */
					__( 'The "%s" taxonomy is not registered, so this term cannot be restored. Activate the plugin or theme that adds it, then try again.', 'axle-category-tag-trash' ),
					$taxonomy
				)
			);
		}

		if ( ! $this->trash->merge_info( $item_id ) ) {
			$original = $this->never_deleted( $snapshot );
			if ( $original ) {
				return $this->repair( $item_id, $snapshot, $original, $finish_now );
			}
		}

		$existing = get_post_meta( $item_id, self::INTO_KEY, true ) ? get_term_by( 'slug', $snapshot->slug, $taxonomy ) : false;
		if ( $existing instanceof \WP_Term ) {
			return $this->restore_into( $item_id, $snapshot, $existing, $finish_now );
		}

		$notes   = array();
		$parent  = $snapshot->parent;
		$waiting = 0;
		if ( $parent && ! term_exists( $parent, $taxonomy ) ) {
			if ( $this->trash->find_latest_for_term( $parent, $taxonomy ) ) {
				// The parent is in the trash too: it takes this term back when it is restored.
				$waiting = $parent;
				/* translators: %s: term name. */
				$notes[] = sprintf( __( '"%s" is at the top level for now, because its parent is still in the trash. Restore the parent and it moves back underneath.', 'axle-category-tag-trash' ), $snapshot->name );
			} else {
				/* translators: %s: term name. */
				$notes[] = sprintf( __( '"%s" was restored at the top level because its parent no longer exists.', 'axle-category-tag-trash' ), $snapshot->name );
			}
			$parent = 0;
		}

		$slug = $snapshot->slug;
		if ( get_term_by( 'slug', $slug, $taxonomy ) ) {
			$slug = wp_unique_term_slug(
				$slug,
				(object) array(
					'taxonomy' => $taxonomy,
					'parent'   => $parent,
				)
			);
			/* translators: 1: term name, 2: new slug. */
			$notes[] = sprintf( __( 'Another term now uses the slug of "%1$s", so it was restored as "%2$s".', 'axle-category-tag-trash' ), $snapshot->name, $slug );
		}

		// Inserting directly is the only way to keep the original IDs.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$term_row = array(
			'name'       => $snapshot->name,
			'slug'       => $slug,
			'term_group' => $snapshot->term_group,
		);
		$taken    = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE term_id = %d", $snapshot->term_id ) );
		// A delete that died half way can leave the name row behind with no taxonomy: that is this term, so its ID is free.
		if ( $taken && ! $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE term_id = %d", $snapshot->term_id ) ) ) {
			$taken = ! $wpdb->delete(
				$wpdb->terms,
				array(
					'term_id' => $snapshot->term_id,
					'slug'    => $snapshot->slug,
				)
			);
		}
		if ( ! $taken ) {
			$term_row['term_id'] = $snapshot->term_id;
		}

		if ( false === $wpdb->insert( $wpdb->terms, $term_row ) ) {
			return new \WP_Error( 'axle_category_tag_trash_db', __( 'The database refused to restore the term.', 'axle-category-tag-trash' ) );
		}

		$term_id = $term_row['term_id'] ?? (int) $wpdb->insert_id;
		if ( $term_id !== $snapshot->term_id ) {
			/* translators: %s: term name. */
			$notes[] = sprintf( __( '"%s" has a new ID because its old one was taken. Links that stored the old ID need updating.', 'axle-category-tag-trash' ), $snapshot->name );
		}

		$taxonomy_row = array(
			'term_id'     => $term_id,
			'taxonomy'    => $taxonomy,
			'description' => $snapshot->description,
			'parent'      => $parent,
			'count'       => 0,
		);
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $snapshot->term_taxonomy_id ) ) ) {
			$taxonomy_row['term_taxonomy_id'] = $snapshot->term_taxonomy_id;
		}

		if ( false === $wpdb->insert( $wpdb->term_taxonomy, $taxonomy_row ) ) {
			$wpdb->delete( $wpdb->terms, array( 'term_id' => $term_id ) );
			return new \WP_Error( 'axle_category_tag_trash_db', __( 'The database refused to restore the term.', 'axle-category-tag-trash' ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$tt_id = $taxonomy_row['term_taxonomy_id'] ?? (int) $wpdb->insert_id;

		foreach ( $snapshot->meta as $key => $values ) {
			if ( self::WAITING_META === (string) $key ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				add_term_meta( $term_id, wp_slash( (string) $key ), wp_slash( maybe_unserialize( $value ) ) );
			}
		}
		if ( $waiting ) {
			add_term_meta( $term_id, self::WAITING_META, (string) $waiting, true );
		}

		clean_term_cache( $term_id, $taxonomy );

		$this->restore_children( $snapshot, $term_id );
		$this->adopt_waiting( $snapshot, $term_id );
		if ( $this->restore_menu_links( $snapshot, $term_id ) < count( $snapshot->menu_items ) ) {
			/* translators: %s: term name. */
			$notes[] = sprintf( __( 'Some menu links to "%s" were not restored because their menu no longer exists.', 'axle-category-tag-trash' ), $snapshot->name );
		}

		$merge = $this->trash->merge_info( $item_id );
		if ( $merge ) {
			$this->undo_merge_links( $merge, $snapshot, $term_id );
			/* translators: 1: restored term name, 2: name of the term it was merged into. */
			$notes[] = sprintf( __( 'Merge undone. "%2$s" is taken off the items that only got it through the merge, and "%1$s" is back on all its items.', 'axle-category-tag-trash' ), $snapshot->name, $merge['target_name'] );
		}

		$state = array(
			'term_id' => $term_id,
			'tt_id'   => $tt_id,
			'phase'   => 'objects',
			'offset'  => 0,
		);
		if ( $merge ) {
			$state['target_tt_id'] = (int) $merge['target_tt_id'];
			$state['target_id']    = (int) $merge['target_id'];
		}

		$object_ids = array();
		$done       = $this->run_batches( $item_id, $snapshot, $state, $finish_now ? PHP_INT_MAX : $this->batch_size(), $object_ids );

		/** This action is documented in wp-includes/taxonomy.php */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, so other plugins see the restored term.
		do_action( 'created_term', $term_id, $tt_id, $taxonomy, array() );

		/**
		 * Fires after a term is restored from Axle Category & Tag Trash.
		 *
		 * For a term with more objects than one batch, the rest are re-attached in
		 * the background afterwards: axle_category_tag_trash_objects_restored fires for every
		 * batch and axle_category_tag_trash_restore_complete once they are all back.
		 *
		 * @param int      $term_id    Restored term ID.
		 * @param string   $taxonomy   Taxonomy name.
		 * @param Snapshot $snapshot   What was saved when the term was deleted.
		 * @param int[]    $object_ids Objects re-attached in this request, at most 5,000.
		 */
		do_action( 'axle_category_tag_trash_restored', $term_id, $taxonomy, $snapshot, $object_ids );

		if ( $done ) {
			$this->finish( $item_id, $snapshot, $state );
		} else {
			$this->defer( $item_id, $state );
			$notes[] = sprintf(
				/* translators: 1: term name, 2: number of posts or other items. */
				__( '"%1$s" is back. Its %2$s items are being re-attached in the background.', 'axle-category-tag-trash' ),
				$snapshot->name,
				number_format_i18n( $snapshot->total_objects() )
			);
		}

		return array(
			'term_id'    => $term_id,
			'notes'      => $notes,
			'background' => ! $done,
		);
	}

	/**
	 * The trashed term itself, when it is still there: its delete was stopped or died half way.
	 *
	 * @param Snapshot $snapshot What was saved.
	 * @return \WP_Term|null
	 */
	private function never_deleted( Snapshot $snapshot ): ?\WP_Term {
		if ( ! $snapshot->term_taxonomy_id ) {
			return null;
		}

		$term = get_term_by( 'term_taxonomy_id', $snapshot->term_taxonomy_id, $snapshot->taxonomy );

		return $term instanceof \WP_Term && (int) $term->term_id === $snapshot->term_id && $term->slug === $snapshot->slug ? $term : null;
	}

	/**
	 * Puts back what a delete had taken off a term before it stopped: meta, child terms and objects.
	 *
	 * Menu links are left alone, as core only removes them once the term is gone.
	 *
	 * @param int      $item_id    Trash item ID.
	 * @param Snapshot $snapshot   What was saved.
	 * @param \WP_Term $term       The term.
	 * @param bool     $finish_now Re-attach every object in this request.
	 * @return array{term_id: int, notes: string[], background: bool}
	 */
	private function repair( int $item_id, Snapshot $snapshot, \WP_Term $term, bool $finish_now ): array {
		foreach ( $snapshot->meta as $key => $values ) {
			if ( self::WAITING_META !== (string) $key ) {
				$this->complete_meta( $snapshot->term_id, (string) $key, array_map( 'maybe_unserialize', (array) $values ) );
			}
		}
		$this->restore_children( $snapshot, $snapshot->term_id );

		$result = $this->restore_into( $item_id, $snapshot, $term, $finish_now );

		/** This action is documented in src/Restorer.php */
		do_action( 'axle_category_tag_trash_restored', $snapshot->term_id, $snapshot->taxonomy, $snapshot, array() );

		return $result;
	}

	/**
	 * Puts back a meta key of which a delete had removed some or all values.
	 *
	 * A key holding anything that was not saved has been changed since, and is left alone.
	 *
	 * @param int     $term_id Term ID.
	 * @param string  $key     Meta key.
	 * @param mixed[] $saved   Saved values, in order.
	 */
	private function complete_meta( int $term_id, string $key, array $saved ): void {
		$there = (array) get_term_meta( $term_id, $key, false );
		if ( $there ) {
			$missing = array_map( 'maybe_serialize', $saved );
			foreach ( $there as $value ) {
				$at = array_search( maybe_serialize( $value ), $missing, true );
				if ( false === $at ) {
					return;
				}
				unset( $missing[ $at ] );
			}
			if ( ! $missing ) {
				return;
			}
			// Core removes one value at a time: write them all again, in their old order.
			delete_term_meta( $term_id, wp_slash( $key ) );
		}

		foreach ( $saved as $value ) {
			add_term_meta( $term_id, wp_slash( $key ), wp_slash( $value ) );
		}
	}

	/**
	 * Gives a trashed term's objects to a term that exists. The existing term stays as it is.
	 *
	 * @param int      $item_id    Trash item ID.
	 * @param Snapshot $snapshot   The item's snapshot.
	 * @param \WP_Term $term       The term that has the slug now.
	 * @param bool     $finish_now Re-attach every object in this request.
	 * @return array{term_id: int, notes: string[], background: bool}
	 */
	private function restore_into( int $item_id, Snapshot $snapshot, \WP_Term $term, bool $finish_now ): array {
		$state = array(
			'term_id' => (int) $term->term_id,
			'tt_id'   => (int) $term->term_taxonomy_id,
			'phase'   => 'objects',
			'offset'  => 0,
		);

		$object_ids = array();
		$done       = $this->run_batches( $item_id, $snapshot, $state, $finish_now ? PHP_INT_MAX : $this->batch_size(), $object_ids );
		if ( $done ) {
			$this->finish( $item_id, $snapshot, $state );
		} else {
			$this->defer( $item_id, $state );
		}

		return array(
			'term_id'    => (int) $term->term_id,
			'notes'      => array(),
			'background' => ! $done,
		);
	}

	/**
	 * Cron callback: re-attaches the next batch of a background restore.
	 *
	 * @param int $item_id Trash item ID.
	 */
	public function continue_restore( $item_id ): void {
		$item_id  = (int) $item_id;
		$snapshot = $this->trash->get( $item_id );
		$state    = get_post_meta( $item_id, Trash::STATE_KEY, true );

		if ( ! $snapshot || ! is_array( $state ) || ! $this->trash->is_restoring( $item_id ) ) {
			return;
		}

		if ( ! $this->lock( $item_id ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK, array( $item_id ) );
			return;
		}

		$object_ids = array();
		if ( $this->run_batches( $item_id, $snapshot, $state, $this->batch_size(), $object_ids ) ) {
			$this->finish( $item_id, $snapshot, $state );
		} else {
			update_post_meta( $item_id, Trash::STATE_KEY, $state );
			wp_schedule_single_event( time(), self::HOOK, array( $item_id ) );
		}

		$this->unlock( $item_id );
	}

	/**
	 * Finishes a background restore in this request. Used by WP-CLI. The caller holds the item's lock.
	 *
	 * @param int      $item_id  Trash item ID.
	 * @param Snapshot $snapshot The item's snapshot.
	 * @return array{term_id: int, notes: string[], background: bool}|\WP_Error
	 */
	private function finish_background( int $item_id, Snapshot $snapshot ) {
		$state = get_post_meta( $item_id, Trash::STATE_KEY, true );
		if ( ! is_array( $state ) ) {
			return new \WP_Error( 'axle_category_tag_trash_state', __( 'The background restore lost its place. Delete the trash item and restore the term by hand.', 'axle-category-tag-trash' ) );
		}

		// restore() holds the item's lock, so no cron run overlaps this.
		wp_clear_scheduled_hook( self::HOOK, array( $item_id ) );
		$object_ids = array();
		$this->run_batches( $item_id, $snapshot, $state, PHP_INT_MAX, $object_ids );
		$this->finish( $item_id, $snapshot, $state );

		return array(
			'term_id'    => (int) $state['term_id'],
			'notes'      => array(),
			'background' => false,
		);
	}

	/**
	 * Objects re-attached per request or cron run.
	 *
	 * @return int
	 */
	private function batch_size(): int {
		/**
		 * Filters how many objects a restore re-attaches per request or cron run.
		 *
		 * @param int $size Objects per batch. Default 5000.
		 */
		return max( Snapshot::CHUNK, (int) apply_filters( 'axle_category_tag_trash_restore_batch_size', 5000 ) );
	}

	/**
	 * Re-attaches objects, then takes back the default term, chunk by chunk.
	 *
	 * @param int                  $item_id    Trash item ID.
	 * @param Snapshot             $snapshot   The item's snapshot.
	 * @param array<string, mixed> $state      Restore state, moved forward in place.
	 * @param int                  $budget     Objects to handle before stopping.
	 * @param int[]                $object_ids Re-attached object IDs, filled up to REPORTED_IDS.
	 * @return bool Whether everything is done.
	 */
	private function run_batches( int $item_id, Snapshot $snapshot, array &$state, int $budget, array &$object_ids ): bool {
		$spent = 0;
		$done  = false;

		wp_defer_term_counting( true );
		while ( $spent < $budget ) {
			$keys  = array(
				'objects'  => Trash::OBJECTS_KEY,
				'fallback' => Trash::FALLBACK_KEY,
				'gained'   => Trash::GAINED_KEY,
			);
			$chunk = $this->trash->chunks( $item_id, $snapshot, $keys[ $state['phase'] ] ?? Trash::GAINED_KEY, (int) $state['offset'], 1 );

			if ( ! $chunk ) {
				if ( 'objects' === $state['phase'] ) {
					$state['phase']  = 'fallback';
					$state['offset'] = 0;
					continue;
				}
				if ( 'fallback' === $state['phase'] && ! empty( $state['target_tt_id'] ) ) {
					// Undoing a merge: the target term comes off what only got it through the merge.
					$state['phase']  = 'gained';
					$state['offset'] = 0;
					continue;
				}
				$done = true;
				break;
			}

			if ( 'objects' === $state['phase'] ) {
				$pairs = Snapshot::unpack_pairs( $chunk[0] );
				$ids   = $this->attach( $snapshot, (int) $state['term_id'], (int) $state['tt_id'], $pairs );
				if ( empty( $state['target_tt_id'] ) ) {
					$this->drop_later_fallback( $item_id, $snapshot, (int) $state['term_id'], (int) $state['tt_id'], $ids );
				}
				if ( count( $object_ids ) < self::REPORTED_IDS ) {
					$object_ids = array_merge( $object_ids, array_slice( $ids, 0, self::REPORTED_IDS - count( $object_ids ) ) );
				}
				$spent += count( $pairs );
			} elseif ( 'fallback' === $state['phase'] ) {
				$ids = Snapshot::unpack_ids( $chunk[0] );
				$this->drop_fallback( $snapshot, (int) $state['term_id'], (int) $state['tt_id'], $ids );
				$spent += count( $ids );
			} else {
				$ids = Snapshot::unpack_ids( $chunk[0] );
				$this->release_target( $snapshot->taxonomy, (int) $state['target_tt_id'], $ids );
				$spent += count( $ids );
			}

			++$state['offset'];
		}
		wp_defer_term_counting( false );

		return $done;
	}

	/**
	 * Re-attaches one chunk of objects, keeping term order.
	 *
	 * Objects deleted while the term was in the trash are skipped.
	 *
	 * @param Snapshot                          $snapshot Trashed term.
	 * @param int                               $term_id  Restored term ID.
	 * @param int                               $tt_id    Restored term taxonomy ID.
	 * @param array<int, array{0: int, 1: int}> $pairs    [ object ID, term order ] pairs.
	 * @return int[] Object IDs re-attached.
	 */
	private function attach( Snapshot $snapshot, int $term_id, int $tt_id, array $pairs ): array {
		global $wpdb;

		$taxonomy     = $snapshot->taxonomy;
		$object_types = (array) get_taxonomy( $taxonomy )->object_type;

		if ( $pairs && ! array_diff( $object_types, get_post_types() ) ) {
			$ids          = wp_list_pluck( $pairs, 0 );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built from the chunk size.
			$existing = array_flip( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ( {$placeholders} )", $ids ) ) ) );
			$pairs    = array_values(
				array_filter(
					$pairs,
					static function ( array $pair ) use ( $existing ): bool {
						return isset( $existing[ (int) $pair[0] ] );
					}
				)
			);
		}

		if ( ! $pairs ) {
			return array();
		}

		$ids = array_map( 'intval', wp_list_pluck( $pairs, 0 ) );
		$old = $this->terms_in_taxonomy( $ids, $taxonomy );

		$values = array();
		foreach ( $pairs as $pair ) {
			array_push( $values, (int) $pair[0], $tt_id, (int) $pair[1] );
		}
		$placeholders = implode( ',', array_fill( 0, count( $pairs ), '(%d, %d, %d)' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built from the chunk size.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} ( object_id, term_taxonomy_id, term_order ) VALUES {$placeholders}", $values ) );

		// Once per object type: core accepts an array here, but it passes it on to the
		// clean_object_term_cache action, and callbacks there (Yoast SEO's sitemap cache)
		// expect a string.
		foreach ( $object_types as $object_type ) {
			clean_object_term_cache( $ids, $object_type );
		}

		// Fire what wp_set_object_terms() fires, so search indexes (ElasticPress,
		// VIP Enterprise Search) and caches pick up the restored terms.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hooks.
		foreach ( $ids as $object_id ) {
			/** This action is documented in wp-includes/taxonomy.php */
			do_action( 'added_term_relationship', $object_id, $tt_id, $taxonomy );
			/** This action is documented in wp-includes/taxonomy.php */
			do_action( 'set_object_terms', $object_id, array( $term_id ), array( $tt_id ), $taxonomy, true, $old[ $object_id ] ?? array() );
		}
		// phpcs:enable

		/**
		 * Fires after a batch of objects is re-attached to a restored term.
		 *
		 * @param int    $term_id    Restored term ID.
		 * @param string $taxonomy   Taxonomy name.
		 * @param int[]  $object_ids Objects in this batch.
		 */
		do_action( 'axle_category_tag_trash_objects_restored', $term_id, $taxonomy, $ids );

		return $ids;
	}

	/**
	 * Term taxonomy IDs each object has in a taxonomy.
	 *
	 * @param int[]  $ids      Object IDs.
	 * @param string $taxonomy Taxonomy name.
	 * @return array<int, int[]>
	 */
	private function terms_in_taxonomy( array $ids, string $taxonomy ): array {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built from the chunk size.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id, tr.term_taxonomy_id FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tt.taxonomy = %s AND tr.object_id IN ( {$placeholders} )",
				array_merge( array( $taxonomy ), $ids )
			),
			ARRAY_N
		);
		// phpcs:enable

		$terms = array();
		foreach ( $rows as $row ) {
			$terms[ (int) $row[0] ][] = (int) $row[1];
		}

		return $terms;
	}

	/**
	 * Takes back the default term WordPress gave to objects that only had this term.
	 *
	 * Leaves objects alone if someone has changed their terms since: only
	 * objects whose terms are exactly the default and the restored term lose
	 * the default.
	 *
	 * @param Snapshot $snapshot Trashed term.
	 * @param int      $term_id  Restored term ID.
	 * @param int      $tt_id    Restored term taxonomy ID.
	 * @param int[]    $ids      Objects that only had this term.
	 */
	private function drop_fallback( Snapshot $snapshot, int $term_id, int $tt_id, array $ids ): void {
		foreach ( $this->only_default_besides( $snapshot, $term_id, $tt_id, $ids ) as $object_id ) {
			wp_remove_object_terms( $object_id, $snapshot->default_term, $snapshot->taxonomy );
		}
	}

	/**
	 * Takes back a default term that a later delete gave out.
	 *
	 * An object can hold two terms that are both deleted, a parent and a child. The
	 * one deleted last leaves it with nothing, so only that item knows about the
	 * default. Whichever of the two is restored first takes it back.
	 *
	 * @param int      $item_id  Trash item being restored.
	 * @param Snapshot $snapshot Its snapshot.
	 * @param int      $term_id  Restored term ID.
	 * @param int      $tt_id    Restored term taxonomy ID.
	 * @param int[]    $ids      Objects just re-attached.
	 */
	private function drop_later_fallback( int $item_id, Snapshot $snapshot, int $term_id, int $tt_id, array $ids ): void {
		$held = $this->only_default_besides( $snapshot, $term_id, $tt_id, $ids );
		if ( ! $held ) {
			return;
		}

		foreach ( $this->trash->fallen_since( $item_id, $snapshot->taxonomy, $held ) as $object_id ) {
			wp_remove_object_terms( $object_id, $snapshot->default_term, $snapshot->taxonomy );
		}
	}

	/**
	 * Objects whose terms in the taxonomy are exactly the default one and the restored one.
	 *
	 * @param Snapshot $snapshot Trashed term.
	 * @param int      $term_id  Restored term ID.
	 * @param int      $tt_id    Restored term taxonomy ID.
	 * @param int[]    $ids      Objects to look at.
	 * @return int[]
	 */
	private function only_default_besides( Snapshot $snapshot, int $term_id, int $tt_id, array $ids ): array {
		global $wpdb;

		$default = $snapshot->default_term;
		$term    = $default && $default !== $term_id ? get_term( $default, $snapshot->taxonomy ) : null;
		if ( ! $term instanceof \WP_Term || ! $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are built from the chunk size.
		$matched = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tr.object_id FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tt.taxonomy = %s AND tr.object_id IN ( {$placeholders} )
				GROUP BY tr.object_id
				HAVING COUNT(*) = 2 AND SUM( tr.term_taxonomy_id IN ( %d, %d ) ) = 2",
				array_merge( array( $snapshot->taxonomy ), $ids, array( (int) $term->term_taxonomy_id, $tt_id ) )
			)
		);
		// phpcs:enable

		return array_map( 'intval', $matched );
	}

	/**
	 * Takes the target term of a merge off objects that only got it through the merge.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $tt_id    Term taxonomy ID of the merge target.
	 * @param int[]  $ids      Objects that got the target through the merge.
	 */
	private function release_target( string $taxonomy, int $tt_id, array $ids ): void {
		global $wpdb;

		if ( ! $ids || ! get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy ) ) {
			// The target was deleted since the merge: nothing to take it off.
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built from the chunk size.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d AND object_id IN ( {$placeholders} )", array_merge( array( $tt_id ), $ids ) ) );

		foreach ( (array) get_taxonomy( $taxonomy )->object_type as $object_type ) {
			clean_object_term_cache( $ids, $object_type );
		}

		foreach ( $ids as $object_id ) {
			/** This action is documented in wp-includes/taxonomy.php */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			do_action( 'deleted_term_relationships', $object_id, array( $tt_id ), $taxonomy );
		}
	}

	/**
	 * Puts back what a merge changed besides the objects: child terms and menu links.
	 *
	 * @param array    $merge    The merge saved with the trash item.
	 * @param Snapshot $snapshot Trashed term.
	 * @param int      $term_id  Restored term ID.
	 */
	private function undo_merge_links( array $merge, Snapshot $snapshot, int $term_id ): void {
		foreach ( (array) ( $merge['reparented'] ?? array() ) as $move ) {
			$child = get_term( (int) $move['id'], $snapshot->taxonomy );
			if ( $child instanceof \WP_Term && (int) $child->parent === (int) $move['to'] ) {
				Merger::reparent( (int) $move['id'], $snapshot->taxonomy, $term_id );
			}
		}

		foreach ( array_map( 'intval', (array) ( $merge['menu_items'] ?? array() ) ) as $menu_item_id ) {
			if ( (int) get_post_meta( $menu_item_id, '_menu_item_object_id', true ) === (int) $merge['target_id'] ) {
				update_post_meta( $menu_item_id, '_menu_item_object_id', (string) $term_id );
			}
		}
	}

	/**
	 * Final step: recounts the term, announces it and empties the trash item.
	 *
	 * @param int                  $item_id  Trash item ID.
	 * @param Snapshot             $snapshot The item's snapshot.
	 * @param array<string, mixed> $state    Restore state.
	 */
	private function finish( int $item_id, Snapshot $snapshot, array $state ): void {
		wp_update_term_count_now( array( (int) $state['tt_id'] ), $snapshot->taxonomy );
		if ( ! empty( $state['target_tt_id'] ) && get_term_by( 'term_taxonomy_id', (int) $state['target_tt_id'], $snapshot->taxonomy ) ) {
			wp_update_term_count_now( array( (int) $state['target_tt_id'] ), $snapshot->taxonomy );

			/**
			 * Fires once a merge is undone: the source term is back on all its objects.
			 *
			 * @param int      $term_id   Restored source term ID.
			 * @param int      $target_id Term ID the source was merged into.
			 * @param string   $taxonomy  Taxonomy name.
			 * @param Snapshot $snapshot  What was saved when the source was merged away.
			 */
			do_action( 'axle_category_tag_trash_merge_undone', (int) $state['term_id'], (int) ( $state['target_id'] ?? 0 ), $snapshot->taxonomy, $snapshot );
		}

		/**
		 * Fires once every object of a restored term is re-attached.
		 *
		 * @param int      $term_id  Restored term ID.
		 * @param string   $taxonomy Taxonomy name.
		 * @param Snapshot $snapshot What was saved when the term was deleted.
		 */
		do_action( 'axle_category_tag_trash_restore_complete', (int) $state['term_id'], $snapshot->taxonomy, $snapshot );

		$this->trash->remove( $item_id );
	}

	/**
	 * Hands the rest of a restore to WP-Cron.
	 *
	 * @param int                  $item_id Trash item ID.
	 * @param array<string, mixed> $state   Restore state.
	 */
	private function defer( int $item_id, array $state ): void {
		update_post_meta( $item_id, Trash::STATE_KEY, $state );
		wp_update_post(
			array(
				'ID'          => $item_id,
				'post_status' => Trash::STATUS_RESTORING,
			)
		);

		if ( ! wp_next_scheduled( self::HOOK, array( $item_id ) ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( $item_id ) );
		}
	}

	/**
	 * Takes the lock of a trash item, so two requests never restore it at once.
	 *
	 * @param int $item_id Trash item ID.
	 * @return bool Whether the lock was taken.
	 */
	public function lock( int $item_id ): bool {
		global $wpdb;

		$name = 'axle_category_tag_trash_lock_' . $item_id;

		// INSERT IGNORE is atomic, unlike add_option(), so two requests that arrive
		// together cannot both take the lock. Core's upgrader locks work the same way.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock must not come from a cache.
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $name, (string) time() ) ) ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock must not come from a cache.
		$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( $since && time() - $since > self::LOCK_TTL ) {
			$this->unlock( $item_id );
			return $this->lock( $item_id );
		}

		return false;
	}

	/**
	 * Releases the lock of a trash item.
	 *
	 * @param int $item_id Trash item ID.
	 */
	public function unlock( int $item_id ): void {
		global $wpdb;

		$name = 'axle_category_tag_trash_lock_' . $item_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row, see lock().
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Moves child terms back under the restored term.
	 *
	 * WordPress moves them up to the deleted term's parent. Children that were
	 * moved somewhere else since are left alone.
	 *
	 * @param Snapshot $snapshot Trashed term.
	 * @param int      $term_id  Restored term ID.
	 */
	private function restore_children( Snapshot $snapshot, int $term_id ): void {
		$moved_to = $snapshot->children_moved_to();

		foreach ( $snapshot->children as $child_id ) {
			$child = get_term( (int) $child_id, $snapshot->taxonomy );
			if ( $child instanceof \WP_Term && (int) $child->parent === $moved_to && (int) $child->term_id !== $term_id ) {
				Merger::reparent( (int) $child_id, $snapshot->taxonomy, $term_id );
			}
		}
	}

	/**
	 * Moves terms that were restored while this one was still in the trash back under it.
	 *
	 * @param Snapshot $snapshot Trashed term, now restored.
	 * @param int      $term_id  Restored term ID.
	 */
	private function adopt_waiting( Snapshot $snapshot, int $term_id ): void {
		$waiting = get_terms(
			array(
				'taxonomy'   => $snapshot->taxonomy,
				'hide_empty' => false,
				'fields'     => 'id=>parent',
				// Only set on terms restored while their parent was in the trash, so the list is short.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'   => self::WAITING_META,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value' => (string) $snapshot->term_id,
			)
		);

		foreach ( is_array( $waiting ) ? $waiting : array() as $child_id => $parent ) {
			delete_term_meta( (int) $child_id, self::WAITING_META );
			// Left alone if someone gave it another parent in the meantime.
			if ( 0 === (int) $parent && (int) $child_id !== $term_id ) {
				Merger::reparent( (int) $child_id, $snapshot->taxonomy, $term_id );
			}
		}
	}

	/**
	 * Lets go of terms waiting for a parent that was deleted for good.
	 *
	 * @param int   $item_id  Trash item ID.
	 * @param mixed $snapshot The deleted term, a Snapshot.
	 */
	public function forget_waiting( $item_id, $snapshot ): void {
		if ( $snapshot instanceof Snapshot ) {
			delete_metadata( 'term', 0, self::WAITING_META, (string) $snapshot->term_id, true );
		}
	}

	/**
	 * Recreates menu links to the term, and points their sub-items back at them.
	 *
	 * @param Snapshot $snapshot Trashed term.
	 * @param int      $term_id  Restored term ID.
	 * @return int Number of menu links restored.
	 */
	private function restore_menu_links( Snapshot $snapshot, int $term_id ): int {
		$restored = 0;

		foreach ( $snapshot->menu_items as $link ) {
			if ( ! wp_get_nav_menu_object( $link['menu_id'] ) ) {
				continue;
			}

			if ( $term_id === $snapshot->term_id && $this->menu_link_survived( $link, $term_id ) ) {
				++$restored;
				continue;
			}

			// The link it sat under may be gone, or back under another ID.
			$parent_id = (int) $link['parent_id'];
			$waits_for = 0;
			if ( $parent_id && ! get_post( $parent_id ) ) {
				$found     = $this->menu_items_marked( self::MENU_WAS_META, array( $parent_id ), (int) $link['menu_id'] );
				$waits_for = $found ? 0 : $parent_id;
				$parent_id = $found ? $found[0] : 0;
			}

			// Core unslashes what it is given, so a backslash in a label needs slashing to survive.
			$item_id = wp_update_nav_menu_item(
				$link['menu_id'],
				0,
				wp_slash(
					array(
						'menu-item-object-id'   => $term_id,
						'menu-item-object'      => $snapshot->taxonomy,
						'menu-item-type'        => 'taxonomy',
						'menu-item-title'       => $link['title'],
						'menu-item-attr-title'  => $link['attr_title'],
						'menu-item-description' => $link['description'],
						'menu-item-target'      => $link['target'],
						'menu-item-classes'     => implode( ' ', $link['classes'] ),
						'menu-item-xfn'         => $link['xfn'],
						'menu-item-position'    => $link['position'],
						'menu-item-parent-id'   => $parent_id,
						'menu-item-status'      => 'publish',
					)
				)
			);

			if ( is_wp_error( $item_id ) ) {
				continue;
			}

			// Core reads position 0 as "add at the end", but 0 is a real position for
			// items created outside the menu screen, so set it directly.
			if ( (int) get_post_field( 'menu_order', $item_id ) !== (int) $link['position'] ) {
				wp_update_post(
					array(
						'ID'         => $item_id,
						'menu_order' => $link['position'],
					)
				);
			}

			++$restored;

			if ( $waits_for ) {
				add_post_meta( $item_id, self::MENU_WANTS_META, $waits_for );
			}
			$this->adopt_menu_items( $link, (int) $item_id );

			foreach ( $link['children'] as $child_id ) {
				if ( (int) get_post_meta( $child_id, '_menu_item_menu_item_parent', true ) === (int) $link['id'] ) {
					update_post_meta( $child_id, '_menu_item_menu_item_parent', (string) $item_id );
				}
			}
		}

		return $restored;
	}

	/**
	 * Marks a recreated menu link with the IDs it had, and puts the links that were restored before it back under it.
	 *
	 * A link someone has placed under another one since is left there.
	 *
	 * @param array<string, mixed> $link    Saved menu link.
	 * @param int                  $item_id The new menu item.
	 */
	private function adopt_menu_items( array $link, int $item_id ): void {
		$old_ids = array_values( array_filter( array_map( 'intval', array_merge( array( $link['id'] ?? 0 ), (array) ( $link['was'] ?? array() ) ) ) ) );
		if ( ! $old_ids ) {
			return;
		}

		foreach ( $old_ids as $old_id ) {
			add_post_meta( $item_id, self::MENU_WAS_META, $old_id );
		}

		foreach ( $this->menu_items_marked( self::MENU_WANTS_META, $old_ids, (int) $link['menu_id'] ) as $child_id ) {
			if ( ! (int) get_post_meta( $child_id, '_menu_item_menu_item_parent', true ) ) {
				update_post_meta( $child_id, '_menu_item_menu_item_parent', (string) $item_id );
			}
			delete_post_meta( $child_id, self::MENU_WANTS_META );
		}
	}

	/**
	 * Items of a menu that carry one of some former menu item IDs under a key.
	 *
	 * @param string $key     MENU_WAS_META or MENU_WANTS_META.
	 * @param int[]  $old_ids Former IDs.
	 * @param int    $menu_id Menu ID.
	 * @return int[]
	 */
	private function menu_items_marked( string $key, array $old_ids, int $menu_id ): array {
		$found = get_posts(
			array(
				'post_type'   => 'nav_menu_item',
				'post_status' => 'any',
				'numberposts' => Snapshotter::menu_link_limit(),
				'fields'      => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only during a restore of a menu link.
				'meta_query'  => array(
					array(
						'key'     => $key,
						'value'   => array_map( 'strval', $old_ids ),
						'compare' => 'IN',
					),
				),
			)
		);

		return array_values(
			array_filter(
				array_map( 'intval', $found ),
				static function ( int $id ) use ( $menu_id ): bool {
					return is_object_in_term( $id, 'nav_menu', $menu_id );
				}
			)
		);
	}

	/**
	 * Whether a delete that stopped half way left this menu link in its menu.
	 *
	 * One that core had only begun to remove is out of its menu already: what is
	 * left of it is deleted, so that the link can be added again.
	 *
	 * @param array<string, mixed> $link    Saved menu link.
	 * @param int                  $term_id Term ID.
	 * @return bool
	 */
	private function menu_link_survived( array $link, int $term_id ): bool {
		$id = (int) ( $link['id'] ?? 0 );
		if ( ! $id || 'nav_menu_item' !== get_post_type( $id ) ) {
			return false;
		}

		$object_id = (string) get_post_meta( $id, '_menu_item_object_id', true );
		if ( '' !== $object_id && (int) $object_id !== $term_id ) {
			return false;
		}

		if ( '' !== $object_id && is_object_in_term( $id, 'nav_menu', (int) $link['menu_id'] ) ) {
			return true;
		}

		if ( ! wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'ids' ) ) ) {
			wp_delete_post( $id, true );
		}

		return false;
	}
}
