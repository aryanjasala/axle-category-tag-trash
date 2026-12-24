<p align="center"><img src=".wordpress-org/icon-256x256.png" alt="" width="88"></p>

<h1 align="center">Axle Category & Tag Trash</h1>

<p align="center">
  <a href="https://try.axlewp.com/axle-category-tag-trash"><img src="https://img.shields.io/badge/Try%20in-WordPress%20Playground-3858e9?logo=wordpress&logoColor=white" alt="Try in WordPress Playground"></a>
  <a href="https://github.com/aryanjasala/axle-category-tag-trash/releases/latest"><img src="https://img.shields.io/github/v/release/aryanjasala/axle-category-tag-trash?label=release&color=2271b1" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.6%2B-3858e9?logo=wordpress&logoColor=white" alt="WordPress 6.6+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="PHP 7.4+">
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <br>
  <a href="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/phpcs.yml"><img src="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/phpcs.yml/badge.svg" alt="PHPCS"></a>
  <a href="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/phpstan.yml"><img src="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/phpstan.yml/badge.svg" alt="PHPStan"></a>
  <a href="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/unit-tests.yml"><img src="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/unit-tests.yml/badge.svg" alt="Unit tests"></a>
  <a href="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/e2e-tests.yml"><img src="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/e2e-tests.yml/badge.svg" alt="E2E tests"></a>
  <a href="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/plugin-check.yml"><img src="https://github.com/aryanjasala/axle-category-tag-trash/actions/workflows/plugin-check.yml/badge.svg" alt="Plugin Check"></a>
</p>

<p align="center">A trash for WordPress categories, tags and custom terms. Undo a delete in one click, or restore it later with its posts, child terms and menu links.</p>

<p align="center">
  <img src=".github/media/demo.gif" alt="Deleting a category, taking it back with Undo, then restoring it later from Tools > Category & Tag Trash" width="880">
</p>

---

Posts and pages go to the trash when you delete them. Categories and tags don't: one click and the term is gone, its posts move to Uncategorized, its child categories move up a level and its menu links disappear. Axle Category & Tag Trash keeps every deleted term for 30 days and puts all of that back on restore, under the same ID.

> [!NOTE]
> Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.
>
> Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

## Features

- **Undo** right after a delete, on every term screen, for single and bulk deletes
- Before you delete, what still points at it: Query Loops and Latest Posts blocks that filter by the term, navigation links, menu links, widgets and links to its address, in templates, patterns, posts and pages. Shown before a row or bulk delete, with a redirect for its address picked right there, and on the term's edit screen
- Follow the term: when you merge or move a term, or delete one that has a redirect target, the Query Loops, Latest Posts blocks and navigation links that used it are pointed at its replacement, and the result says how many changed. Only the opening comment of each changed block is rewritten, a revision of the post is kept, and Undo puts every block back unless it was changed again since
- Checkpoints (Checkpoints tab): save a whole taxonomy before a big job, compare it with the site now, and go back to it. Deleted terms come back under their IDs, names, slugs and parents are put back, and the posts of each term are fixed. A checkpoint of now is saved first, and one is saved by itself before a clean-up, a merge or a move
- Merge terms: "Merge into…" on every term screen, as a row action and a bulk action. Pick the term to keep, check the preview, confirm. The old term goes to the trash
- Undo a merge: the old term comes back on all its posts, and the term you kept comes off only the posts that got it through the merge. Posts that had both keep both
- Old term links keep working: change a slug, move a term under another parent or merge it, and its old address sends a 301 to the new one. Feeds and numbered pages follow. A new term that takes the old slug wins
- **Redirects tab** on the same screen: old address, new address, why, since when and how many hits, with Remove and Undo. Redirects follow the term, so renaming twice never makes a chain
- Redirect on delete: pick a term on the edit screen under "If this term is deleted", and the deleted term's address goes there
- Deleted terms that still get visits: the trash row says "Old address visited 42 times this week" (people only, known bots skipped, no write on every request), with "Redirect its old address..." to send it to a term or an address on the site, and Undo. Site Health flags addresses that keep getting visits
- Clean up unused tags (Clean up tab): delete the terms nothing uses, or only one post uses, in one go. Terms in a menu, with child terms or that a redirect leads to stay. They land in the trash and one Undo brings the whole run back
- Duplicate tags (Duplicates tab): groups of terms that only differ in case, accents, spacing, punctuation or a plural s. Pick the one to keep, merge the checked groups, and one Undo brings every merged-away term back. Optional guard: a new tag that nearly repeats an existing one uses the existing one, in the block editor tag field too
- Move terms to another taxonomy (Move tab): turn tags into categories or back. The terms keep their ID and their posts, the old archive address redirects to the new one, and one Undo puts everything back
- **Same ID** on restore, so navigation blocks, widgets and shortcodes that store the ID work again
- Everything comes back: term meta, posts (in the same order), child terms and menu links in their menu position
- Posts that only got **Uncategorized** because of the delete lose it again
- **Tools > Category & Tag Trash**: taxonomy tabs, search, bulk restore and delete, Empty trash, and what each restore brings back
- Kept for **7, 30, 90 or 365 days** (a select at the top of the screen that saves when you change it), then a daily task deletes them for good
- Delete a WooCommerce product attribute and it goes to the trash as one row, with its terms and the products they were on. Restore creates the attribute again and puts both back, and variations keep their choice. Terms trashed before this get the attribute created again from its slug
- Big merges and restores run in batches in the background, with a progress bar
- Each taxonomy's own capabilities decide who sees, restores, deletes or merges its terms
- Categories, tags, WooCommerce product categories and attributes, and any custom taxonomy with an admin screen

## Install

1. Download `axle-category-tag-trash.zip` from the [latest release](https://github.com/aryanjasala/axle-category-tag-trash/releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and activate it.

Or with WP-CLI:

```sh
wp plugin install https://github.com/aryanjasala/axle-category-tag-trash/releases/latest/download/axle-category-tag-trash.zip --activate
```

Needs WordPress 6.6+ and PHP 7.4+. To try it first, [try.axlewp.com/axle-category-tag-trash](https://try.axlewp.com/axle-category-tag-trash) opens a private WordPress in your browser with the latest release and some demo content. Nothing to install.

## Quick look

Everything on the screen is also on WP-CLI:

```sh
wp axle-category-tag-trash merge wordpress word-press --taxonomy=post_tag --dry-run
wp axle-category-tag-trash list --taxonomy=category
wp axle-category-tag-trash restore 42
wp axle-category-tag-trash delete --all
wp axle-category-tag-trash redirects list --taxonomy=category
wp axle-category-tag-trash old-addresses --min=10
wp axle-category-tag-trash redirect-old 42 --term=12
wp axle-category-tag-trash cleanup --taxonomy=post_tag --max-posts=1 --dry-run
wp axle-category-tag-trash duplicates --taxonomy=post_tag --merge
wp axle-category-tag-trash move news events --from=post_tag --to=category
```

## Screenshots

<table>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-1.png" alt="Undo right after deleting a category"><br><sub>Undo right after deleting a category</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-2.png" alt="Tools > Category & Tag Trash, with a deleted category whose old address still gets visits"><br><sub>Tools > Category & Tag Trash, with a deleted category whose old address still gets visits</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-3.png" alt="What a restore brings back"><br><sub>What a restore brings back</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-4.png" alt="Redirecting the old address of a deleted category"><br><sub>Redirecting the old address of a deleted category</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-5.png" alt="The Redirects tab"><br><sub>The Redirects tab</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-6.png" alt="Before a category is deleted: a menu and a Query Loop on the home page still use it, with a redirect for its address"><br><sub>Before a category is deleted: a menu and a Query Loop on the home page still use it, with a redirect for its address</sub></td>
  </tr>
</table>

## Documentation

| Doc | What it covers |
| --- | --- |
| [Reference](docs/REFERENCE.md) | Hooks, WP-CLI, the PHP API and what is stored |
| [Development](docs/DEVELOPMENT.md) | Local setup, commands and tests |
| [Contributing](docs/CONTRIBUTING.md) | Pull requests, required checks and PR titles |
| [Releasing](docs/RELEASING.md) | How merged pull requests become releases |
| [Security](docs/SECURITY.md) | Reporting a vulnerability |
| [readme.txt](readme.txt) | What WordPress.org shows, with the FAQ and changelog |

## Project structure

```
axle-category-tag-trash.php           plugin header and PSR-4 autoloader
src/
├── Plugin.php           creates the services
├── Snapshot.php         everything about a term at the moment it was deleted
├── Snapshotter.php      captures terms on pre_delete_term, saves on delete_term
├── Restorer.php         puts a term, its posts, children and menu links back
├── Merger.php           merges one term into another, in batches
├── Access.php           per-taxonomy capability checks
├── Redirects.php        old term addresses: record, match, redirect
├── Cleanup.php          finds and deletes unused terms in batches
├── Duplicates.php       near-duplicate groups, merge groups, guard
├── Mover.php            moves terms to another taxonomy, with Undo
├── Trash.php            storage (a hidden post type) and queries
├── Purger.php           daily cleanup after the retention period
├── Abilities.php        read-only abilities: list the trash, preview a merge
├── Request.php          read-only query arguments, unslashed and sanitized
├── Health/              Site Health test for stuck background jobs
├── Admin/               trash screen, merge screen, list table, Undo notices
└── Cli/Command.php      wp axle-category-tag-trash
assets/                  term screen script and styles
tests/
├── Unit/                PHPUnit
└── e2e/                 Playwright specs and the Docker site
.wordpress-org/          screenshots
docs/                    reference, development, contributing, releasing
```

## More free plugins

Small plugins that each fill one gap in WordPress, all free with no pro version. Try them all together at [demo.axlewp.com](https://demo.axlewp.com/).

| | Plugin | What it does |
| --- | --- | --- |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-page-template-usage/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Page Template Usage](https://github.com/aryanjasala/axle-page-template-usage) | See which template every page uses, and fix the pages on a missing template |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-staging-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Staging Guard](https://github.com/aryanjasala/axle-staging-guard) | Stops staging copies from emailing real people or getting indexed, and can block live API calls |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-read-only-mode/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Read-Only Mode](https://github.com/aryanjasala/axle-read-only-mode) | Read-only mode for WordPress during migrations and deploys |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-block-restore/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Block Restore](https://github.com/aryanjasala/axle-block-restore) | Restore a single block from an old revision, not the whole post |
| <img src="https://raw.githubusercontent.com/aryanjasala/activity-log-with-undo/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Activity Log with Undo](https://github.com/aryanjasala/activity-log-with-undo) | An activity log where every change you can reverse has an Undo button |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-agent-approvals/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Agent Approvals](https://github.com/aryanjasala/axle-agent-approvals) | Hold risky AI agent calls for approval, preview what they change, and roll back a session |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-ai-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle AI Guard](https://github.com/aryanjasala/axle-ai-guard) | See and control every AI call your plugins make: cost, data sent, budgets and a kill switch |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-config-sync/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Config Sync](https://github.com/aryanjasala/axle-config-sync) | Keep settings in git, diff them against the live site, apply with a preview and undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-leftovers/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Leftovers](https://github.com/aryanjasala/axle-leftovers) | Find what deleted plugins and themes left behind, see who owns it and why, and clean it up with undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-license-tracker/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle License Tracker](https://github.com/aryanjasala/axle-license-tracker) | See which premium plugins are licensed, which lapsed and stopped getting updates, and what renews when |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-review/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Review](https://github.com/aryanjasala/axle-review) | Share drafts through private links, collect outside feedback as block Notes, and know when an approval is out of date |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-runtime-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Runtime Doctor](https://github.com/aryanjasala/axle-runtime-doctor) | Check OPcache coverage, the object cache, PHP support and limits, cron and more, with the fix for your host |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-sessions/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Sessions](https://github.com/aryanjasala/axle-sessions) | See every device signed in, sign out one, and limit sessions per role |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-smoke-test/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Smoke Test](https://github.com/aryanjasala/axle-smoke-test) | Check key pages after every update or deploy, see what broke and roll it back |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Trash](https://github.com/aryanjasala/axle-trash) | Templates, patterns, navigation menus, fonts and deleted users go to a trash first, with their original ID |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Doctor](https://github.com/aryanjasala/block-doctor) | Scan the site for broken blocks and fix them in bulk, with undo. See which posts use each block before you switch a plugin off |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-theme-ops/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Theme Ops](https://github.com/aryanjasala/block-theme-ops) | Find Site Editor changes that override your theme files, merge a theme update into them, reset them, send them to Git, move them to another site or lock them |
| <img src="https://raw.githubusercontent.com/aryanjasala/role-right-sizer/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Role Right-Sizer](https://github.com/aryanjasala/role-right-sizer) | Recommends the smallest role each user needs, from what they actually do |
| <img src="https://raw.githubusercontent.com/aryanjasala/update-rehearsal/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Update Rehearsal](https://github.com/aryanjasala/update-rehearsal) | Try plugin, theme, core and PHP updates, a new plugin, or life without one, on a disposable copy of your site in WordPress Playground first |

## License

Copyright Aryan Jasala. Licensed under [GPL-2.0-or-later](LICENSE.md).
