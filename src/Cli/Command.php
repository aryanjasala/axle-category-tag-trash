<?php
/**
 * `wp axle-category-tag-trash` commands.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Cli;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Checkpoints;
use AryanX\Axle\CategoryTagTrash\Cleanup;
use AryanX\Axle\CategoryTagTrash\Duplicates;
use AryanX\Axle\CategoryTagTrash\Integrations\WooAttributes;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\Mover;
use AryanX\Axle\CategoryTagTrash\OldAddresses;
use AryanX\Axle\CategoryTagTrash\Purger;
use AryanX\Axle\CategoryTagTrash\Redirects;
use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Trash;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, restores and deletes trashed terms.
 */
final class Command {

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Restore logic.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Purging and emptying.
	 *
	 * @var Purger
	 */
	private Purger $purger;

	/**
	 * Merging terms.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Old term addresses that redirect.
	 *
	 * @var Redirects
	 */
	private Redirects $redirects;

	/**
	 * Visits to the old addresses of trashed terms.
	 *
	 * @var OldAddresses
	 */
	private OldAddresses $old_addresses;

	/**
	 * Clean-up of unused terms.
	 *
	 * @var Cleanup
	 */
	private Cleanup $cleanup;

	/**
	 * Near-duplicate terms.
	 *
	 * @var Duplicates
	 */
	private Duplicates $duplicates;

	/**
	 * Checkpoints of a taxonomy.
	 *
	 * @var Checkpoints
	 */
	private Checkpoints $checkpoints;

	/**
	 * Deleted product attributes.
	 *
	 * @var WooAttributes
	 */
	private WooAttributes $attributes;

	/**
	 * Moving terms between taxonomies.
	 *
	 * @var Mover
	 */
	private Mover $mover;

	/**
	 * Sets up the command.
	 *
	 * @param Trash         $trash     Trashed terms.
	 * @param Restorer      $restorer  Restore logic.
	 * @param Purger        $purger    Purging and emptying.
	 * @param Merger        $merger    Merging terms.
	 * @param Redirects     $redirects     Old term addresses that redirect.
	 * @param OldAddresses  $old_addresses Visits to the old addresses of trashed terms.
	 * @param Cleanup       $cleanup       Clean-up of unused terms.
	 * @param Duplicates    $duplicates    Near-duplicate terms.
	 * @param Mover         $mover         Moving terms between taxonomies.
	 * @param Checkpoints   $checkpoints   Checkpoints of a taxonomy.
	 * @param WooAttributes $attributes    Deleted product attributes.
	 */
	public function __construct( Trash $trash, Restorer $restorer, Purger $purger, Merger $merger, Redirects $redirects, OldAddresses $old_addresses, Cleanup $cleanup, Duplicates $duplicates, Mover $mover, Checkpoints $checkpoints, WooAttributes $attributes ) {
		$this->attributes    = $attributes;
		$this->checkpoints   = $checkpoints;
		$this->cleanup       = $cleanup;
		$this->duplicates    = $duplicates;
		$this->mover         = $mover;
		$this->old_addresses = $old_addresses;
		$this->redirects     = $redirects;
		$this->trash         = $trash;
		$this->restorer      = $restorer;
		$this->purger        = $purger;
		$this->merger        = $merger;
	}

	/**
	 * Lists trashed terms.
	 *
	 * ## OPTIONS
	 *
	 * [--taxonomy=<taxonomy>]
	 * : Only this taxonomy.
	 *
	 * [--format=<format>]
	 * : table, csv, json, count or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_( array $args, array $assoc_args ): void {
		$ids  = array();
		$page = 1;
		do {
			$found   = $this->trash->find(
				array(
					'taxonomy' => Access::taxonomy_name( $assoc_args['taxonomy'] ?? '' ),
					'kind'     => 'list',
					'per_page' => Trash::MAX_PER_PAGE,
					'page'     => $page++,
				)
			);
			$ids     = array_merge( $ids, $found['ids'] );
			$fetched = count( $found['ids'] );
		} while ( Trash::MAX_PER_PAGE === $fetched );
		$format = $assoc_args['format'] ?? 'table';

		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', $ids ) );
			return;
		}

		$rows = array();
		foreach ( $ids as $item_id ) {
			$snapshot  = $this->trash->get( $item_id );
			$attribute = $snapshot ? null : $this->trash->attribute( $item_id );
			if ( $attribute ) {
				$rows[] = array(
					'id'          => $item_id,
					'kind'        => 'attribute',
					'term_id'     => 0,
					'name'        => $attribute['label'],
					'taxonomy'    => $attribute['taxonomy'],
					'objects'     => $attribute['product_count'],
					'merged_into' => 0,
					'deleted'     => get_post_field( 'post_date_gmt', $item_id ),
				);
			}
			if ( $snapshot ) {
				$rows[] = array(
					'id'          => $item_id,
					'kind'        => 'term',
					'term_id'     => $snapshot->term_id,
					'name'        => $snapshot->name,
					'taxonomy'    => $snapshot->taxonomy,
					'objects'     => $snapshot->total_objects(),
					'merged_into' => (int) ( $this->trash->merge_info( $item_id )['target_id'] ?? 0 ),
					'deleted'     => get_post_field( 'post_date_gmt', $item_id ),
				);
			}
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'kind', 'term_id', 'name', 'taxonomy', 'objects', 'merged_into', 'deleted' ) );
	}

	/**
	 * Merges one term into another, and puts the old term in the trash.
	 *
	 * Moves every post of <source> to <target>. Restore the trash item that
	 * this prints to undo it: the source comes back, and the target comes off
	 * only the posts that got it through the merge. Run it again for a merge
	 * that stopped, to finish it.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Term ID or slug to merge away.
	 *
	 * <target>
	 * : Term ID or slug to merge into.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy of both terms, such as post_tag or category.
	 *
	 * [--children=<policy>]
	 * : What happens to the source's child terms: `target` moves them under the target, `parent` moves them up one level. Default `target`, changed by a filter.
	 *
	 * [--dry-run]
	 * : Show what would happen and change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash merge WordPress WordPress --taxonomy=post_tag --dry-run
	 *     wp axle-category-tag-trash merge 12 7 --taxonomy=category
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function merge( array $args, array $assoc_args ): void {
		$taxonomy = Access::taxonomy_name( $assoc_args['taxonomy'] ?? '' );
		$source   = $this->term_id( $args[0], $taxonomy );
		$target   = $this->term_id( $args[1], $taxonomy );
		$children = (string) ( $assoc_args['children'] ?? '' );

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$preview = $this->merger->preview( $source, $target, $taxonomy, $children );
			if ( is_wp_error( $preview ) ) {
				\WP_CLI::error( $preview->get_error_message() );
			}

			\WP_CLI::line( sprintf( 'Would merge "%s" into "%s".', $preview['source_name'], $preview['target_name'] ) );
			\WP_CLI::line( sprintf( '  %d items on the source, %d already on the target, %d would move.', $preview['objects'], $preview['already'], $preview['moving'] ) );
			\WP_CLI::line( sprintf( '  %d child terms (%s), %d menu links.', $preview['children'], $preview['children_policy'], $preview['menu_links'] ) );
			\WP_CLI::line( '  The source goes to the trash. Restore it to undo the merge.' );
			return;
		}

		$result = $this->merger->merge(
			$source,
			$target,
			$taxonomy,
			array(
				'children'   => $children,
				'finish_now' => true,
			) 
		);
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( sprintf( 'Merged "%s" into "%s". %d items moved.', $result['source_name'], $result['target_name'], $result['moved'] ) );
		foreach ( $result['notes'] as $note ) {
			\WP_CLI::line( '  ' . $note );
		}
		if ( $result['item_id'] ) {
			\WP_CLI::line( '  Undo: wp axle-category-tag-trash restore ' . $result['item_id'] );
		}
	}

	/**
	 * Deletes unused terms. They go to the trash, and restoring them undoes the run.
	 *
	 * Terms in a menu, with child terms, or that a redirect leads to are kept.
	 *
	 * ## OPTIONS
	 *
	 * [--taxonomy=<taxonomy>]
	 * : Taxonomy. Default post_tag.
	 *
	 * [--max-posts=<n>]
	 * : Count terms with at most this many posts as unused, 0 or 1. Default 0.
	 *
	 * [--dry-run]
	 * : List what would go and change nothing.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash cleanup --dry-run
	 *     wp axle-category-tag-trash cleanup --taxonomy=post_tag --max-posts=1
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function cleanup( array $args, array $assoc_args ): void {
		$taxonomy  = Access::taxonomy_name( $assoc_args['taxonomy'] ?? 'post_tag' );
		$max_posts = isset( $assoc_args['max-posts'] ) ? absint( $assoc_args['max-posts'] ) : 0;

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$found = $this->cleanup->find( $taxonomy, $max_posts );
			if ( is_wp_error( $found ) ) {
				\WP_CLI::error( $found->get_error_message() );
			}

			\WP_CLI::line( sprintf( '%d unused terms, %d in the next run.', $found['total'], count( $found['ids'] ) ) );
			return;
		}

		$found = $this->cleanup->find( $taxonomy, $max_posts );
		if ( is_wp_error( $found ) ) {
			\WP_CLI::error( $found->get_error_message() );
		}
		if ( 0 === (int) $found['total'] ) {
			\WP_CLI::success( 'No unused terms.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'Move %d unused terms to the trash?', $found['total'] ), $assoc_args );

		$total = 0;
		$items = array();
		$guard = 0;
		do {
			$result = $this->cleanup->run( $taxonomy, $max_posts );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}

			$total += $result['deleted'];
			$items  = array_merge( $items, $result['items'] );
		} while ( $result['remaining'] > 0 && $result['deleted'] > 0 && ++$guard < 1000 );

		\WP_CLI::success( sprintf( '%d unused terms went to the trash.', $total ) );
		if ( $items ) {
			\WP_CLI::line( '  Undo: wp axle-category-tag-trash restore ' . implode( ' ', $items ) );
		}
	}

	/**
	 * Finds near-duplicate terms, and merges them.
	 *
	 * Terms count as duplicates when they only differ in case, accents, spaces, punctuation
	 * or a plural s. The most used term of a group is kept.
	 *
	 * ## OPTIONS
	 *
	 * [--taxonomy=<taxonomy>]
	 * : Taxonomy. Default post_tag.
	 *
	 * [--merge]
	 * : Merge each group into its most used term. Without it, only list the groups.
	 *
	 * [--format=<format>]
	 * : table, csv, json or count when listing.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash duplicates
	 *     wp axle-category-tag-trash duplicates --merge
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function duplicates( array $args, array $assoc_args ): void {
		$taxonomy = Access::taxonomy_name( $assoc_args['taxonomy'] ?? 'post_tag' );
		if ( ! taxonomy_exists( $taxonomy ) ) {
			\WP_CLI::error( 'Unknown taxonomy "' . $taxonomy . '".' );
		}

		$groups = $this->duplicates->groups( $taxonomy, PHP_INT_MAX );

		if ( ! empty( $assoc_args['merge'] ) ) {
			$items  = array();
			$failed = 0;
			foreach ( $groups as $members ) {
				$ids    = wp_list_pluck( $members, 'id' );
				$merged = $this->duplicates->merge_group( $taxonomy, (int) $ids[0], array_slice( $ids, 1 ), true );
				foreach ( $merged['errors'] as $error ) {
					\WP_CLI::warning( $error );
				}
				$items   = array_merge( $items, $merged['items'] );
				$failed += count( $merged['errors'] );
			}

			\WP_CLI::success( sprintf( '%d duplicates merged.', count( $items ) ) );
			if ( $items ) {
				\WP_CLI::line( '  Undo: wp axle-category-tag-trash restore ' . implode( ' ', $items ) );
			}
			if ( $failed ) {
				\WP_CLI::error( sprintf( '%d duplicates were not merged.', $failed ) );
			}
			return;
		}

		$rows = array();
		foreach ( $groups as $index => $members ) {
			foreach ( $members as $position => $member ) {
				$rows[] = array(
					'group'   => $index + 1,
					'term_id' => $member['id'],
					'name'    => $member['name'],
					'slug'    => $member['slug'],
					'posts'   => $member['count'],
					'keep'    => 0 === $position ? 'yes' : '',
				);
			}
		}

		if ( 'count' === ( $assoc_args['format'] ?? '' ) ) {
			\WP_CLI::line( (string) count( $groups ) );
			return;
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'group', 'term_id', 'name', 'slug', 'posts', 'keep' ) );
	}

	/**
	 * Moves terms to another taxonomy, with their posts.
	 *
	 * The old archive addresses redirect to the new ones. Run `move-undo` with the printed ID to undo.
	 *
	 * ## OPTIONS
	 *
	 * <term>...
	 * : Term IDs or slugs in the source taxonomy.
	 *
	 * --from=<taxonomy>
	 * : Taxonomy the terms are in, such as post_tag.
	 *
	 * --to=<taxonomy>
	 * : Taxonomy they go to, such as category.
	 *
	 * [--dry-run]
	 * : Show what would happen and change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash move news events --from=post_tag --to=category --dry-run
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function move( array $args, array $assoc_args ): void {
		$from = Access::taxonomy_name( $assoc_args['from'] ?? '' );
		$to   = Access::taxonomy_name( $assoc_args['to'] ?? '' );
		$ids  = array();
		foreach ( $args as $value ) {
			$ids[] = $this->term_id( (string) $value, $from );
		}

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$rows = $this->mover->preview( $from, $to, $ids );
			if ( is_wp_error( $rows ) ) {
				\WP_CLI::error( $rows->get_error_message() );
			}

			foreach ( $rows as $row ) {
				\WP_CLI::line( sprintf( '%s: %d posts, %d child terms, %s', $row['name'], $row['posts'], $row['children'], '' === $row['problem'] ? 'would move' : 'skipped (' . $row['problem'] . ')' ) );
			}
			return;
		}

		$result = $this->mover->move( $from, $to, $ids );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		foreach ( $result['errors'] as $error ) {
			\WP_CLI::warning( $error );
		}

		\WP_CLI::success( sprintf( '%d terms moved from %s to %s.', count( $result['moved'] ), $from, $to ) );
		foreach ( $result['notes'] as $note ) {
			\WP_CLI::line( '  ' . $note );
		}
		if ( $result['id'] ) {
			\WP_CLI::line( '  Undo: wp axle-category-tag-trash move-undo ' . $result['id'] );
		}
		if ( $result['errors'] ) {
			\WP_CLI::error( sprintf( 'The move left %d problems. See the warnings above.', count( $result['errors'] ) ) );
		}
	}

	/**
	 * Undoes a move of terms between taxonomies.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Move ID that `move` printed.
	 *
	 * @subcommand move-undo
	 *
	 * @param array $args Positional arguments.
	 */
	public function move_undo( array $args ): void {
		$result = $this->mover->undo( sanitize_key( $args[0] ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		foreach ( $result['errors'] as $error ) {
			\WP_CLI::warning( $error );
		}

		\WP_CLI::success( sprintf( '%d terms are back in their old taxonomy.', count( $result['restored'] ) ) );
		if ( $result['errors'] ) {
			\WP_CLI::error( sprintf( 'The undo left %d problems. See the warnings above.', count( $result['errors'] ) ) );
		}
	}

	/**
	 * Finds a term ID from an ID or a slug.
	 *
	 * @param string $value    ID or slug.
	 * @param string $taxonomy Taxonomy name.
	 * @return int
	 */
	private function term_id( string $value, string $taxonomy ): int {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			\WP_CLI::error( 'Unknown taxonomy "' . $taxonomy . '". Pass --taxonomy=<taxonomy>.' );
		}

		$term = ctype_digit( $value ) ? get_term( (int) $value, $taxonomy ) : get_term_by( 'slug', $value, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			\WP_CLI::error( 'No term "' . $value . '" in ' . $taxonomy . '.' );
		}

		return (int) $term->term_id;
	}

	/**
	 * Restores trashed terms.
	 *
	 * Re-attaches every post in this run, even for a term on a million posts, and finishes
	 * restores that were running in the background. A term that was merged away comes back
	 * as an undo of the merge.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Trash item IDs from `wp axle-category-tag-trash list`. The ID of a deleted product
	 * attribute restores the attribute with all its terms.
	 *
	 * [--into-existing]
	 * : For a deleted attribute whose slug is in use again: restore its terms into that attribute.
	 *
	 * [--create-attribute]
	 * : For a term of an attribute that was deleted before attributes were kept: create the
	 * attribute again and restore every such term of it.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function restore( array $args, array $assoc_args = array() ): void {
		$failed = 0;
		foreach ( $args as $item_id ) {
			if ( $this->trash->attribute( (int) $item_id ) ) {
				$into    = ! empty( $assoc_args['into-existing'] );
				$failed += (int) ! $this->report_attribute( $item_id, $this->attributes->restore( (int) $item_id, $into, true ) );
				continue;
			}

			$snapshot = $this->trash->get( (int) $item_id );
			if ( ! empty( $assoc_args['create-attribute'] ) && $snapshot && ! taxonomy_exists( $snapshot->taxonomy ) ) {
				$failed += (int) ! $this->report_attribute( $item_id, $this->attributes->restore_orphans( $snapshot->taxonomy, true ) );
				continue;
			}

			$result = $this->restorer->restore( (int) $item_id, true );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::warning( $item_id . ': ' . $result->get_error_message() );
				++$failed;
				continue;
			}

			\WP_CLI::success( 'Restored term ' . $result['term_id'] . '.' );
			foreach ( $result['notes'] as $note ) {
				\WP_CLI::line( '  ' . $note );
			}
		}

		if ( $failed ) {
			\WP_CLI::error( sprintf( '%d of %d terms were not restored.', $failed, count( $args ) ) );
		}
	}

	/**
	 * Prints how an attribute restore went.
	 *
	 * @param string $item_id Trash item ID asked for.
	 * @param mixed  $result  Result of WooAttributes, an array or a WP_Error.
	 * @return bool Whether everything came back.
	 */
	private function report_attribute( $item_id, $result ): bool {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::warning( $item_id . ': ' . $result->get_error_message() );
			return false;
		}

		foreach ( $result['errors'] as $error ) {
			\WP_CLI::warning( $error );
		}
		\WP_CLI::success( sprintf( 'Restored the attribute with %d terms.', count( $result['restored'] ) ) );
		foreach ( $result['notes'] as $note ) {
			\WP_CLI::line( '  ' . $note );
		}
		if ( $result['edited'] ) {
			\WP_CLI::line( '  Product IDs: ' . implode( ', ', $result['edited'] ) );
		}

		return ! $result['errors'];
	}

	/**
	 * Deletes trashed terms for good.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Trash item IDs from `wp axle-category-tag-trash list`.
	 *
	 * [--all]
	 * : Empty the whole trash.
	 *
	 * [--yes]
	 * : Skip the confirmation with --all.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function delete( array $args, array $assoc_args ): void {
		if ( ! empty( $assoc_args['all'] ) ) {
			\WP_CLI::confirm( 'Delete everything in Axle Category & Tag Trash for good?', $assoc_args );
			$deleted = 0;
			do {
				$result   = $this->purger->empty_trash( 1000 );
				$deleted += $result['deleted'];
			} while ( $result['remaining'] && $result['deleted'] );
			\WP_CLI::success( 'Deleted ' . $deleted . ' trash items.' );
			return;
		}

		$failed = 0;
		foreach ( array_map( 'intval', $args ) as $item_id ) {
			if ( $this->trash->delete( $item_id ) ) {
				\WP_CLI::success( 'Deleted trash item ' . $item_id . '.' );
				continue;
			}
			\WP_CLI::warning( 'No trash item ' . $item_id . '.' );
			++$failed;
		}

		if ( $failed ) {
			\WP_CLI::error( sprintf( '%d of %d items were not deleted.', $failed, count( $args ) ) );
		}
	}

	/**
	 * Lists deleted terms whose old address still gets visits (404s), most visited first.
	 *
	 * Visits are counted for the addresses of trashed terms only, not for known bots,
	 * and only while the address does not redirect.
	 *
	 * ## OPTIONS
	 *
	 * [--min=<visits>]
	 * : Fewest visits in the last seven days.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--taxonomy=<taxonomy>]
	 * : Only this taxonomy.
	 *
	 * [--format=<format>]
	 * : table, csv, json, count or ids (the trash item IDs).
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash old-addresses --min=10
	 *
	 * @subcommand old-addresses
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function old_addresses( array $args, array $assoc_args ): void {
		$rows   = $this->old_addresses->visited( max( 1, (int) ( $assoc_args['min'] ?? 1 ) ), Access::taxonomy_name( $assoc_args['taxonomy'] ?? '' ), false );
		$format = $assoc_args['format'] ?? 'table';

		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'item_id' ) ) );
			return;
		}

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'       => $row['item_id'],
				'name'     => $row['name'],
				'taxonomy' => $row['taxonomy'],
				'old'      => $row['path'],
				'week'     => $row['week'],
				'total'    => $row['total'],
				'last'     => $row['last'] ? gmdate( 'Y-m-d H:i:s', (int) $row['last'] ) : '',
			);
		}

		\WP_CLI\Utils\format_items( $format, $out, array( 'id', 'name', 'taxonomy', 'old', 'week', 'total', 'last' ) );
	}

	/**
	 * Redirects the old address of a deleted term, after the delete.
	 *
	 * Undo it with `wp axle-category-tag-trash redirects remove <old path>`.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Trash item ID from `wp axle-category-tag-trash list`.
	 *
	 * [--term=<term-id>]
	 * : Term in the same taxonomy to send visitors to.
	 *
	 * [--address=<address>]
	 * : Address on this site to send visitors to, such as /blog/. Not --url, which WP-CLI keeps for itself: it picks the site the command runs on.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash redirect-old 31 --term=12
	 *     wp axle-category-tag-trash redirect-old 31 --address=/blog/
	 *
	 * @subcommand redirect-old
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function redirect_old( array $args, array $assoc_args ): void {
		if ( ! isset( $assoc_args['address'] ) && ! isset( $assoc_args['term'] ) ) {
			\WP_CLI::error( 'Say where to send visitors: --term=<term-id> or --address=<address>. --url only picks the site the command runs on.' );
		}
		$target = isset( $assoc_args['address'] ) ? array( 'url' => (string) $assoc_args['address'] ) : array( 'term' => (int) ( $assoc_args['term'] ?? 0 ) );
		$result = $this->old_addresses->redirect( (int) ( $args[0] ?? 0 ), $target, false );

		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::success( 'Redirecting /' . $result['path'] . '/ to ' . $result['new_url'] . '.' );
	}

	/**
	 * Lists or removes the redirects from old term addresses.
	 *
	 * A redirect is added when a term's slug or parent changes, when a term is merged
	 * away, and when a term with a redirect target is deleted. To set a target before
	 * a delete, run `wp term meta update <term> axle_category_tag_trash_redirect_to <target-term-id>`.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : `list` shows the redirects, newest first. `remove` removes the ones named after it, by old path such as `topics/seo`.
	 *
	 * [<path>...]
	 * : Old paths to remove.
	 *
	 * [--taxonomy=<taxonomy>]
	 * : Only this taxonomy, for `list`.
	 *
	 * [--format=<format>]
	 * : table, csv, json, count or ids (the old paths).
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash redirects list --taxonomy=category
	 *     wp axle-category-tag-trash redirects remove topics/seo
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function redirects( array $args, array $assoc_args ): void {
		$action = (string) array_shift( $args );

		if ( 'remove' === $action ) {
			$keys = array();
			foreach ( $args as $path ) {
				$key = Redirects::resolve_key( (string) $path );
				if ( '' === $key ) {
					\WP_CLI::warning( 'No redirect from "' . $path . '".' );
					continue;
				}
				$keys[] = $key;
			}

			$removed = $this->redirects->remove( $keys );
			foreach ( array_keys( $removed ) as $key ) {
				\WP_CLI::success( 'Removed the redirect from ' . $key . '.' );
			}
			if ( count( $keys ) < count( $args ) ) {
				\WP_CLI::error( sprintf( '%d of %d paths have no redirect.', count( $args ) - count( $keys ), count( $args ) ) );
			}
			return;
		}

		if ( 'list' !== $action ) {
			\WP_CLI::error( 'Use "list" or "remove".' );
		}

		$items = array();
		$page  = 1;
		do {
			$found   = Redirects::find(
				array(
					'taxonomy'     => $assoc_args['taxonomy'] ?? '',
					'per_page'     => 500,
					'page'         => $page++,
					'check_access' => false,
				)
			);
			$items   = array_merge( $items, $found['items'] );
			$fetched = count( $found['items'] );
		} while ( 500 === $fetched );
		$format = $assoc_args['format'] ?? 'table';

		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', wp_list_pluck( $items, 'path' ) ) );
			return;
		}

		$rows = array();
		foreach ( $items as $row ) {
			$rows[] = array(
				'old'      => $row['path'],
				'new'      => $row['new_url'],
				'taxonomy' => $row['taxonomy'],
				'kind'     => $row['kind'],
				'hits'     => $row['hits'],
				'created'  => gmdate( 'Y-m-d H:i:s', (int) $row['created'] ),
			);
		}

		\WP_CLI\Utils\format_items( $format, $rows, array( 'old', 'new', 'taxonomy', 'kind', 'hits', 'created' ) );
	}

	/**
	 * Saves, compares and goes back to checkpoints of a taxonomy.
	 *
	 * A checkpoint holds the terms of a taxonomy (names, slugs, parents) and which posts have which. Going
	 * back restores deleted terms, names, slugs and parents, and fixes the posts of each term. Terms and
	 * posts made since are left alone, and a checkpoint of now is taken first so going back can be undone.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, create, diff, restore or delete.
	 *
	 * [<id>]
	 * : Checkpoint ID, for diff, restore and delete.
	 *
	 * [--taxonomy=<taxonomy>]
	 * : Taxonomy for list and create. Default category.
	 *
	 * [--label=<label>]
	 * : Name of the new checkpoint.
	 *
	 * [--yes]
	 * : Skip the confirmation before going back.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-category-tag-trash checkpoint create --taxonomy=category --label="Before the import"
	 *     wp axle-category-tag-trash checkpoint diff 42
	 *     wp axle-category-tag-trash checkpoint restore 42 --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function checkpoint( array $args, array $assoc_args ): void {
		$action   = (string) array_shift( $args );
		$id       = (int) ( $args[0] ?? 0 );
		$taxonomy = Access::taxonomy_name( $assoc_args['taxonomy'] ?? 'category' );

		if ( 'list' === $action ) {
			$rows = array();
			foreach ( $this->checkpoints->all( $taxonomy ) as $one ) {
				$rows[] = array(
					'id'       => $one['id'],
					'title'    => $one['title'],
					'taxonomy' => $one['taxonomy'],
					'terms'    => $one['terms'],
					'links'    => $one['links'],
					'taken'    => gmdate( 'Y-m-d H:i', $one['time'] ),
					'auto'     => $one['auto'] ? 'yes' : 'no',
				);
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'title', 'taxonomy', 'terms', 'links', 'taken', 'auto' ) );
			return;
		}

		if ( 'create' === $action ) {
			$made = $this->checkpoints->take( $taxonomy, (string) ( $assoc_args['label'] ?? '' ) );
			if ( is_wp_error( $made ) ) {
				\WP_CLI::error( $made->get_error_message() );
			}
			\WP_CLI::success( sprintf( 'Checkpoint %d saved.', $made ) );
			return;
		}

		if ( 'delete' === $action ) {
			if ( ! $this->checkpoints->delete( $id ) ) {
				\WP_CLI::error( 'No such checkpoint.' );
			}
			\WP_CLI::success( sprintf( 'Checkpoint %d deleted.', $id ) );
			return;
		}

		if ( 'diff' === $action || 'restore' === $action ) {
			$diff = $this->checkpoints->diff( $id );
			if ( is_wp_error( $diff ) ) {
				\WP_CLI::error( $diff->get_error_message() );
			}

			$gain = 0;
			$lose = 0;
			foreach ( $diff['links'] as $links ) {
				$gain += $links['gain'];
				$lose += $links['lose'];
			}
			\WP_CLI::line( sprintf( '%d deleted terms, %d changed, %d made since. %d posts would get a term back, %d would lose one.', count( $diff['deleted'] ), count( $diff['changed'] ), count( $diff['added'] ), $gain, $lose ) );
			if ( 'diff' === $action ) {
				return;
			}

			\WP_CLI::confirm( 'Go back to this checkpoint?', $assoc_args );
			$result = $this->checkpoints->restore( $id, true );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}
			\WP_CLI::success( sprintf( '%d terms restored, %d updated, %d post links added, %d removed.', $result['recreated'], $result['updated'], $result['gained'], $result['lost'] ) );
			foreach ( $result['notes'] as $note ) {
				\WP_CLI::line( '  ' . $note );
			}
			\WP_CLI::line( '  Undo: wp axle-category-tag-trash checkpoint restore ' . $result['safety'] );
			return;
		}

		\WP_CLI::error( 'Use list, create, diff, restore or delete.' );
	}
}
