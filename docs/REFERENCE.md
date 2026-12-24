# Reference

## Hooks

| Hook | Type | Use |
| --- | --- | --- |
| `axle_category_tag_trash_supports_taxonomy` | filter | `( bool $keep, string $taxonomy )`. Return `false` to delete a taxonomy's terms for good, as WordPress normally does. Menus (`nav_menu`) are never kept |
| `axle_category_tag_trash_keep_term` | filter | `( bool $keep, WP_Term $term )`. Whether one deleted term goes to the trash, for example to let empty tags go for good |
| `axle_category_tag_trash_retention_days` | filter | `( int $days )`. Days a trashed term is kept. Wins over the setting on the screen |
| `axle_category_tag_trash_retention_choices` | filter | `( int[] $days )`. Periods offered on the screen. Default 7, 30, 90 and 365 |
| `axle_category_tag_trash_undo_seconds` | filter | `( int $seconds )`. How long the Undo notice after a bulk delete stays. Default 300 |
| `axle_category_tag_trash_keep_attribute` | filter | `( bool $keep, array $attribute )`. Whether a deleted WooCommerce product attribute is kept as one item. `$attribute` has `id`, `slug`, `label`, `type`, `order_by`, `public`, `taxonomy` and `product_count`. When `false`, its terms still go to the trash one by one |
| `axle_category_tag_trash_attribute_args` | filter | `( array $args, array $attribute )`. What a restored attribute is created with, the arguments of `wc_create_attribute()`. The slug cannot be changed, products find the attribute by it |
| `axle_category_tag_trash_attribute_trashed` | action | `( int $item_id, array $attribute )`. A deleted attribute and its terms landed in the trash |
| `axle_category_tag_trash_attribute_restored` | action | `( int $attribute_id, string $taxonomy, array $stats )`. An attribute is back. `$stats` holds `restored` (term IDs), `notes`, `errors`, `queued` (terms left for WP-Cron) and `edited` (up to 20 products that need the attribute added again) |
| `axle_category_tag_trash_trashed` | action | `( int $item_id, Snapshot $snapshot )`. A deleted term landed in the trash |
| `axle_category_tag_trash_deleted` | action | `( int $item_id, Snapshot $snapshot )`. A trashed term is about to be deleted for good: Empty trash, Delete permanently or the daily clean-up. Not on restore |
| `axle_category_tag_trash_purged` | action | `( int $deleted )`. The daily clean-up deleted this many expired terms |
| `axle_category_tag_trash_restored` | action | `( int $term_id, string $taxonomy, Snapshot $snapshot, int[] $object_ids )`. Fires once the term is back. `$object_ids` holds the objects re-attached in that request, at most 5,000 |
| `axle_category_tag_trash_objects_restored` | action | `( int $term_id, string $taxonomy, int[] $object_ids )`. Fires for every batch of objects re-attached, in the request and in the background |
| `axle_category_tag_trash_restore_complete` | action | `( int $term_id, string $taxonomy, Snapshot $snapshot )`. Fires once every object is back |
| `axle_category_tag_trash_restore_batch_size` | filter | `( int $size )`. Objects re-attached per request or cron run. Default 5000 |
| `axle_category_tag_trash_restore_items_now` | filter | `( int $items )`. Terms a bulk restore or an Undo after a bulk delete brings back during the request. The rest are restored in the background through WP-Cron. Default 50 |
| `axle_category_tag_trash_delete_check` | filter | `( bool $enabled, string $taxonomy )`. Whether deleting a term of the taxonomy first shows what still uses it, on the term list and edit screens. Default `true` for every taxonomy whose deleted terms go to the trash |
| `axle_category_tag_trash_usage` | filter | `( array $items, WP_Term $term )`. The places shown as still using a term. Each item has `kind`, `place` (what and where, as text), `url` (where to edit it, or empty) and `effect` (what happens after the delete). Add your plugin's own blocks or shortcodes here |
| `axle_category_tag_trash_usage_effects` | filter | `( array $effects )`. What the delete check says happens to each kind of place: `query`, `query_exclude`, `latest_posts`, `navigation_link`, `menu_link` and `address_link` |
| `axle_category_tag_trash_usage_posts_checked` | filter | `( int $limit )`. Posts, pages and other content the delete check reads, the most recently changed first. Default 2000 |
| `axle_category_tag_trash_usage_templates_checked` | filter | `( int $limit )`. Templates, template parts, patterns and navigation menus the delete check reads. Default 500 |
| `axle_category_tag_trash_usage_menu_links_checked` | filter | `( int $limit )`. Menu links the delete check reads. Default 200 |
| `axle_category_tag_trash_usage_terms_checked` | filter | `( int $terms )`. Terms the delete check looks at in one pass. A longer bulk delete is checked in several passes of this size. Default 100 |
| `axle_category_tag_trash_snapshot_extra` | filter | `( array $extra, WP_Term $term )`. Extra data to keep with a deleted term, for plugins that store things about a term outside term meta. Key it by your plugin, read it back from `$snapshot->extra` on `axle_category_tag_trash_restored` and put it back there. Polylang's language and translations are kept this way |
| `axle_category_tag_trash_capability` | filter | `( string $capability )`. Capability for Tools > Category & Tag Trash. Default `manage_categories`. Each restore and delete still checks the term's own taxonomy |
| `axle_category_tag_trash_can_access_taxonomy` | filter | `( bool $allowed, string $taxonomy, string $context, int $user_id )`. Whether the user may use the trash for a taxonomy. `$context` is `list`, `restore`, `delete`, `merge` or `redirects`. The default follows the taxonomy's own `manage_terms`, `edit_terms` and `delete_terms` capabilities. Runs on the trash screen, row and bulk actions, the term screens and abilities. WP-CLI has no user, so it is not checked |
| `axle_category_tag_trash_can_merge` | filter | `( bool $allowed, WP_Term $source, WP_Term $target )`. Whether the user may merge this pair, after the taxonomy and per-term capability checks |
| `axle_category_tag_trash_merge_children` | filter | `( string $policy, WP_Term $source, WP_Term $target )`. What happens to the source's child terms: `target` (default) moves them under the target, `parent` moves them up one level like a normal delete |
| `axle_category_tag_trash_merge_batch_size` | filter | `( int $size )`. Posts a merge moves per request or cron run. Default 5000, at least 100 |
| `axle_category_tag_trash_merge_request_budget` | filter | `( int $objects )`. Posts all the merges of one bulk merge or group merge move together in the request, before the rest goes to WP-Cron. Default is the batch size, 5000 |
| `axle_category_tag_trash_merge_search_limit` | filter | `( int $limit, string $taxonomy )`. Terms listed as possible targets on the merge screen. Default 20, at most 100 |
| `axle_category_tag_trash_merged_notice` | filter | `( string $message, int[] $item_ids, int $moved )`. Text of the notice after a merge |
| `axle_category_tag_trash_before_merge` | action | `( WP_Term $source, WP_Term $target, string $children )`. A merge is about to start |
| `axle_category_tag_trash_merge_batch_moved` | action | `( int $target_id, int $source_id, int[] $object_ids )`. A batch of posts now has the target term |
| `axle_category_tag_trash_merged` | action | `( int $item_id, WP_Term $source, WP_Term $target, int $moved )`. A merge finished and the old term is in the trash. `$item_id` is 0 when a filter kept it out of the trash |
| `axle_category_tag_trash_merge_undone` | action | `( int $term_id, int $target_id, string $taxonomy, Snapshot $snapshot )`. A merge was undone: the old term is back on all its posts |
| `axle_category_tag_trash_redirects_enabled` | filter | `( bool $enabled )`. Return `false` to stop recording and serving old term addresses. Default `true` |
| `axle_category_tag_trash_redirect_supports_taxonomy` | filter | `( bool $yes, string $taxonomy )`. Whether a taxonomy's old addresses redirect. Default `true` for public taxonomies with a rewrite rule, and only with pretty permalinks |
| `axle_category_tag_trash_redirect_target_url` | filter | `( string $url, string $old_path, array $entry )`. The address an old address redirects to. Return an empty string to not redirect |
| `axle_category_tag_trash_redirect_status` | filter | `( int $status )`. 301 (default), 302, 307 or 308 |
| `axle_category_tag_trash_redirect_limit` | filter | `( int $limit )`. Redirects kept. The oldest go first, and Site Health and the Redirects tab warn when the list is full. Default 1000 |
| `axle_category_tag_trash_redirect_descendant_limit` | filter | `( int $limit )`. Child terms checked for a changed address when a parent changes. Default 200 |
| `axle_category_tag_trash_redirect_choices_limit` | filter | `( int $limit, string $taxonomy )`. Terms offered under "If this term is deleted". Default 200 |
| `axle_category_tag_trash_redirects_per_page` | filter | `( int $per_page )`. Rows per page on the Redirects tab. Default 50 |
| `axle_category_tag_trash_redirect_removed_notice` | filter | `( string $message, int $removed )`. Text of the notice after a redirect is removed |
| `axle_category_tag_trash_redirect_added` | action | `( string $old_path, array $entry )`. An old address now redirects. `$old_path` is relative to the site address. `$entry` has `taxonomy`, `term` (the target term ID), `old_term`, `url` (a fixed target on this site, when `term` is 0), `kind` (`rename`, `move`, `merge`, `trash` or `manual`, added from the trash), `created` and `chain` |
| `axle_category_tag_trash_redirect_removed` | action | `( string $old_path, array $entry )`. An old address stopped redirecting |
| `axle_category_tag_trash_old_address_counting` | filter | `( bool $enabled )`. Return `false` to stop counting visits to the old addresses of trashed terms. Default `true` |
| `axle_category_tag_trash_bot_agents` | filter | `( string[] $needles )`. Lower case parts of a user agent that mark a visit as not a person (bots, link checkers, scripts). An empty user agent is also skipped |
| `axle_category_tag_trash_hit_buffer` | filter | `( bool $buffered )`. Whether visit counts wait in the object cache and are written once an hour. Default `true` with a persistent object cache |
| `axle_category_tag_trash_hit_write_interval` | filter | `( int $seconds )`. Without a persistent object cache, the shortest time between two database writes for one address. Default 60, 0 writes every visit |
| `axle_category_tag_trash_old_visits_threshold` | filter | `( int $visits )`. Visits in seven days that make Site Health recommend a redirect. Default 10 |
| `axle_category_tag_trash_old_address_visited` | action | `( string $old_path, int $item_id )`. A person got a 404 on the old address of a trashed term |
| `axle_category_tag_trash_cleanup_limit` | filter | `( int $limit )`. Terms one clean-up run deletes. Default 500, at least 1 |
| `axle_category_tag_trash_cleanup_max_posts` | filter | `( int $max )`. Highest post count the clean-up accepts as unused. Default 1 |
| `axle_category_tag_trash_cleanup_scan_limit` | filter | `( int $limit )`. Candidate terms one clean-up looks at. Default 20000 |
| `axle_category_tag_trash_cleanup_keep` | filter | `( array $kept, string $taxonomy )`. Term IDs (as keys) the clean-up keeps even though they are unused. Menu links, redirect targets and terms that Query Loops, Latest Posts blocks and navigation links use are in it already |
| `axle_category_tag_trash_cleanup_term` | filter | `( bool $clean, WP_Term $term )`. Whether one unused term is cleaned up |
| `axle_category_tag_trash_before_cleanup` | action | `( string $taxonomy, int[] $term_ids )`. A clean-up is about to delete these terms |
| `axle_category_tag_trash_cleaned` | action | `( string $taxonomy, int[] $items )`. A clean-up finished. Restore the trash items to undo it |
| `axle_category_tag_trash_duplicate_key` | filter | `( string $key, string $name )`. The key near-duplicate terms share. Default: lower case letters, digits and marks of any script, plus + and #, accents removed, one plural s dropped on names longer than 4 characters |
| `axle_category_tag_trash_duplicate_plural_min` | filter | `( int $length )`. A trailing s counts as a plural only on names longer than this. Default 4, so News and New are not one group |
| `axle_category_tag_trash_duplicate_scan_limit` | filter | `( int $limit )`. Terms of one taxonomy checked for duplicates. Default 50000 |
| `axle_category_tag_trash_duplicate_groups` | filter | `( array $groups, string $taxonomy )`. The groups the Duplicates tab and WP-CLI show |
| `axle_category_tag_trash_duplicate_guard` | filter | `( bool $on, string $taxonomy )`. Whether a new term that nearly repeats an existing one is turned away. Default: the setting on the Duplicates tab, for taxonomies without levels that Polylang or WPML does not translate |
| `axle_category_tag_trash_duplicate_scope` | filter | `( string $scope, int $term_id, string $taxonomy )`. What keeps same-named terms apart in the Duplicates tab. Default: the parent term and, with Polylang or WPML, the language. Return another string for another translation plugin |
| `axle_category_tag_trash_duplicates_merged` | action | `( string $taxonomy, int $target, int[] $items )`. A group of duplicates was merged |
| `axle_category_tag_trash_can_move` | filter | `( bool $allowed, string $from, string $to )`. Whether the user may move terms between these taxonomies, after both taxonomies' capabilities |
| `axle_category_tag_trash_menu_links_limit` | filter | `( int $limit )`. Menu links of one term that a delete or a merge saves, and a restore puts back. Default 500, at least 1 |
| `axle_category_tag_trash_follow_references` | filter | `( bool $enabled )`. Whether a merge, a move, or a delete with a redirect target rewrites the Query Loops, Latest Posts blocks and navigation links that use the term. Default `true` |
| `axle_category_tag_trash_follow_change_limit` | filter | `( int $limit )`. Changed blocks one merge or move keeps for Undo. Default 2000, at least 1 |
| `axle_category_tag_trash_follow_records` | filter | `( int $count )`. Past merges and moves that keep their block changes for Undo. Default 20, at least 1 |
| `axle_category_tag_trash_followed` | action | `( string $key, array $pairs, int $places, int $blocks )`. Blocks were pointed at the replacement of a merged or moved term. `$pairs` holds each old term and its replacement |
| `axle_category_tag_trash_merge_notes` | filter | `( string[] $notes, WP_Term $source )`. The notes shown after a merge |
| `axle_category_tag_trash_move_notes` | filter | `( string[] $notes, string $id )`. The notes shown after a move |
| `axle_category_tag_trash_move_limit` | filter | `( int $limit )`. Terms one move handles. Default 200 |
| `axle_category_tag_trash_move_menu_links` | filter | `( int $limit )`. Menu links of one moved term that are pointed at the new taxonomy. Default 500, at least 1 |
| `axle_category_tag_trash_move_records` | filter | `( int $count )`. Past moves that can still be undone. Default 20 |
| `axle_category_tag_trash_before_move` | action | `( string $from, string $to, int[] $term_ids )`. Terms are about to move |
| `axle_category_tag_trash_moved` | action | `( string $id, string $from, string $to, int[] $term_ids )`. Terms moved. Carry data kept outside the term here, such as per-term SEO settings |
| `axle_category_tag_trash_checkpoint_auto` | filter | `( bool $take, string $taxonomy, string $reason )`. Whether a checkpoint is taken before a clean-up, a merge or a move. Default `true` |
| `axle_category_tag_trash_checkpoint_auto_gap` | filter | `( int $seconds )`. Time between two automatic checkpoints of one taxonomy, so a bulk job takes one. Default 600 |
| `axle_category_tag_trash_checkpoint_keep` | filter | `( int $count )`. Checkpoints kept per taxonomy, the oldest automatic ones go first. Default 10, at least 1 |
| `axle_category_tag_trash_checkpoint_term_limit` | filter | `( int $limit )`. Terms of one taxonomy a checkpoint can hold. Default 20000 |
| `axle_category_tag_trash_checkpoint_link_limit` | filter | `( int $limit )`. Links between posts and terms a checkpoint can hold. Default 500000 |
| `axle_category_tag_trash_checkpoint_change_limit` | filter | `( int $limit )`. Changes going back makes in one request. WP-CLI has no limit. Default 20000 |
| `axle_category_tag_trash_checkpoint_taken` | action | `( int $id, string $taxonomy, bool $auto )`. A checkpoint was saved |
| `axle_category_tag_trash_before_checkpoint_restore` | action | `( int $id, string $taxonomy )`. About to go back to a checkpoint |
| `axle_category_tag_trash_checkpoint_restored` | action | `( int $id, string $taxonomy, array $stats )`. Went back to a checkpoint. `$stats` holds recreated, updated, gained, lost, notes and the ID of the checkpoint taken first |
| `axle_category_tag_trash_move_undone` | action | `( string $id, string $from, string $to, int[] $term_ids )`. A move was undone |
| `axle_category_tag_trash_redirected` | action | `( string $path, string $url, array $entry )`. Just before a request is redirected |
| `axle_category_tag_trash_review_ask_enabled` | filter | `( bool $enabled )`. Return `false` to never ask for a review. Default `true` |
| `axle_category_tag_trash_review_ask_text` | filter | `( string $text )`. The sentence of the ask, plain text. An empty string keeps the default |
| `axle_category_tag_trash_review_ask_days` | filter | `( int $days )`. Days the ask stays once shown. Default 14, from 1 to 60 |
| `axle_category_tag_trash_review_ask_gap_days` | filter | `( int $days )`. Days after another Axle plugin asked a person before this one may. Default 90 |
| `axle_category_tag_trash_review_ask_shown` | action | `( int $user_id )`. A person saw the ask for the first time |
| `axle_category_tag_trash_review_ask_done` | action | `( string $answer, int $user_id )`. The ask ended: `review`, `no` or `expired` |
| `axle_category_tag_trash_works_with` | filter | `( array $pair )`. The "Works well with" line: `name`, `url` and `text`, where `%s` becomes the linked name. Return an empty array to hide it |
| `axle_category_tag_trash_before_footer` | action | Fires above the footer of Tools > Category & Tag Trash |

```php
// Never keep deleted tags.
add_filter( 'axle_category_tag_trash_supports_taxonomy', function ( $keep, $taxonomy ) {
	return 'post_tag' === $taxonomy ? false : $keep;
}, 10, 2 );

// Let empty categories go for good, keep the rest.
add_filter( 'axle_category_tag_trash_keep_term', fn( $keep, $term ) => $keep && $term->count > 0, 10, 2 );

// Offer a 14-day option.
add_filter( 'axle_category_tag_trash_retention_choices', fn( $days ) => array_merge( $days, array( 14 ) ) );
```

## Review ask and the "Works well with" line

Both show above the footer of Tools > Category & Tag Trash and nowhere else. Neither is an admin notice.

After a signed-in person restores a term or undoes a merge, the next visit to that screen asks them once for a review on WordPress.org. The page that reports the restore does not ask, and neither does a page with an error. "Write a review" and "No thanks" both end it for good, and so do 14 days. A person with several Axle plugins is asked by one of them in 90 days. Copies of a site (`axle_environment_type` other than `production`) never ask. Cron, WP-CLI, XML-RPC and application passwords do not count as a restore by a person.

The line names [Activity Log with Undo](https://axlewp.com/plugins/activity-log-with-undo/) and goes away once that plugin is active.

Nothing is sent anywhere and both links are plain links. To switch both off, add one line to a must-use plugin:

```php
add_action( 'plugins_loaded', static fn() => remove_all_actions( 'axle_category_tag_trash_before_footer' ), 20 );
```

## Abilities

On WordPress 6.9 and later, Axle Category & Tag Trash registers two read-only [abilities](https://developer.wordpress.org/apis/abilities/), which AI agents find through the [MCP adapter](https://github.com/WordPress/mcp-adapter) and anything else through the REST API under `/wp-abilities/v1/`. Each one is marked public, which the MCP adapter needs before it lists an ability.

No ability changes anything. Restoring, deleting for good, merging and redirects happen on the screens in wp-admin or with WP-CLI.

| Ability | Does | Needs |
| --- | --- | --- |
| `axle-category-tag-trash/list` | Trashed terms, newest first, with what a restore brings back and `merged_into` for merged terms. Input: `taxonomy`, `search`, `limit`, `page` | the Axle Category & Tag Trash capability, and `manage_terms` of the taxonomy when one is asked for. Without one, taxonomies you cannot manage are left out of the items and the total |
| `axle-category-tag-trash/preview-merge` | What merging `source` into `target` would do: posts that move, posts that already have the target, child terms, menu links. Input: `taxonomy`, `source`, `target`, `children` | the Axle Category & Tag Trash capability, `manage_terms`, `edit_terms` and `delete_terms` of the taxonomy, `delete_term` on the source and `edit_term` on the target |

## WP-CLI

```sh
wp axle-category-tag-trash list [--taxonomy=<taxonomy>] [--format=table|csv|json|count|ids]
wp axle-category-tag-trash merge <source> <target> --taxonomy=<taxonomy> [--children=target|parent] [--dry-run]
wp axle-category-tag-trash restore <id>... [--into-existing] [--create-attribute]
wp axle-category-tag-trash delete <id>...
wp axle-category-tag-trash delete --all [--yes]
wp axle-category-tag-trash redirects list [--taxonomy=<taxonomy>] [--format=table|csv|json|count|ids]
wp axle-category-tag-trash redirects remove <old-path>...
wp axle-category-tag-trash old-addresses [--min=<visits>] [--taxonomy=<taxonomy>] [--format=table|csv|json|count|ids]
wp axle-category-tag-trash redirect-old <id> (--term=<term-id> | --address=<address>)
wp axle-category-tag-trash cleanup [--taxonomy=<taxonomy>] [--max-posts=0|1] [--dry-run] [--yes]
wp axle-category-tag-trash duplicates [--taxonomy=<taxonomy>] [--merge] [--format=table|csv|json|count]
wp axle-category-tag-trash move <term>... --from=<taxonomy> --to=<taxonomy> [--dry-run]
wp axle-category-tag-trash move-undo <id>
wp axle-category-tag-trash checkpoint list|create|diff|restore|delete [<id>] [--taxonomy=<taxonomy>] [--label=<label>] [--yes]
```

`redirects list` shows each old address as a path such as `topics/seo`, where it leads now, why, its hits and when it was made. `redirects remove` takes those paths. To redirect a term before you delete it, set its target with `wp term meta update <term-id> axle_category_tag_trash_redirect_to <target-term-id>`.

`redirect-old` sends the old address of a deleted term to another term (`--term`) or to an address on this site (`--address`, such as `/blog/`). Up to 3.1.0 `--address` was `--url`, which WP-CLI keeps for itself, so that value never reached the command.

`cleanup`, `duplicates --merge` and `move` print how to undo: `restore <ids>` for the first two, `move-undo <id>` for a move.

`<id>` is the trash item ID from `wp axle-category-tag-trash list`, not the term ID. `restore` re-attaches every object in the same run, even for a term on a million posts, and also finishes a restore that is running in the background.

A deleted WooCommerce attribute is one row of kind `attribute` in `list`, and `restore <id>` creates it again and restores its terms. `--into-existing` restores the terms into an attribute that has the slug now. `--create-attribute` is for a term of an attribute deleted before attributes were kept: it creates the attribute from the slug and restores every such term.

`merge` takes term IDs or slugs, moves every post in the same run and prints the trash item to restore for an undo. `--dry-run` shows what would happen and changes nothing. Run it again for a merge that stopped, and it carries on where it was.

## PHP API

```php
$plugin = AryanX\Axle\CategoryTagTrash\Plugin::instance();

$plugin->trash()->find( array( 'taxonomy' => 'category', 'per_page' => 100 ) ); // [ 'ids' => [...], 'total' => n ], at most 500 per page
$plugin->restorer()->restore( $item_id );        // [ 'term_id' => n, 'notes' => [...], 'background' => bool ] or WP_Error
$plugin->restorer()->restore( $item_id, true );  // the same, with every object re-attached before it returns
```

## Merges

Merging `source` into `target`:

1. Checks the taxonomy's capabilities, `delete_term` on the source and `edit_term` on the target. The default term cannot be merged away, and the taxonomy must be one that is kept in the trash, so the merge can be undone.
2. Moves the posts in batches of up to 5,000 per request or cron run. A batch finds posts that have the source but not the target, saves their IDs as the posts that gained the target, then adds the target. Posts that already had both are not touched.
3. When none are left, points menu links at the target and moves child terms under the target (or leaves them to WordPress, see the `axle_category_tag_trash_merge_children` filter).
4. Deletes the source through the normal delete, so it lands in the trash with a snapshot of exactly which posts it was on.

Undo restores the source on all its posts, then takes the target off the posts that gained it through the merge, moves child terms and menu links back, and recounts both terms. A big undo runs in the background like any big restore.

## Checkpoints

A checkpoint saves one taxonomy: every term with its name, slug, description, parent and ID, and which posts have which term. It is an `axle_ctt_check` post (hidden, not exported, kept when its author is deleted) with the terms as JSON chunks of 500 and the links as packed `term taxonomy ID:post ID` chunks of 5,000 in its meta. A taxonomy with more than 20,000 terms or 500,000 links gets none.

**Compare** lists the terms that were deleted, the terms whose name, slug, parent or description changed, and, per term, how many posts would get it back and how many would lose it. Only posts that existed when the checkpoint was saved count, so a new post is never touched. Terms made since are left as they are.

**Go back** saves a checkpoint of now first (without it nothing changes), recreates deleted terms under their old IDs unless the ID or slug is taken or the term is in the trash (restore it from there), puts names, slugs, descriptions and parents back, and fixes which posts have which term, only for posts that still exist. It runs in the request up to 20,000 changes; `wp axle-category-tag-trash checkpoint restore` has no limit. Taxonomies that do not belong to posts get the terms back, not the links. One is saved by itself before a clean-up, a merge and a move (one per taxonomy every ten minutes, so a bulk job takes one), and ten are kept per taxonomy, automatic ones first to go. This is not the Activity Log: that undoes single changes, a checkpoint takes a whole taxonomy back.

## How the clean-up, duplicates and move tools work

**Clean up.** A term counts as unused when it has no object relationships at all (drafts and private posts count as use), or one when you pick "one post or none". Terms with child terms, in a navigation menu, or that a redirect leads to are left out, and so is the default term. Each term is deleted through `wp_delete_term()`, so it lands in the trash with its full snapshot. A run deletes up to 500 terms; the notice says how many are left. The Undo link restores the whole run through the normal restore queue, so a big run comes back in the background.

**Duplicates.** Each term name becomes a key: accents removed, lower case, only letters and digits, one trailing plural `s` dropped (not in "class", "bonus" or "analysis"). Terms of one taxonomy with the same key form a group. The key index is cached for an hour per taxonomy and dropped when a term is created, edited or deleted. Merging a group runs the normal merge for each term into the one you keep, so every merged-away term has its own trash item, and the Undo link restores them all. The guard (off until you switch it on, tag-like taxonomies only) answers a new near-duplicate with core's `term_exists` error and the existing term's ID: the block editor tag field uses that term, and the Tags screen shows its name. It never reveals a term to someone who cannot add terms to the taxonomy.

**Follow the term.** Deleting a term that has a redirect target (picked in the delete check, on the term's edit screen or in its meta) points the same blocks at that target, and restoring the term with its ID puts them back; a term the trash did not keep is left as it is. After a merge, the Query Loops (both ways the filter is stored, include and exclude, and the early `categoryIds` and `tagIds`), the Latest Posts blocks of a category and the navigation links that used the old term are pointed at the term you kept; after a move, Query Loops and navigation links get the new taxonomy. It reads the same templates, patterns, navigation menus and newest content as the delete check, and only for places the user may edit (WP-CLI and cron are not held to that). Only the opening comment of a block that changes is rewritten, so the rest of the post stays as it was, and a revision is kept first. The comment as it was and as it is now are saved for the last 20 actions, and Undo of the merge or the move puts back each block that still reads as it was left. Theme files, widgets and a Latest Posts block of a moved category are not rewritten. Turn it off with the `axle_category_tag_trash_follow_references` filter.

**Move.** Only the taxonomy and parent of the term's `term_taxonomy` row change, so the term keeps its ID, slug, meta and every post. The two taxonomies must share a content type, the term must not clash with a term of the same slug in the target, and the default term stays. A term whose parent moves along keeps it when the target has levels; otherwise it becomes top level. Child terms that stay behind move up to the nearest ancestor that stays. The old archive address gets a redirect to the new one. Classic menu links, Query Loops and navigation links that use the term follow it to the new taxonomy, and the preview lists them. A Latest Posts block cannot follow a category out of its taxonomy, so the result says how many still name it. The record of a move (ID, parents, redirects) is kept for the last 20 moves, and Undo puts the rows, parents, children and menu links back and removes those redirects. A parent deleted since the move is not brought back: the term returns at the top level and the result says so. Data kept outside the term (an SEO plugin's per-term settings, for example) is not moved: hook `axle_category_tag_trash_moved`.

## Old addresses of deleted terms

The address a term had is saved with its trash item. A visit that ends in a 404 on that address, from something that is not a known bot, is counted, unless the address already redirects. The trash row shows the visits of the last seven days, and "Redirect its old address..." adds a redirect to a term of the same taxonomy or to an address on this site (kind `manual`). Restoring the term takes that redirect away again.

With a persistent object cache a visit only raises a counter in the cache, and WP-Cron writes the counters once an hour. Without one, a visit writes at most once a minute per address, so a very busy address is counted as at least what is shown. Items trashed before this was added have no saved address and are not counted.

## Old term links

A redirect is recorded when:

- a term's **slug** changes
- a term's **parent** changes, or a parent's slug changes, so that the address of a child term changes (up to 200 child terms are checked)
- a term is **merged** away
- a term is **deleted** and has a target set under "If this term is deleted"

It needs pretty permalinks and a public taxonomy with a rewrite rule. A term that is deleted without a target is not redirected: its address shows a 404, as before.

A redirect points at a term, not at a fixed address, so there are no chains. If the term is renamed again, every old address leads to the last one. If a term is merged or deleted with a target, the old addresses that led to it follow to the target. Undoing a merge, or restoring a term, takes back the redirects it made and points the older ones at the restored term again.

It runs on `template_redirect` at priority 9, before WordPress guesses a post for a 404, and only for a request that is not a real archive: a 404, a feed of a term that does not exist, or a term archive opened at an address other than its own (WordPress serves `/category/old-parent/child/` for a child that moved). A new term that takes the old slug wins. Feeds (`/feed/`, `/feed/atom/`) and numbered pages (`/page/2/`) of the old address redirect to the same part of the new one, and the query string is kept. The status is 301.

When the list holds as many redirects as the limit, the next one removes the oldest, so its old address shows a 404; the Redirects tab and Site Health say when the list is full.

A redirect whose target term was deleted does nothing, and Site Health says so. It works again when the term is restored.

## Restores

The term is captured on `pre_delete_term`, before WordPress touches posts or child terms, and saved on `delete_term` once the delete has really happened.

Restoring:

- inserts the term row with its original `term_id` and `term_taxonomy_id` when they are still free, and otherwise gives it new ones and says so
- re-adds the meta, moves children back only if nobody moved them since, and recreates the menu items in their old position
- re-attaches objects with their `term_order` in batches, skipping objects deleted in the meantime, and fires `added_term_relationship` and `set_object_terms` for each one so search indexes such as ElasticPress and VIP Enterprise Search pick them up
- takes the default term (Uncategorized) back from objects that only got it because of the delete, if nobody changed their terms since

## Large sites

A term on a million posts is fine:

- **Delete:** relationships are read 1,000 at a time and kept as packed `id:order` strings, one meta row per 1,000. The snapshot itself stays a few KB. The work grows with the number of posts, the same way WordPress's own delete does.
- **Restore:** the first 5,000 objects come back in the request. The rest are re-attached through WP-Cron, 5,000 per run, with a lock so two runs never overlap. The trash screen says so, and the item leaves the list while it runs. `wp axle-category-tag-trash restore <id>` finishes it in one go.
- **Empty trash:** deletes 200 items in the request and the rest through WP-Cron.

## Data

Each trashed term is an `axle_ctt_item` post (hidden, not exported, kept when its author is deleted). Its post meta holds:

| Meta key | What |
| --- | --- |
| `_axle_category_tag_trash_snapshot` | the term row, meta, children, menu links, object count and a sample of object IDs |
| `_axle_category_tag_trash_attribute` | on a deleted WooCommerce attribute: its ID, slug, label, type, sort order, archive setting and the number of products |
| `_axle_category_tag_trash_parent` | on a term of a deleted attribute: the trash item of that attribute. One row per filed term |
| `_axle_category_tag_trash_objects` | one row per 1,000 objects, packed as `id:order,id:order` |
| `_axle_category_tag_trash_fallback` | one row per 1,000 objects that only had this term, packed as `id,id` |
| `_axle_category_tag_trash_restore_state` | where a background restore is up to |
| `_axle_category_tag_trash_merge` | on an item that was merged away: the target, how many posts gained it, child terms and menu links that moved |
| `_axle_category_tag_trash_merge_gained` | one row per 1,000 posts that got the target term through the merge, packed as `id,id` |
| `_axle_category_tag_trash_merge_job` | on a running merge: source, target, how far it got |

Items in the trash have the status `publish`, items being restored in the background `pending`, and merges that are still moving posts `draft`. The setting is the `axle_category_tag_trash_settings` option.

Checkpoints are `axle_ctt_check` posts and are removed on uninstall. Two more options, not autoloaded: `axle_category_tag_trash_moves` (the records of the last 20 moves) and `axle_category_tag_trash_duplicate_guard` (the guard switch). The duplicate key index is a transient.

Redirects live in two options that are not autoloaded, so a normal page load never reads them: `axle_category_tag_trash_redirects` (one entry per old path, at most 1,000) and `axle_category_tag_trash_redirect_hits` (hits and last hit per old path). The term meta key `axle_category_tag_trash_redirect_to` holds the target set under "If this term is deleted". The Undo for a removed redirect is a short-lived transient per user. No visitor data is stored: a hit is a count and a time. The cron events are `axle_category_tag_trash_purge` (daily), `axle_category_tag_trash_empty`, `axle_category_tag_trash_restore_batch` and `axle_category_tag_trash_merge_batch`.

The review ask keeps one user meta entry, `axle_category_tag_trash_review_ask`: when it became due, was first shown and ended. It is in the suggested privacy policy text and is removed on uninstall.

Uninstalling removes all of it on every site of a multisite network, 100 sites at a time.
