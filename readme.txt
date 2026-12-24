=== Axle Category & Tag Trash ===
Contributors: aryanjasala
Tags: categories, tags, trash, merge tags, redirect
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Deleted the wrong category or tag? Restore it with its posts, child terms and menu links. Merge and redirect terms too.

== Description ==

Posts and pages go to the trash when you delete them. Categories and tags don't: one click on "Delete" and the term is gone. WordPress also moves its posts to "Uncategorized", moves its child categories up a level and removes it from your menus. Getting it back means restoring a database backup.

Axle Category & Tag Trash keeps every deleted term for 30 days (or 7, 90 or 365, your choice, from a select at the top of the trash screen that saves when you change it).

**Undo** appears the moment you delete a term, on the Categories, Tags or any other term screen, for single and bulk deletes. **Restore** later from Tools > Category & Tag Trash puts back:

* the term itself, with the **same ID**, name, slug, description and parent,
* all of its term meta (colours, images, SEO fields stored by other plugins),
* every post it was assigned to, in the same order,
* its child terms, moved back underneath it,
* the menu links that pointed to it, in the same menu and position, with their sub-items,
* and it removes "Uncategorized" from posts that only got it because of the deletion.

Keeping the same ID matters: navigation blocks, widgets and shortcodes that point to the term by ID work again without editing them.

**Before you delete, see what still points at it.** Deleting a category that a Query Loop on your home page filters by leaves that section empty, and a navigation link to it starts leading to a page that is not found. WordPress says nothing about either. When you delete a term from its row or in bulk, the plugin first lists the places that use it: Query Loops and Latest Posts blocks that filter by it, navigation links and menu links to it, widgets, and links to its address in posts and pages. Pick where its old address should go right there, then delete, or cancel. A term that nothing uses is deleted the way WordPress always does it. The term's edit screen shows the same list.

**Merge** terms when you have the same thing twice: "WordPress", "wordpress" and "Word Press" as three tags. Choose "Merge into..." on a term, or in the bulk actions, pick the term to keep and read the preview. Every post of the old term moves to the one you kept, and the old term goes to the trash. If it was the wrong call, "Undo merge" brings the old term back on all its posts and takes the other term off only the posts that got it through the merge. Posts that already had both keep both. Big merges run in the background with a progress bar.

**Checkpoints.** Before a big job, save a checkpoint of a taxonomy on the Checkpoints tab: its terms with their names, slugs and parents, and which posts have which term. Compare it with the site as it is now, and go back to it if the job went wrong. Deleted terms come back under their IDs, names, slugs and parents are put back and the posts of each term are fixed. Terms and posts made since are left alone, and a checkpoint of now is saved first so you can go back again. One is also saved before a clean-up, a merge and a move. The Activity Log undoes single changes; a checkpoint takes a whole taxonomy back.

**What pointed at the term follows it.** Merge or move a term, or delete one with a redirect target, and the Query Loops, Latest Posts blocks and navigation links that used it are pointed at its replacement, and the result says how many changed. Only the opening comment of each changed block is rewritten, a revision of the post is kept, and Undo puts every block back. Theme files and widgets are not rewritten.

**WooCommerce product attributes come back too.** Deleting "Colour" under Products > Attributes deletes every one of its terms. The plugin keeps the attribute and its terms as one row in the trash. Restore creates the attribute again, puts the terms back on their products, and variations keep the choice they had. A product you edited and saved in between may need the attribute added again, and the restore lists those products. Terms trashed by an earlier version can be restored by creating the attribute again from its slug.

**Old links keep working.** Change a category's slug, move it under another parent, or merge it, and its old address sends visitors and search engines to the new one with a 301 redirect, instead of a 404. Feeds and numbered pages of the old address are sent along. The **Redirects** tab on Tools > Category & Tag Trash lists each old address with its new address, why it redirects, since when and how many times it was used. Remove one and use Undo if that was a mistake. To redirect a term you are about to delete, pick a target under "If this term is deleted" on its edit screen. If you rename a term twice, the first old address goes straight to the last one, so redirects never chain.

**Deleted terms that still get visits.** When people land on the old address of a deleted category and get a 404, its trash row says so: "Old address visited 42 times this week". Choose "Redirect its old address..." on the row to send it to another term or to an address on your site, and use Undo if that was a mistake. Only addresses of trashed terms are counted, known bots are skipped, and a visit never writes to the database every time. Site Health tells you when a deleted term's address keeps getting visits. Counts and the redirect form only show to people who may change that taxonomy.

Who can do what follows the taxonomy's own capabilities. A user who manages tags but not a custom taxonomy never sees, restores, deletes, merges or redirects that taxonomy's terms.

On WordPress 6.9 and later, AI agents and other Abilities API clients can list the trash and preview a merge, with the same per-taxonomy checks. They cannot change anything: restoring, deleting, merging and redirects happen in wp-admin or with WP-CLI.

Works with categories, tags, WooCommerce product categories and attributes, and any custom taxonomy that has an admin screen.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= Where to find it =

* **Tools > Category & Tag Trash** lists deleted terms with what they were attached to, who deleted them and when. Filter by taxonomy, search, restore or delete in bulk, see exactly which posts, child terms and menus a restore brings back, and empty the trash.
* Every category and tag screen has a link to it under the list, and "Merge into..." in each row and in the bulk actions.
* Deleting a term that is still used shows where, before anything is deleted. Each term's edit screen lists the same places under "Where it is used".
* The **Redirects** tab on the same screen lists the old term addresses that redirect.
* The **Clean up** tab deletes terms that nothing uses (or only one post uses) in one go. They go to the trash, and one Undo brings the whole run back. Terms in a menu, with child terms, or that a redirect leads to are kept.
* The **Duplicates** tab groups terms that only differ in capital letters, accents, spaces, punctuation or a plural s. Pick the one to keep and merge the groups you check, with one Undo. You can also switch on a guard so a new tag that nearly repeats an existing one uses the existing one, including in the block editor tag field.
* The **Move** tab turns tags into categories, or the other way round. The terms keep their ID and their posts, the old archive address redirects to the new one, and one Undo puts everything back.
* The Plugins screen has an "Open the trash" link in this plugin's row.

= WP-CLI =

* `wp axle-category-tag-trash list`
* `wp axle-category-tag-trash merge <source> <target> --taxonomy=post_tag` (add `--dry-run` to preview)
* `wp axle-category-tag-trash restore <id>...`
* `wp axle-category-tag-trash delete <id>...` or `wp axle-category-tag-trash delete --all`
* `wp axle-category-tag-trash old-addresses --min=10` lists deleted terms whose old address gets visits
* `wp axle-category-tag-trash redirect-old <id> --term=<term-id>` (or `--address=/blog/`)
* `wp axle-category-tag-trash cleanup --taxonomy=post_tag --max-posts=1` (add `--dry-run` to preview; it asks before deleting unless you pass `--yes`)
* `wp axle-category-tag-trash duplicates --taxonomy=post_tag` lists groups, add `--merge` to merge them
* `wp axle-category-tag-trash move <term>... --from=post_tag --to=category` and `wp axle-category-tag-trash move-undo <id>`
* `wp axle-category-tag-trash checkpoint create|list|diff|restore|delete`
* `wp axle-category-tag-trash redirects list` and `wp axle-category-tag-trash redirects remove <old-path>...`

**Try it before you install.** [try.axlewp.com/axle-category-tag-trash](https://try.axlewp.com/axle-category-tag-trash) opens a private WordPress in your browser with this plugin and some demo content.

**Every hook and WP-CLI command** is in the [guide on axlewp.com](https://axlewp.com/docs/axle-category-tag-trash/).

Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

== Frequently Asked Questions ==

= I deleted a WooCommerce attribute. Can I get it back? =

Yes, if this plugin was active when you deleted it. Open Tools > Category & Tag Trash, choose Restore on the attribute's row and read the preview. You need permission to manage product terms. Attributes typed into a single product are not kept, and deleted products are not restored.

= I deleted a category by mistake and my posts moved to Uncategorized. Can I undo it? =

Only if this plugin was active when you deleted it. It then keeps the term for 30 days by default, after which it is deleted for good, and restores it with its ID and the posts that still exist. It cannot bring back a term deleted before it was installed; for that you need a database backup.

= Is there a trash bin for categories in WordPress? =

Not in WordPress itself. With this plugin, deleted categories, tags and terms of custom taxonomies with an admin screen go to Tools > Category & Tag Trash, and Undo appears right after you delete on the term screens.

= How do I merge duplicate tags or categories? =

Choose "Merge into..." on the term, pick the one to keep and read the preview. Posts move to the term you kept and the old one goes to the trash, so "Undo merge" can reverse it while it is still there. No database work.

= What if two tags differ only in capital letters? =

The Duplicates tab groups terms under the same parent that differ only in capitals, accents, spaces, punctuation or a plural s. Pick the one to keep and merge the groups you check.

= Is it safe to merge tags? I do not want to lose them. =

Choosing "Merge into..." shows a preview first. The merged term goes to the trash, where it is kept for 30 days by default, so you can undo while it is there. You can also save a checkpoint of the taxonomy before a big clean-up.

= Why do my posts have no categories after I restored the database? =

This plugin is not a backup and cannot repair a database that lost its term tables. It covers terms deleted while it is active. Checkpoints record which posts have which term, but they are stored in the same database. Deleting the plugin also deletes its trash.

= Does moving a tag to a category keep its posts and its address? =

Yes. The term keeps its ID, name, slug, description, meta and every post. The old archive address (for example /tag/news/) redirects to the new one (/category/news/). One Undo on the Move tab, or `wp axle-category-tag-trash move-undo`, puts the terms back. Data that other plugins keep outside the term, such as per-term SEO settings, does not move on its own.

= Which terms does Clean up never delete? =

Terms that are used by a menu, have child terms, or are the target of a redirect, and the default term. You can add your own with the `axle_category_tag_trash_cleanup_keep` filter, for example for terms a block or widget refers to by ID.

= What does a merge change? =

Posts, pages and other items of the old term get the term you kept. The name, slug, description and meta of the term you kept do not change. Menu links to the old term point at the term you kept. Child terms move under the term you kept, or up one level, see the `axle_category_tag_trash_merge_children` filter.

= Can I undo a merge? =

Yes, for as long as the old term is in the trash. Choose "Undo merge" on it. The default term (Uncategorized) cannot be merged away, and a taxonomy you left out of the trash cannot be merged, because it could not be undone.

= When does an old term address redirect? =

When a term's slug changes, when its parent (or a parent's slug) changes so that its address changes, when it is merged into another term, and when it is deleted with a target chosen under "If this term is deleted". A term deleted without a target shows a 404, as WordPress does. Redirects need pretty permalinks.

= What if a new term takes the old slug? =

The new term wins. A redirect only runs when the old address would not show a real term archive, so a new term with the old slug is shown as it is. Use the Redirects tab to remove the old redirect.

= Do redirects slow my site down? =

No. They are stored in two options that WordPress does not load on a normal page load, and they are only read on a request that is a 404, a feed of a term that does not exist, or a term archive opened at an address that is not its own.

= What happens if a new term uses the old slug on restore? =

The restored term gets a unique slug instead, and the trash screen tells you which one.

= What if a post was deleted while the term was in the trash? =

It is skipped. Everything else is restored.

= What if I changed a post's categories in the meantime? =

Only posts that still have exactly the default category plus the restored term lose the default category. Posts you changed by hand are left alone, and so are child terms you moved somewhere else.

= How long are terms kept? =

30 days by default, then a daily task deletes them for good. Choose 7, 30, 90 or 365 days on the Category & Tag Trash screen, or use the `axle_category_tag_trash_retention_days` filter.

= Can I leave a taxonomy out? =

Use the `axle_category_tag_trash_supports_taxonomy` filter. Menus are never kept, because deleting a menu removes its items first.

= Does a restored term keep its language on a multilingual site? =

With Polylang, yes: a restored category or tag gets its language back and is linked to its translations again. Plugins that keep other data about a term outside term meta can keep it through a delete and a restore with the `axle_category_tag_trash_snapshot_extra` filter.

= Which places does the delete check look at? =

Templates, template parts, patterns and navigation menus made in the Site Editor, posts, pages and other content, classic menus, and widgets in the theme's widget areas. In blocks it finds Query Loops that show or hide the term's posts, Latest Posts blocks, and navigation links to the term. It also finds links to the term's address. Posts are read from the 2,000 most recently changed ones, so the check stays quick on a big site; the `axle_category_tag_trash_usage_posts_checked` filter changes that. Shortcodes and blocks from other plugins are not read, and the `axle_category_tag_trash_usage` filter lets a plugin add its own places.

= Does it work for a tag on thousands of posts? =

Yes. The posts are saved in small chunks, so the trash stays light. A restore brings back the first 5,000 posts right away and the rest in the background, and `wp axle-category-tag-trash restore <id>` does it all in one go. Search plugins like ElasticPress are told about every post that gets its term back.

== Screenshots ==

1. Undo right after deleting a category.
2. Tools > Category & Tag Trash, with a deleted category whose old address still gets visits.
3. What a restore brings back.
4. Redirecting the old address of a deleted category.
5. The Redirects tab.
6. Before a category is deleted: a menu and a Query Loop on the home page still use it, with a redirect for its address.

== Changelog ==

= 3.7.0 =
* New: name the plugin it works well with above the footer

= 3.6.1 =
* Fix: restore a parent and child term one by one without leftovers

= 3.6.0 =
* Fix: delete many terms and attributes much faster
* New: undo deleting a WooCommerce product attribute

= 3.5.0 =
* Fix: keep WPML languages apart on the Duplicates tab
* New: repoint blocks when a term is deleted with a redirect
* Fix: keep backslashes in checkpoint names
* Fix: keep backslashes in menu labels when a term is restored
* Fix: exit with an error when a WP-CLI command leaves work undone
* Fix: keep child term descriptions when a child moves to another parent

= 3.4.0 =
* Fix: count a link as the term address only when it is this term on this site
* Fix: keep every removed redirect for Undo, not only the last
* New: save a taxonomy as a checkpoint and go back to it
* New: merge or move a term and what used it follows
* Fix: cap the objects one bulk merge request moves
* Fix: open the term edit screen without scanning content first
* Fix: warn when the redirect list is full
* Fix: restore up to 500 menu links of a deleted term
* Fix: ask before the CLI clean-up deletes
* Fix: undo a move without a parent that no longer exists
* Fix: check every selected term before a bulk delete
* Fix: keep menu links of a moved term and list what uses it
* Fix: keep terms that blocks use when cleaning up
* Fix: open the Clean up tab without one query per term
* Fix: stop showing titles of posts the user cannot read
* Fix: keep same-named terms under other parents out of duplicates
* Fix: stop grouping News and New or C++ and C# as duplicates
* Fix: keep the other tags when a saved list repeats a tag

= 3.3.0 =
* New: clean up unused tags, merge duplicates, move terms

= 3.2.0 =
* New: before a term is deleted, show what still points at it
* Fix: restore whole branches, one restore at a time, and only say what really happened
* Fix: open the phone toolbar's Axle menus from the bar's edge
* Fix: match WordPress core layout on every screen size

= 3.1.1 =
* Fix: rename the redirect-old --url flag

= 3.1.0 =
* Fix: meet WordPress.org guidelines and keep abilities read-only
* New: redirect old addresses of deleted terms that still get visits
* New: old term links keep working with a Redirects tab
* New: merge terms with undo, and per-taxonomy access checks

= 3.0.0 =
* Changed (breaking change): rename to Axle Category & Tag Trash for WordPress.org
* Fix: clean the term cache once per object type

= 2.0.0 =
* Changed (breaking change): rename to Axle Category & Tag Trash for WordPress.org

= 1.3.0 =
* Fix: make the abilities visible to MCP agents
* New: add abilities so AI agents can find, restore and delete trashed terms

= 1.2.0 =
* New: add filters for which terms are kept, retention choices and the Undo window, and actions for trash events
* Fix: keep big terms safe to delete and restore on large sites
* Fix: update the Axle Category & Tag Trash count right after a delete

= 1.1.0 =
* New: Undo notice right after deleting a term, for single and bulk deletes.
* New: Axle Category & Tag Trash screen rebuilt as a list table with taxonomy tabs, search, bulk restore and delete, Empty trash, and a "what restore brings back" view.
* New: choose how long deleted terms are kept.
* Rewritten as PSR-4 classes.

= 1.0.0 =
* First release.
