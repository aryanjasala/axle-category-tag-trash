<?php
/**
 * Makes what pointed at a term follow it when the term is merged, moved, or deleted with a redirect target.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the Query Loops, Latest Posts blocks and navigation links that name a term, and puts them back on Undo.
 *
 * Only the opening comment of each block that changes is rewritten. The rest of a post is not parsed and written
 * again, so nothing else in it can change. What was changed is kept per action: the comment as it was and as it is now.
 */
final class References implements Service {

	/**
	 * Option with the changes of the last actions, keyed by action. Not autoloaded.
	 */
	public const OPTION = 'axle_category_tag_trash_followed';

	/**
	 * Transient prefix for the notes about deletes, per user, so the term screen can say what followed.
	 */
	private const NOTES_PREFIX = 'axle_category_tag_trash_follow_notes_';

	/**
	 * The opening comment of the blocks that can name a term: prefix, block, attributes, suffix.
	 */
	private const COMMENT = '~(<!--\s+wp:(?:core/)?(query|latest-posts|navigation-link|navigation-submenu)\s+)(\{.*?\})(\s+/?-->)~s';

	/**
	 * Finds what uses a term.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Notes about the follow of this request, by key of the action.
	 *
	 * @var array<string, string[]>
	 */
	private array $notes = array();

	/**
	 * Terms about to be deleted that have a redirect target, by term ID: the term, its address, the target and the trash item.
	 *
	 * @var array<int, array{term: \WP_Term, url: string, target: int, item: int}>
	 */
	private array $deleting = array();

	/**
	 * Sets up the service.
	 *
	 * @param Usage $usage Finds what uses a term.
	 */
	public function __construct( Usage $usage ) {
		$this->usage = $usage;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'pre_delete_term', array( $this, 'before_delete' ), 10, 2 );
		add_action( 'axle_category_tag_trash_trashed', array( $this, 'note_item' ), 10, 2 );
		add_action( 'delete_term', array( $this, 'after_delete' ), 20, 3 );
		add_action( 'axle_category_tag_trash_restored', array( $this, 'after_restore' ), 10, 3 );
		add_action( 'axle_category_tag_trash_merged', array( $this, 'after_merge' ), 10, 3 );
		add_action( 'axle_category_tag_trash_merge_undone', array( $this, 'after_merge_undo' ), 10, 3 );
		add_action( 'axle_category_tag_trash_moved', array( $this, 'after_move' ), 10, 4 );
		add_action( 'axle_category_tag_trash_move_undone', array( $this, 'after_move_undo' ), 10, 1 );
		add_filter( 'axle_category_tag_trash_merge_notes', array( $this, 'merge_notes' ), 10, 2 );
		add_filter( 'axle_category_tag_trash_move_notes', array( $this, 'move_notes' ), 10, 2 );
	}

	/**
	 * Whether merges and moves carry the blocks that use a term along.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether a merge, a move, or a delete with a redirect target rewrites the Query Loops, Latest Posts blocks and navigation links that use the term.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'axle_category_tag_trash_follow_references', true );
	}

	/**
	 * Most changed blocks that are kept for Undo, per action.
	 *
	 * @return int
	 */
	public static function change_limit(): int {
		/**
		 * Filters how many changed blocks one merge or move keeps for Undo. Past it, blocks are still changed but cannot be put back by Undo.
		 *
		 * @param int $limit Default 2000, at least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_follow_change_limit', 2000 ) );
	}

	/**
	 * Most past actions whose changes are kept for Undo.
	 *
	 * @return int
	 */
	public static function keep_records(): int {
		/**
		 * Filters how many past merges and moves keep their block changes for Undo.
		 *
		 * @param int $count Default 20, at least 1.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_follow_records', 20 ) );
	}

	/**
	 * The block name for a taxonomy in a navigation link: tags are "tag", the rest use their own name.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	public static function link_type( string $taxonomy ): string {
		return 'post_tag' === $taxonomy ? 'tag' : $taxonomy;
	}

	/**
	 * Rewrites the blocks of some content that use a term.
	 *
	 * @param string $content Post content.
	 * @param array  $rule {
	 *     What to change.
	 *
	 *     @type string $from_taxonomy Taxonomy of the old term.
	 *     @type int    $from_id       Old term ID.
	 *     @type string $to_taxonomy   Taxonomy of the new term.
	 *     @type int    $to_id         New term ID.
	 *     @type string $from_url      Address of the old term, to follow in navigation links. Optional.
	 *     @type string $to_url        Address of the new term. Optional.
	 *     @type string $to_name       Name of the new term, for Latest Posts blocks. Optional.
	 * }
	 * @return array{content: string, changes: array<int, array{0: string, 1: string}>, left: int} The new content, the comments as they were and are now, and how many blocks use the term in a way that cannot follow.
	 */
	public static function rewrite( string $content, array $rule ): array {
		$changes = array();
		$left    = 0;

		$new = preg_replace_callback(
			self::COMMENT,
			static function ( array $found ) use ( $rule, &$changes, &$left ): string {
				$attrs = json_decode( $found[3] );
				if ( ! $attrs instanceof \stdClass ) {
					return $found[0];
				}

				$result = self::rewrite_block( $found[2], $attrs, $rule );
				$left  += $result['left'];
				if ( ! $result['changed'] ) {
					return $found[0];
				}

				$comment   = $found[1] . serialize_block_attributes( (array) $attrs ) . $found[4];
				$changes[] = array( $found[0], $comment );

				return $comment;
			},
			$content
		);

		return array(
			'content' => is_string( $new ) ? $new : $content,
			'changes' => $changes,
			'left'    => $left,
		);
	}

	/**
	 * Changes the attributes of one block in place.
	 *
	 * @param string    $block Block name without `core/`.
	 * @param \stdClass $attrs Decoded attributes.
	 * @param array     $rule  See rewrite().
	 * @return array{changed: bool, left: int}
	 */
	private static function rewrite_block( string $block, \stdClass $attrs, array $rule ): array {
		$from_tax = (string) $rule['from_taxonomy'];
		$from_id  = (int) $rule['from_id'];
		$to_tax   = (string) $rule['to_taxonomy'];
		$to_id    = (int) $rule['to_id'];
		$same     = $from_tax === $to_tax;

		if ( 'query' === $block ) {
			if ( ! isset( $attrs->query ) || ! $attrs->query instanceof \stdClass ) {
				return array(
					'changed' => false,
					'left'    => 0,
				);
			}

			$query   = json_decode( (string) wp_json_encode( $attrs->query ), true );
			$changed = is_array( $query ) && self::rewrite_query( $query, $from_tax, $from_id, $to_tax, $to_id );
			if ( $changed ) {
				$attrs->query = json_decode( (string) wp_json_encode( $query ) );
			}

			return array(
				'changed' => $changed,
				'left'    => 0,
			);
		}

		if ( 'latest-posts' === $block ) {
			if ( 'category' !== $from_tax || ! isset( $attrs->categories ) || ! is_array( $attrs->categories ) ) {
				return array(
					'changed' => false,
					'left'    => 0,
				);
			}

			$uses = false;
			foreach ( $attrs->categories as $index => $category ) {
				$id = is_object( $category ) ? (int) ( $category->id ?? 0 ) : (int) $category;
				if ( $id !== $from_id ) {
					continue;
				}
				$uses = true;
				if ( ! $same ) {
					break;
				}
				if ( is_object( $category ) ) {
					$category->id = $to_id;
					if ( isset( $category->value ) && '' !== (string) ( $rule['to_name'] ?? '' ) ) {
						$category->value = (string) $rule['to_name'];
					}
				} else {
					$attrs->categories[ $index ] = $to_id;
				}
			}

			if ( $uses && $same ) {
				$attrs->categories = self::unique_categories( $attrs->categories );
			}

			return array(
				'changed' => $uses && $same,
				'left'    => $uses && ! $same ? 1 : 0,
			);
		}

		// A navigation link or submenu.
		$types = 'post_tag' === $from_tax ? array( 'tag', 'post_tag' ) : array( $from_tax );
		if ( 'taxonomy' !== ( $attrs->kind ?? '' ) || (int) ( $attrs->id ?? 0 ) !== $from_id || ! in_array( (string) ( $attrs->type ?? '' ), $types, true ) ) {
			return array(
				'changed' => false,
				'left'    => 0,
			);
		}

		$attrs->id   = $to_id;
		$attrs->type = self::link_type( $to_tax );
		if ( '' !== (string) ( $rule['to_url'] ?? '' ) && isset( $attrs->url ) && '' !== (string) ( $rule['from_url'] ?? '' ) && untrailingslashit( (string) $attrs->url ) === untrailingslashit( (string) $rule['from_url'] ) ) {
			$attrs->url = (string) $rule['to_url'];
		}

		return array(
			'changed' => true,
			'left'    => 0,
		);
	}

	/**
	 * Drops repeated categories of a Latest Posts block, keeping the first.
	 *
	 * @param array $categories Categories, as IDs or objects with an id.
	 * @return array
	 */
	private static function unique_categories( array $categories ): array {
		$seen = array();
		$kept = array();
		foreach ( $categories as $category ) {
			$id = is_object( $category ) ? (int) ( $category->id ?? 0 ) : (int) $category;
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$kept[]      = $category;
		}

		return $kept;
	}

	/**
	 * Changes the filter of a Query Loop.
	 *
	 * Reads and keeps the two ways the filter is stored: `{"category":[4]}` and, since WordPress 7.0,
	 * `{"include":{"category":[4]},"exclude":{...}}`, plus the early `categoryIds` and `tagIds`.
	 *
	 * @param array  $query    The block's query attribute, changed in place.
	 * @param string $from_tax Old taxonomy.
	 * @param int    $from_id  Old term ID.
	 * @param string $to_tax   New taxonomy.
	 * @param int    $to_id    New term ID.
	 * @return bool Whether anything changed.
	 */
	private static function rewrite_query( array &$query, string $from_tax, int $from_id, string $to_tax, int $to_id ): bool {
		$changed = false;
		$tax     = isset( $query['taxQuery'] ) && is_array( $query['taxQuery'] ) ? $query['taxQuery'] : array();
		$nested  = $tax && ! array_diff( array_keys( $tax ), array( 'include', 'exclude' ) );
		$groups  = $nested ? array( 'include', 'exclude' ) : array( '' );

		foreach ( $groups as $group ) {
			$lists = $nested ? ( isset( $tax[ $group ] ) && is_array( $tax[ $group ] ) ? $tax[ $group ] : array() ) : $tax;
			$ids   = array_map( 'intval', (array) ( $lists[ $from_tax ] ?? array() ) );

			// The early attributes are a plain include for category and post_tag.
			$legacy = '';
			if ( '' === $group || 'include' === $group ) {
				$legacy = 'category' === $from_tax ? 'categoryIds' : ( 'post_tag' === $from_tax ? 'tagIds' : '' );
			}
			$old_ids = '' !== $legacy ? array_map( 'intval', (array) ( $query[ $legacy ] ?? array() ) ) : array();

			$in_list   = in_array( $from_id, $ids, true );
			$in_legacy = in_array( $from_id, $old_ids, true );
			if ( ! $in_list && ! $in_legacy ) {
				continue;
			}

			if ( $in_list ) {
				$lists[ $from_tax ] = array_values( array_diff( $ids, array( $from_id ) ) );
				if ( ! $lists[ $from_tax ] ) {
					unset( $lists[ $from_tax ] );
				}
			}
			if ( $in_legacy ) {
				$query[ $legacy ] = array_values( array_diff( $old_ids, array( $from_id ) ) );
				if ( ! $query[ $legacy ] ) {
					unset( $query[ $legacy ] );
				}
			}

			$target           = array_map( 'intval', (array) ( $lists[ $to_tax ] ?? array() ) );
			$target[]         = $to_id;
			$lists[ $to_tax ] = array_values( array_unique( $target ) );
			if ( $nested ) {
				$tax[ $group ] = $lists;
			} else {
				$tax = $lists;
			}
			$changed = true;
		}

		if ( $changed ) {
			$query['taxQuery'] = $tax;
		}

		return $changed;
	}

	/**
	 * Remembers a term with a redirect target before it is deleted: its address is gone afterwards.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function before_delete( $term_id, $taxonomy ): void {
		$term_id  = (int) $term_id;
		$taxonomy = (string) $taxonomy;

		// A merge deletes its source too, and moves the blocks to the merge target itself.
		if ( Snapshotter::is_quiet() || ! self::enabled() || ! Redirects::enabled() || ! Redirects::supports( $taxonomy ) ) {
			return;
		}

		$target = (int) get_term_meta( $term_id, Redirects::TARGET_META, true );
		$term   = $target > 0 && $target !== $term_id ? get_term( $term_id, $taxonomy ) : null;
		if ( $term instanceof \WP_Term ) {
			$this->deleting[ $term_id ] = array(
				'term'   => clone $term,
				'url'    => $this->url( $term ),
				'target' => $target,
				'item'   => 0,
			);
		}
	}

	/**
	 * Notes that the deleted term was kept in the trash, so there is an Undo for it.
	 *
	 * @param int   $item_id  Trash item ID.
	 * @param mixed $snapshot What was saved, a Snapshot.
	 */
	public function note_item( $item_id, $snapshot ): void {
		if ( $snapshot instanceof Snapshot && isset( $this->deleting[ $snapshot->term_id ] ) ) {
			$this->deleting[ $snapshot->term_id ]['item'] = (int) $item_id;
		}
	}

	/**
	 * Points the blocks of a deleted term at its redirect target.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function after_delete( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );
		$term_id = (int) $term_id;
		$pending = $this->deleting[ $term_id ] ?? null;
		unset( $this->deleting[ $term_id ] );

		// Without a trash item there would be no Undo, so nothing is rewritten.
		if ( ! $pending || ! $pending['item'] ) {
			return;
		}

		$target = get_term( $pending['target'], (string) $taxonomy );
		if ( ! $target instanceof \WP_Term ) {
			return;
		}

		$notes = $this->follow( self::delete_key( (string) $taxonomy, $term_id ), array( array( $pending['term'], $target, $pending['url'] ) ) );
		$user  = get_current_user_id();
		if ( $notes && $user ) {
			$kept = get_transient( self::NOTES_PREFIX . $user );
			$kept = is_array( $kept ) ? $kept : array();

			$kept[ $taxonomy . ':' . $term_id ] = $notes;
			set_transient( self::NOTES_PREFIX . $user, array_slice( $kept, -50, null, true ), 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Puts the blocks back after a deleted term was restored with its ID.
	 *
	 * @param int    $term_id  Restored term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @param mixed  $snapshot What was saved, a Snapshot.
	 */
	public function after_restore( $term_id, $taxonomy, $snapshot ): void {
		// Under another ID the old comments would name a term that is not this one, so the blocks stay on the target.
		if ( $snapshot instanceof Snapshot && (int) $term_id === $snapshot->term_id ) {
			$this->undo( self::delete_key( (string) $taxonomy, $snapshot->term_id ) );
		}
	}

	/**
	 * Takes the notes about what followed the current user's deletes, once.
	 *
	 * @param string $term Only the term named `taxonomy:id`, or all of them when empty.
	 * @return string[]
	 */
	public static function take_delete_notes( string $term = '' ): array {
		$user = get_current_user_id();
		$kept = $user ? get_transient( self::NOTES_PREFIX . $user ) : false;
		if ( ! is_array( $kept ) ) {
			return array();
		}

		$taken = '' === $term ? $kept : array_intersect_key( $kept, array( $term => true ) );
		$rest  = array_diff_key( $kept, $taken );
		if ( $rest ) {
			set_transient( self::NOTES_PREFIX . $user, $rest, 5 * MINUTE_IN_SECONDS );
		} else {
			delete_transient( self::NOTES_PREFIX . $user );
		}

		return $taken ? array_merge( ...array_values( $taken ) ) : array();
	}

	/**
	 * Follows a merge.
	 *
	 * @param int   $item_id Trash item ID of the merged-away term.
	 * @param mixed $source  The term merged away.
	 * @param mixed $target  The term that received the objects.
	 */
	public function after_merge( $item_id, $source, $target ): void {
		unset( $item_id );
		if ( ! $source instanceof \WP_Term || ! $target instanceof \WP_Term || ! self::enabled() ) {
			return;
		}

		$key                 = self::merge_key( $source->taxonomy, (int) $source->term_id );
		$this->notes[ $key ] = $this->follow( $key, array( array( $source, $target ) ) );
	}

	/**
	 * Puts the blocks back after a merge was undone.
	 *
	 * @param int    $term_id   Restored source term ID.
	 * @param int    $target_id Term ID the source was merged into.
	 * @param string $taxonomy  Taxonomy name.
	 */
	public function after_merge_undo( $term_id, $target_id, $taxonomy ): void {
		unset( $target_id );
		$this->undo( self::merge_key( (string) $taxonomy, (int) $term_id ) );
	}

	/**
	 * Follows a move of terms to another taxonomy.
	 *
	 * @param string $id       Move ID.
	 * @param string $from     Taxonomy the terms left.
	 * @param string $to       Taxonomy they are in now.
	 * @param int[]  $term_ids Terms that moved.
	 */
	public function after_move( $id, $from, $to, $term_ids ): void {
		if ( ! self::enabled() ) {
			return;
		}

		$key   = self::move_key( (string) $id );
		$pairs = array();
		foreach ( (array) $term_ids as $term_id ) {
			$new = get_term( (int) $term_id, (string) $to );
			if ( ! $new instanceof \WP_Term ) {
				continue;
			}
			// The term as it was named in the old taxonomy, for its old address.
			$old           = clone $new;
			$old->taxonomy = (string) $from;
			$pairs[]       = array( $old, $new );
		}

		$this->notes[ $key ] = $pairs ? $this->follow( $key, $pairs ) : array();
	}

	/**
	 * Puts the blocks back after a move was undone.
	 *
	 * @param string $id       Move ID.
	 */
	public function after_move_undo( $id ): void {
		$this->undo( self::move_key( (string) $id ) );
	}

	/**
	 * Adds what a merge changed to its notes.
	 *
	 * @param string[] $notes  Notes so far.
	 * @param mixed    $source The term merged away.
	 * @return string[]
	 */
	public function merge_notes( $notes, $source ): array {
		$notes = (array) $notes;
		if ( ! $source instanceof \WP_Term ) {
			return $notes;
		}

		return array_merge( $notes, $this->notes[ self::merge_key( $source->taxonomy, (int) $source->term_id ) ] ?? array() );
	}

	/**
	 * Adds what a move changed to its notes.
	 *
	 * @param string[] $notes Notes so far.
	 * @param string   $id    Move ID.
	 * @return string[]
	 */
	public function move_notes( $notes, $id ): array {
		return array_merge( (array) $notes, $this->notes[ self::move_key( (string) $id ) ] ?? array() );
	}

	/**
	 * Key of the record of a merge.
	 *
	 * @param string $taxonomy Taxonomy of the merged-away term.
	 * @param int    $term_id  Its ID.
	 * @return string
	 */
	public static function merge_key( string $taxonomy, int $term_id ): string {
		return 'merge:' . $taxonomy . ':' . $term_id;
	}

	/**
	 * Key of the record of a move.
	 *
	 * @param string $id Move ID.
	 * @return string
	 */
	public static function move_key( string $id ): string {
		return 'move:' . $id;
	}

	/**
	 * Key of the record of a delete.
	 *
	 * @param string $taxonomy Taxonomy of the deleted term.
	 * @param int    $term_id  Its ID.
	 * @return string
	 */
	public static function delete_key( string $taxonomy, int $term_id ): string {
		return 'delete:' . $taxonomy . ':' . $term_id;
	}

	/**
	 * Rewrites what uses the old terms, and keeps what it changed.
	 *
	 * @param string                        $key   Key of the record.
	 * @param array<int, array<int, mixed>> $pairs Each old term, with its old taxonomy (it need not exist any more), the term that replaces it, and optionally the old address.
	 * @return string[] Notes saying what was changed.
	 */
	private function follow( string $key, array $pairs ): array {
		global $wpdb;

		$rules = array();
		$olds  = array();
		foreach ( $pairs as $pair ) {
			list( $old, $new ) = $pair;
			$olds[]            = $old;
			$rules[]           = array(
				'from_taxonomy' => $old->taxonomy,
				'from_id'       => (int) $old->term_id,
				'to_taxonomy'   => $new->taxonomy,
				'to_id'         => (int) $new->term_id,
				'from_url'      => $pair[2] ?? $this->url( $old ),
				'to_url'        => $this->url( $new ),
				'to_name'       => $new->name,
			);
		}
		$last = $pairs[ count( $pairs ) - 1 ][1];

		$keep    = self::change_limit();
		$records = self::records();
		$kept    = isset( $records[ $key ]['posts'] ) ? (array) $records[ $key ]['posts'] : array();
		$count   = 0;
		foreach ( $kept as $changes ) {
			$count += count( (array) $changes );
		}

		$places  = 0;
		$blocks  = 0;
		$skipped = 0;
		$left    = 0;
		$rows    = $this->usage->content_rows( $olds );
		foreach ( $rows as $row ) {
			$result = array(
				'content' => (string) $row->post_content,
				'changes' => array(),
			);
			foreach ( $rules as $rule ) {
				$step              = self::rewrite( $result['content'], $rule );
				$left             += $step['left'];
				$result['content'] = $step['content'];
				$result['changes'] = array_merge( $result['changes'], $step['changes'] );
			}
			if ( ! $result['changes'] ) {
				continue;
			}

			$post_id = (int) $row->ID;
			if ( get_current_user_id() > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
				++$skipped;
				continue;
			}

			// The post as it was, in its revisions, before the first write.
			if ( function_exists( 'wp_save_post_revision' ) && post_type_supports( (string) $row->post_type, 'revisions' ) ) {
				wp_save_post_revision( $post_id );
			}

			// Core has no function that writes post content without running the content filters, which would rewrite more than these comments.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_content'      => $result['content'],
					'post_modified'     => current_time( 'mysql' ),
					'post_modified_gmt' => current_time( 'mysql', true ),
				),
				array( 'ID' => $post_id )
			);
			clean_post_cache( $post_id );

			++$places;
			$blocks += count( $result['changes'] );
			if ( $count < $keep ) {
				$room             = $keep - $count;
				$kept[ $post_id ] = array_merge( (array) ( $kept[ $post_id ] ?? array() ), array_slice( $result['changes'], 0, $room ) );
				$count           += min( $room, count( $result['changes'] ) );
			}
		}

		if ( $kept ) {
			$records[ $key ] = array(
				'time'  => time(),
				'posts' => $kept,
			);
			self::save_records( $records );
		}

		/**
		 * Fires after the blocks that used a term were pointed at its replacement.
		 *
		 * @param string $key    Key of the merge, the move or the delete.
		 * @param array  $pairs  Each old term and the term that replaces it.
		 * @param int    $places Posts, templates, patterns and navigation menus that were changed.
		 * @param int    $blocks Blocks that were changed.
		 */
		do_action( 'axle_category_tag_trash_followed', $key, $pairs, $places, $blocks );

		$notes = array();
		if ( $blocks ) {
			$notes[] = sprintf(
				/* translators: 1: number of blocks, 2: number of posts and templates, 3: term name. */
				_n( '%1$s block in %2$s place now uses "%3$s". Undo puts it back.', '%1$s blocks in %2$s places now use "%3$s". Undo puts them back.', $blocks, 'axle-category-tag-trash' ),
				number_format_i18n( $blocks ),
				number_format_i18n( $places ),
				1 === count( $pairs ) ? $last->name : __( 'the new taxonomy', 'axle-category-tag-trash' )
			);
		}
		if ( $skipped ) {
			$notes[] = sprintf(
				/* translators: %s: number of posts. */
				_n( '%s place you cannot edit still names the old term.', '%s places you cannot edit still name the old term.', $skipped, 'axle-category-tag-trash' ),
				number_format_i18n( $skipped )
			);
		}
		if ( $left ) {
			$notes[] = sprintf(
				/* translators: %s: number of blocks. */
				_n( '%s Latest Posts block still names the old category. Pick the new one in the editor.', '%s Latest Posts blocks still name the old category. Pick the new one in the editor.', $left, 'axle-category-tag-trash' ),
				number_format_i18n( $left )
			);
		}

		return $notes;
	}

	/**
	 * Address of a term's archive, or an empty string.
	 *
	 * @param \WP_Term $term The term.
	 * @return string
	 */
	private function url( \WP_Term $term ): string {
		$link = get_term_link( $term );

		return is_string( $link ) ? $link : '';
	}

	/**
	 * Puts back the blocks a merge or a move changed, unless they were changed again since.
	 *
	 * @param string $key Key of the record.
	 * @return int Blocks that were put back.
	 */
	public function undo( string $key ): int {
		global $wpdb;

		$records = self::records();
		if ( empty( $records[ $key ]['posts'] ) ) {
			return 0;
		}

		$restored = 0;
		foreach ( (array) $records[ $key ]['posts'] as $post_id => $changes ) {
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( get_current_user_id() > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}

			$content = (string) $post->post_content;
			$count   = 0;
			// Last change first: a block changed by two rules goes back through the middle step.
			foreach ( array_reverse( (array) $changes ) as $change ) {
				$at = strpos( $content, (string) $change[1] );
				if ( false === $at ) {
					continue;
				}
				$content = substr_replace( $content, (string) $change[0], $at, strlen( (string) $change[1] ) );
				++$count;
			}

			if ( ! $count ) {
				continue;
			}

			if ( function_exists( 'wp_save_post_revision' ) && post_type_supports( $post->post_type, 'revisions' ) ) {
				wp_save_post_revision( $post_id );
			}

			// See follow(): the content filters would rewrite more than the comments that changed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_content'      => $content,
					'post_modified'     => current_time( 'mysql' ),
					'post_modified_gmt' => current_time( 'mysql', true ),
				),
				array( 'ID' => $post_id )
			);
			clean_post_cache( $post_id );
			$restored += $count;
		}

		unset( $records[ $key ] );
		self::save_records( $records );

		return $restored;
	}

	/**
	 * What past actions changed.
	 *
	 * @return array<string, array{time: int, posts: array<int, array<int, array{0: string, 1: string}>>}>
	 */
	public static function records(): array {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Saves the records, keeping the newest.
	 *
	 * @param array $records Records by key.
	 */
	private static function save_records( array $records ): void {
		uasort(
			$records,
			static function ( array $a, array $b ): int {
				return (int) ( $b['time'] ?? 0 ) <=> (int) ( $a['time'] ?? 0 );
			}
		);

		update_option( self::OPTION, array_slice( $records, 0, self::keep_records(), true ), false );
	}
}
