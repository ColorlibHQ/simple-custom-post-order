# Changelog

All notable changes to **Simple Custom Post Order** are documented here. The full,
WordPress.org-formatted history lives in [`readme.txt`](readme.txt); this file mirrors
recent releases in [Keep a Changelog](https://keepachangelog.com/) style and follows
[Semantic Versioning](https://semver.org/).

## [2.9.3] - 2026-12-17

### Security
- **The *Who can reorder* restriction could be dropped without anyone unticking it.** An empty `allowed_roles` list means "anyone who can edit posts", and validation could empty it. Slugs went through `sanitize_key()`, so ticking only a role such as `Shop_Editor` was stored as `[]`. Reset Order re-saves the whole option, so it also dropped a restriction to a role that was not registered at that moment (its plugin switched off). Slugs are now matched exactly, as post types and taxonomies have been since 2.8.9, and the stored list is kept when none of the submitted roles is registered; a save from the settings form then shows an error. Unticking every role still lifts the restriction. Sites that ticked such a role must tick it again, because the choice was never stored. Low severity: it affects display order only, and users could still move only items they can edit.
- Drag saves load and check 100 rows at a time and stop at the first one the user may not reorder (`user_can_reorder_rows()`). A request can name any number of rows, and all of them were loaded before the first permission check. Every row is still checked before anything is written.

### Changed
- The *Who can reorder* description says that the Order field in the editor and Quick Edit is not restricted. Behaviour there is unchanged.
- `settings.php` no longer calls `settings_errors()`. WordPress prints those on pages under Settings itself, so the new error would have appeared twice.

### Tests
- 16 unit and 11 regression checks cover the role list, Reset Order with an unregistered role, the settings notice, and refused and allowed drags longer than one batch. Six and eight of them fail on 2.9.2.

## [2.9.2] - 2026-12-01

### Fixed
- **Roles ticked in *Who can reorder* got "Permission denied" on every drag** (forum report by northernbear). A drag sends every row on the list page, and since 2.8.3 each row had to pass `edit_post`. Contributors cannot edit published posts or other people's posts, and Authors cannot edit other people's posts, so a ticked Contributor or Author was refused on any page holding such a row, which is every page of the All view. A ticked role is now itself the permission to reorder: for those users a post passes when they hold the type's `cap->edit_posts`, its status is one the list shows (`order_post_statuses()`), and, for a private status, they pass `read_post`. That is the set of rows the type's All list shows them (`user_may_reorder_listed_post()`). With no role ticked, the strict per-row `edit_post` rule is unchanged. The Order column's input and `scpo_set_position` follow the same rule.

### Security
- Changing a parent by dragging still requires `edit_post` on the moved item, because it changes the item's URL. The check now lives in `apply_post_parent_moves()` itself instead of relying on the caller's row check. Other users' private posts, trashed posts, and post types whose list a role cannot open stay refused.

### Changed
- The *Who can reorder* description says that a ticked role can reorder items it cannot edit.

### Tests
- 13 regression checks cover the ticked and unticked cases, private and trashed posts, a type the role cannot open, the Order column, and parent changes. Five of them fail on 2.9.1.

## [2.9.1] - 2026-11-26

### Changed
- The *Parent / child* setting's description now states that moving a published page under another page changes its URL and that WordPress does not redirect the old one (core keeps `_wp_old_slug` redirects for non-hierarchical types only). Found while testing 2.9.0: the old address of a nested page returns 404, while a nested category's old archive URL keeps working.
- Plugin Check reports no errors. `finish_order_transaction()` issues `COMMIT`/`ROLLBACK` as literal statements; the internal savepoint name and the posts/terms table and column identifiers carry a documented `phpcs:ignore`; the order-column output casts its `%d` values. No SQL sent to the database changed.

### Tests
- The suites no longer assume the original dev site (see #159) and cover parent dragging: 22 regression and 24 Chrome checks. They pass on WordPress 6.2/PHP 7.4 through 7.2/PHP 8.6, on MariaDB 11 and MySQL 8.4, with a Redis object cache, with WooCommerce, and on a multisite subsite as a site admin.

## [2.9.0] - 2026-11-26

### Added
- **Change the parent by dragging** (#156, #58, props @jgramp). On hierarchical post types and taxonomies the SortableJS engine now lets a row be dragged sideways to nest it (one level per 28 px) or move it back out. While dragging, the row's `level-N` class and "— " dashes preview the result, on both the placeholder and the floating row. `parentChain()` offers only the parents that keep the flat, depth-first list a valid tree (the row above or one of its ancestors, never above the next row's own parent), and with no sideways travel a row keeps its parent whenever that is still possible, so ordinary reordering never re-parents anything by accident. The row's subtree moves with it. Keyboard: Right / Left Arrow while a row is grabbed (`nest()`), mirrored in RTL, announced through the live region; Escape restores the level too.
- The new parent is sent with the order as `parents[<id>]=<parent id|0>` (pending moves are kept until a save is confirmed, so a failed or overlapping request never loses one). Server side `parse_parent_moves()` requires the moved rows to be part of the submitted order, and `apply_post_parent_moves()` / `apply_term_parent_moves()` apply them through `wp_update_post()` / `wp_update_term()` (slugs, permalinks, caches and save hooks as in Quick Edit), after the same per-row capability checks as reordering, with same-type, loop and existence checks. A refused move shows WordPress's message with the existing Reload button instead of leaving the list out of sync. Parent changes are applied only after the stale-order checks have passed, so a refused save never leaves a parent changed without its order.
- Setting *Parent / child* under Advanced Options and the `scpo_allow_reparent` filter. **Off by default**: in testing, an ordinary up/down drag that wobbled 14 px sideways nested the row, which for a page changes its URL. Existing sites and options written without the key stay off.

### Notes
- Only the default (SortableJS) engine; the classic jQuery UI engine is unchanged.
- Tested with WordPress 7.2 RC3 and PHP 8.6.

## [2.8.12] - 2026-11-03

Fixes the remaining "The order changed in another window or request" reports,
WooCommerce product category ordering, and MyISAM/Aria sites that could not
reorder at all since 2.8.10. Tested through five private betas with the
reporters.

### Fixed
- **WooCommerce product categories snapped back after a drag.** A drag started on WooCommerce's ☰ handle ran WooCommerce's sorter and ours at once: ours saved the pre-move order and showed "Order saved", WooCommerce wrote its own `order` meta, and the list reverted on reload (2.8.11 reported "The order changed in another window" instead). WooCommerce's `woocommerce_term_ordering` script is now dequeued wherever this plugin loads its sorter (reported by simon_a6).
- **WooCommerce Product Categories widget ("Category order") showed an old order.** It sorts by `orderby=meta_value_num, meta_key=order` directly, without the `force_menu_order_sort` flag WooCommerce's other paths set, and that meta is no longer updated. A `meta_key=order` meta sort on WooCommerce's sortable taxonomies (`woocommerce_sortable_taxonomies`, `pa_*`) now gets the manual order; meta sorts on any other key or taxonomy are still respected (reported by simon_a6).
- **WooCommerce menu-order term queries lost the custom SQL sort** after WordPress parsed the meta ordering, so ID-only and limited category queries (`fields=ids`, `number`) ignored `term_order` even though full object results were re-sorted in PHP.
- **Lists sorted by a theme or another plugin** (for example an admin `pre_get_posts` hook forcing `orderby=date`, or a late `get_terms` re-sort) now turn drag and drop off with an explanatory notice instead of failing with "The order changed in another window or request" on every drag. Both engines check at load that the rows' saved values rise in display order, which `refresh()` guarantees for a list shown in its custom order (reported by Oscar J. Irún).
- **False "order changed" conflicts.** Modern and Classic drags send a snapshot of each rendered row's saved value (`original_values`) and the server compares it, instead of assuming the display order matches the numeric database order. Real concurrent changes are still refused; harmless renumbering, quick-add normalization and a replayed save are accepted. Saves return the resulting values so queued moves and retries build on them. Older clients keep the previous protocol.
- **MyISAM and MariaDB Aria sites can reorder again** without converting any table. Since 2.8.10 they got "Safe reordering requires an InnoDB database table". These engines, and tables whose engine the host does not report, now use a single guarded `UPDATE` that compares the whole read snapshot before writing; InnoDB keeps its transaction/savepoint path. Guarded writes respect a caller's transaction, need no `LOCK TABLES` privilege, refuse oversized requests and signed-INT overflow before writing, and invalidate every attempted row's cache when a save cannot be confirmed. MyISAM/Aria cannot roll back a server crash or a mid-statement failure; the plugin reports such a save as unconfirmed and asks for a reload.

### Added
- Enabled post types get `page-attributes` support, so the Query Loop block's *Order by* offers "Ascending by order" (`menu_order`) for custom post types (reported by kingcrymson). It also shows the Order field in the editor and Quick Edit. Filter `scpo_add_order_support` (default `true`) opts out.
- Tools → Site Health → Info has a Simple Custom Post Order section: plugin version, the storage engine of both ordering tables, external object cache status, and whether a database drop-in is present. Drag errors say whether a conflict was detected at the browser snapshot or the database write.
- Unsupported-engine errors (MEMORY, CSV, …) name the table and engine and explain the next step. Tables are never converted automatically.
- Regression, browser and database-compatibility coverage for non-monotonic lists, snapshot validation, renumbering, repeated saves, hierarchical quick-add, mixed-engine transactions, NULL snapshots, large saves, mid-statement failures, the WooCommerce sorter and widget, and foreign-sorted lists.

### Upgrade notes
- WooCommerce's own `order` term meta is no longer updated by drags on product categories and attributes; every WooCommerce category list follows this plugin's order instead.
- A list that another plugin or the theme sorts in the admin now shows a notice instead of drag handles. Remove that code to reorder it again.

## [2.8.11] - 2026-10-19

### Fixed
- "Safe reordering requires an InnoDB database table" on InnoDB sites. 2.8.10 refused every save when the `information_schema` engine lookup returned nothing (restricted metadata access, database proxies, `db.php` drop-ins). `table_engine()` now falls back to `SHOW TABLE STATUS`, and a save is refused only when a known non-transactional engine (MyISAM, Aria, MEMORY, …) is positively identified. Other transactional engines (NDB, RocksDB, TokuDB, …) are no longer refused.
- Drags in hierarchical taxonomies refused as conflicts (#155, props @huubl). Terms were numbered flat while the list renders a tree, so 2.8.10's ascending-order conflict check rejected nearly every drag, reload or not. Hierarchical taxonomies are now numbered in tree order via `tree_order()`, and the quick-add form (`add-tag`) renumbers right after inserting.

## [2.8.10] - 2026-10-12

Reliability update for order saves, concurrent editing, and error recovery.
**Upgrade requirement:** the posts/terms tables used for reordering must use
InnoDB. Unsupported engines receive an error; tables are never converted
automatically. WordPress 6.2+ and PHP 7.4+ requirements are unchanged.

### Fixed
- Failed order reads/writes now return errors instead of reporting success. InnoDB batches are atomic, with rollback on failure and savepoints that preserve a caller’s transaction. Locked rows are checked against the read snapshot before updates.
- Failed resets preserve enabled post types; failed settings updates after a reset are reported separately.
- The Modern sorter displays server recovery messages as text. The Order column respects unsuccessful HTTP responses.
- Regression suites return failing exit codes and compare stored orders without assuming gapless fixtures.

### Added
- Concurrent-tab protection for Modern and Classic drags, plus stale-value checks for numeric moves. A conflicting save asks the user to reload; replaying an already-saved drag remains safe.
- Modern sorter navigation warnings while changes are pending or failed, removed after a successful save. AJAX-added rows refresh the clean list’s baseline.
- Installed-site test runner with verified restoration of post/term identifiers, order values, and plugin options; real database rollback/concurrency tests; and two-tab browser coverage.
- `scpo_ignore_custom_order` query argument to bypass automatic post ordering while preserving existing defaults for other queries.
- Isolated PHP failure-injection tests, source/minified Chrome checks, and a PHP 7.4/8.2/8.4/8.5 CI matrix.

### Changed
- Safe ordering writes require InnoDB; unsupported storage returns an explanatory error without converting tables.
- Exclude contributor guidance from distribution archives and development tests from translation extraction.
- Release validation checks both package-lock version fields. WordPress.org and GitHub release instructions and copy-ready release notes live in `.github/`.

## [2.8.9] - 2026-09-29

### Fixed
- **The sorter loaded on list views that are not in manual order.** `_check_load_script_css()` only bailed on `$_GET['orderby']`, but core sorts the Drafts and Pending views by `post_modified` (`wp_edit_posts_query()`), an admin search is in relevance order, and `?order=desc` shows the order reversed. The drag handler re-deals the visible rows' existing values in *displayed* order, so one drag rewrote the whole page into modified-date/relevance order. The gate is now `current_sortable_screen()`: only `edit.php` / `edit-tags.php` (via `$pagenow`, which also stops it matching `term.php?taxonomy=…` and plugin pages under `edit.php?…&page=…`), no `page`/`orderby`, `order` absent or `asc`, no non-empty `s`, and not the draft/pending views. `refresh()` shares the gate.
- **`get_posts()` sorts were overridden.** The `isset( suppress_filters )` branch of `scporder_pre_get_posts()` flipped *every* `DESC` to `ASC` whatever the `orderby`, so `wp_get_recent_posts()` (`orderby=post_date, order=DESC`) returned the oldest posts. An explicit sort on a date column (`post_date`, `modified`, `post_modified`) now keeps its direction. Everything else keeps the long-standing behaviour, because `get_posts()` merges its defaults (`orderby=date, order=DESC`) before any filter sees the query, so neither a missing `orderby` nor a missing `order` can be told apart from an explicit one: the default `date` becomes `menu_order`, and `DESC` becomes `ASC` (sites have relied on `get_posts( orderby=title )` returning A→Z for years). Consequences worth knowing: `get_posts( orderby=title, order=DESC )` is still A→Z (use `WP_Query`), and `get_boundary_post()` still returns the first item in manual order for both ends.
- **The global `is_search()` was used in `pre_get_posts`.** It describes the main query, so secondary queries on search pages lost the manual order, a live-search `WP_Query( s=… )` was forced into `menu_order`, and a query running before `$wp_query` existed triggered `_doing_it_wrong( 'is_search' )` (visible on every WP-CLI command). Now `$wp_query->is_search()`. In the admin, `order` is also no longer forced to `ASC` when core set its own `orderby` (Drafts showed least-recently-modified first).
- **Paginated tag lists showed the wrong terms.** `scporder_get_terms_orderby()` returned early for every non-AJAX admin request, relying on the PHP `usort()` afterwards — which only re-sorts the 20 rows SQL already picked alphabetically. Page 1 of `edit-tags.php` was the first 20 tags by *name*, shuffled into manual order, so users dragged the wrong set. `t.term_order` now goes into the SQL in the admin too; only an explicit column sort (`$_GET['orderby']`) is exempt.
- **Follow-up from review before release:** WooCommerce rewrites a product-category "menu order" query to `orderby=meta_value_num` on its own `order` meta (`wc_change_pre_get_terms()`, flagged `force_menu_order_sort`); that flag counts as a request for the manual order, so shops sorting product categories with this plugin are unaffected. Admin-side queries keep the `order=ASC` default except core's own Drafts/Pending main query. Pre-2.8.9 installs carry `scporder_install = 1`, which was set even when the ALTER failed; the constructor re-verifies the column once and stores `2` (or clears the flag if the column is missing).
- **An explicit term `orderby` was only a tiebreaker.** `t.term_order` was prepended to every orderby except `include`, and `usort()` re-sorted the result anyway, so `wp_tag_cloud()` and the classic editor's "most used" tags (`orderby=count`) got arbitrary terms. `is_replaceable_term_orderby()` now applies the manual order only for plain-field sorts (`name`, `id`, `term_id`, `slug`, `term_group`, `description`, `term_order`, `menu_order`, empty) and respects `count`, `include`, `slug__in`, `name__in`, `parent`, `term_taxonomy_id`, meta sorts and `none` (WooCommerce's menu-order meta sort excepted, see below). `wp_dropdown_categories()` (default `id`) keeps the manual order.
- **A drag on page 2+ of a paginated page tree reordered untouched pages.** `refresh()` numbered hierarchical types in one global `menu_order, ID` sequence, which interleaves the children of different parents, so the rows on one list page did not hold a contiguous run of numbers. Re-dealing a page's own values then pushed untouched rows at the page boundary onto another page — on any save, including one that moved nothing (reproduced on 2.8.8 too). Hierarchical types are now numbered depth-first by `tree_order()`, exactly as the list table renders them (orphans — pages whose parent is trashed or in an unordered status — last, flat, grouped by parent, as `_display_rows_hierarchical()` lists them), so each page of the "All" view is a contiguous run (the ancestors WordPress repeats at the top of a page precede it). The sorter reads each row's real parent from WordPress's hidden Quick Edit data, so orphans are no longer attached to whichever row precedes them. Sibling order is unchanged; a flat query that mixes levels (e.g. `get_posts( post_type=page )`) now returns pages in that same reading order. This is the server half of #58; constraining mouse drags to siblings is still 2.9.0.
- **Keyboard reordering in trees.** `moveUp`/`moveDown` stepped one DOM row and re-derived `descendantsOf()` each step, so a parent could not move down, a leaf moved into a sibling's subtree and "adopted" its children, Escape did not restore the original order, and a child could end up above its parent. Keyboard moves on hierarchical lists now swap whole sibling subtrees (`moveBlock()`), Home/End go to the first/last sibling, boundaries are announced instead of being counted as moves, and Escape restores a snapshot taken at grab time. The subtree map is built once from WordPress's own `level-N` markup (`buildTree()`) instead of from current DOM adjacency, which also fixes a mouse drag "adopting" rows that were dropped between a parent and its child earlier.
- **Adjacent posts skipped ties.** The where-filters stripped WordPress's `post_date = X AND ID < N` tiebreaker and put nothing back, so with duplicate `menu_order` values the strict `<`/`>` skipped a post until the list screen renumbered the type. They now compare `(menu_order, ID)`, sort on both, and use the `$post` WordPress passes to the filter (5-arg/2-arg hooks) instead of the global.
- **Seeding and settings writes.** `sanitize_options()` seeded *every* enabled type on *every* `update_option()` (including the Reset Order handler's and twice on `add_option`), so resetting one type renumbered all the others. It is now side-effect free; `seed_newly_enabled()` runs on `add_option_`/`update_option_scporder_options` for types that were not enabled before. The shared tie-break `post_order_by()` settles ties the way WordPress displayed them before the type was sorted — `post_title` for hierarchical types (core's `menu_order title`), newest first otherwise — used by seeding, `refresh()` and `scpo_set_position` alike, so the paths still agree. Terms tie on `name`.
- **Programmatic option writes switched the drag handle off.** Any `update_option( 'scporder_options' )` without a `show_handle` key (Reset Order on an install whose options predate 2.7.0) stored `'0'`. Absent now means "off" only when the input carries the settings form's hidden `_scpo_form` marker.
- **Types/taxonomies with capitals were dropped.** `sanitize_key()` lowercased them (`Genre` → `genre`), which never matched again. Values are now matched exactly against `get_post_types()` / `get_taxonomies()`, which also drops unknown and duplicate entries.
- **Drag payload handling.** `serializeOrder()` included an open Quick Edit row (duplicate ID) and the legacy engine serialised the Bulk Edit row as `bulk[]=edit`, which failed the whole batch with a 403. Client side both are excluded; server side `parse_order_ids()` parses the payload by hand (no `max_input_vars` truncation or warning), skips non-numeric values, drops repeated IDs, and rejects an empty payload instead of reporting success. The handlers now prime the post/term caches, read current values in one query and write only changed rows in one batched `CASE` update.
- **The drag sorter was not tolerant of stray output** (the 2.8.6 fix only covered the Order column). It now recovers the JSON reply after foreign output, detects a trailing `-1` as an expired nonce, and applies the same to the nonce refresh.
- **`scpo_set_position` rewrote the whole type row by row** — one `UPDATE` plus one `clean_post_cache()` per row, including unchanged rows, with a `post_date DESC` tie-break that disagreed with `refresh()`. It now uses `renumber_rows()` with the current values (changed rows only) and `post_order_by()`, and rejects position 0.
- **Reset Order** ran a raw `UPDATE` with no cache invalidation, accepted any post type (e.g. `nav_menu_item`), and its option write triggered the sanitizer's seeding of every other enabled type. It now collects the changed IDs for `invalidate_order_cache()`, accepts only `resettable_post_types()`, and the form warns that Page Attributes values are overwritten and sorting is turned off.
- **`get_the_terms()` stayed stale under a persistent object cache** — the per-post `{$taxonomy}_relationships` cache is not cleared by `clean_term_cache()`. A `get_the_terms` filter now sorts its result. The PHP term sort is also stable on PHP 7.4.
- **Install flag without a column.** `scporder_install` was set even when the `ALTER TABLE` failed, after which every term query failed with "Unknown column t.term_order". The flag is now only set once the column exists (retried at most daily), and term ordering is skipped until then. Uninstall no longer drops a `term_order` column that existed before this plugin was installed (`scporder_term_order_owner`).
- **Multisite uninstall** switched blogs without `restore_current_blog()`; it now uses `get_sites()` and restores after each site.
- **Role restriction locked out super admins** on subsites where they hold no role.
- **Setup notice** was shown to, and dismissable by, any user who could reach wp-admin (`dismiss_notices()` had no capability check), kept showing when only taxonomies were enabled, and used jQuery plus an absolute `admin_url()`. Now `manage_options` only, vanilla JS, root-relative.
- **Reset Order used an absolute `admin_url()`** for its AJAX request, the same cross-origin failure fixed for the reorder endpoints in 2.7.0.

### Changed
- **Cache invalidation above the threshold** no longer calls `wp_cache_flush_group()`, which discarded every cached post or term on the site. It deletes the changed rows with `wp_cache_delete_multiple()` and bumps `last_changed` once — everything a changed order value can leave stale — and works on backends without group-flush support. `refresh()` also renumbers only the type being viewed and writes only rows whose value changes. (With the default top placement a new item is written below the current minimum, so the next `refresh()` still shifts every row of the type by one — but as a few batched queries with bulk invalidation, instead of a site-wide cache flush.)
- The failed-save toast stays up with **Retry** and **Dismiss** buttons; requests time out after 20 s into the existing retry path; a queued save waits until an in-progress drag or keyboard grab ends; a missing `scporder_vars` no longer wedges saving.
- Grip handles get an `aria-describedby` instructions element, boundary moves are announced, and handles are injected into rows added after load (Quick Edit, AJAX-added terms) via a `MutationObserver`.
- Order column: renumbers visible inputs after a drag, validates with `valueAsNumber` (no more `"1e3"` → 1 or `"2.9"` → 2), and no longer double-submits on Enter + blur. Its script is not enqueued for hierarchical types.
- CSS uses logical properties (RTL), `--wp-admin-theme-color`, and adds `forced-colors` rules; SortableJS animation is 0 under `prefers-reduced-motion`; mousedown in inputs/selects/buttons no longer starts a drag.
- Classic engine: `fixHelper` is declared before use (it was `undefined`), and sortable `items` exclude Quick/Bulk Edit and no-items rows.
- New `scporder_vars.i18n` strings: `instructions`, `atTop`, `atBottom`, `retry`, `dismiss`.
- `Simple_Review` renamed to `SCPO_Review_Notice` (the generic name is shared by other Epsilon-framework plugins, and declaring it twice is fatal). ABSPATH guards added to both PHP files; `load_plugin_textdomain()` is no longer called (WordPress.org translations load automatically) — the public `load_scpo_textdomain()` method is kept as a deprecated no-op.
- Plugin header: `Requires: 6.2 or higher` (not a header WordPress reads) → `Requires at least: 6.2`; removed `Tested up to` (it belongs in readme.txt only); current Plugin URI, description and copyright; licence text aligned with "GPLv3 or later".
- Development tooling updated to the latest releases (grunt 1.6, grunt-cli 1.5, cssmin 5, uglify 5, compress 2, load-grunt-tasks 5; Node ≥ 14) with `npm audit` clean; the built assets and zip contents are byte-identical to before. `package-lock.json` is now committed.
- Removed the `?filter=5` from the settings page's review link (flagged by Plugin Check as soliciting five-star reviews).

## [2.8.8] - 2026-08-26

### Fixed
- **Enabling a post type destroyed the order it already had.** `sanitize_options()` seeded a newly enabled type by `post_title ASC` (pages) or `post_date DESC` (everything else), ignoring `menu_order` entirely — so ticking "Pages" in Settings silently alphabetised the whole site. For pages that is WordPress's *own* Page Attributes → Order field, and for a site arriving from another sorting plugin it is the order that plugin left behind. Worse, the loop runs for **every enabled type on every settings save**, not just newly enabled ones, so any later visit to the settings screen could re-flatten the order again. Seeding now preserves an existing sequence and only falls back to title/date when there is genuinely nothing to preserve — that is, when every row of the type shares a single `menu_order` value, which is what an untouched site looks like. Reported by [@martinsauter](https://wordpress.org/support/users/martinsauter/) ("destroying any existing order") and diagnosed by [@jamieburchell](https://wordpress.org/support/users/jamieburchell/), who arrived from another sort plugin whose values started at `0`.
- **The two renumber paths broke ties differently.** `refresh()` orders on `menu_order ASC, ID ASC`; the seeding above used a title/date tie-break. Both renumber the same rows, and a site hits whichever runs first, so two rows sharing a `menu_order` could come out in one order after a settings save and the other after simply viewing the list — an order that appears to change on its own. Both now break ties on ID.
- **2.8.7 regression, same area.** Adding `COUNT(DISTINCT)` to `is_already_sequential()` in 2.8.7 was correct for repairing duplicates, but it also widened the set of sites the destructive seeding fired on: a type whose values were, say, `{1,2,2,4}` was skipped in 2.8.6 and reseeded in 2.8.7. With seeding no longer destructive this is moot in either direction, but it is worth recording that 2.8.7 briefly made the older bug easier to hit.
- **Dragging a parent in a page tree left its children behind** until the page was reloaded (reported by [@jamieburchell](https://wordpress.org/support/users/jamieburchell/)). WordPress renders a hierarchical list as one flat run of `<tr>`s, so moving a parent moved only its own row. What was *saved* was always correct — the list table re-nests children under their parent on the next render and `post_parent` is never touched — but the screen disagreed with it in the meantime, which read as a broken drag. The sorter now carries a row's whole subtree with it, on mouse drag, on keyboard move and on keyboard cancel, using the `level-N` class WordPress puts on every row. Flat lists (posts, custom post types, non-hierarchical taxonomies) are unaffected. **This is not full hierarchical ordering** — constraining drags to siblings remains #58, planned for 2.9.0.

## [2.8.7] - 2026-08-26

### Fixed
- **Drag-and-drop silently doing nothing when rows share an order number.** Reordering reuses the *existing* set of `menu_order`/`term_order` values from the dragged rows and re-deals them positionally, which is what keeps other pages of a paginated list untouched. That only works while the values are distinct: where two rows shared a number, sorting and re-dealing the same multiset wrote back exactly the value each row already had — the save reported success and the order never moved, and because the two rows were still tied, which one came first stayed a coin toss on the front end. The reused set is now forced to strictly increase, so every position gets its own value. Reported by [@literayz](https://wordpress.org/support/users/literayz/).
- **Duplicate order numbers were never repaired.** `is_already_sequential()` — the pre-check that decides whether `refresh()` needs to renumber — compared `COUNT`/`MAX`/`MIN` only, so any set with a duplicate *and* a compensating gap (e.g. `{1, 2, 2, 4, 5}`: COUNT 5, MAX 5, MIN 1) read as a clean 1..N sequence and was skipped forever. The probe now also compares `COUNT(DISTINCT …)`, so duplicates are detected and normalized on the next list-screen render. This is the third correction to this guard; see 2.8.5 for the `MIN === 1` one.
- **Rows in a custom post status were excluded from ordering.** Every order query hard-coded the five built-in statuses (`publish`, `pending`, `draft`, `private`, `future`). A row in a status registered by another plugin — editorial workflows, "archived", and similar — was therefore left out of both the probe and the renumber, while still rendering in the list table and still being draggable. It kept whatever `menu_order` it had (usually `0`) as its neighbours were renumbered from `1`, which is one of the main ways the duplicates above were created. The status set now comes from `get_post_stati( [ 'show_in_admin_all_list' => true ] )` — exactly the statuses a list table's "All" view shows, so the rows the plugin numbers match the rows the user can see and drag. On a stock site this resolves to the same five statuses, so the change is purely additive.
- **Options left behind on uninstall.** Only `scporder_install` was deleted, so `scporder_notice`, `scporder_options` and `simple-rate-time` survived an uninstall and were silently restored on a later reinstall. All four are now removed (per-site on multisite, as before). Reported by [@jamieburchell](https://wordpress.org/support/users/jamieburchell/).
- **The bundled review notice never ran.** `SCPO_Engine::load_dependencies()` runs on `init` at priority 10 and includes `class-simple-review.php`, whose constructor registered *another* `init`/10 callback. `WP_Hook::apply_filters()` iterates a priority's callbacks with a by-value `foreach`, so a callback added to the priority already being walked is never seen, and `Simple_Review::init()` had been dead since the include was moved to `init`. It now runs immediately when `init` has already fired, so the class no longer depends on when it is included. Also spotted by [@jamieburchell](https://wordpress.org/support/users/jamieburchell/).

### Changed
- **`Tested up to` is now `7.1`, set in a proper release.** The 2.8.6 header was edited in place in the already-published SVN tag, which changed the files wordpress.org serves for a version that was already installed on live sites. Wordfence compares installed files against the copy wordpress.org holds for that version, so every site that had updated to 2.8.6 before the edit started reporting `simple-custom-post-order.php` and `readme.txt` as **Modified Plugin File**. Nothing was compromised — the sole difference was the one header line. Reported by [@timwakeling-1](https://wordpress.org/support/users/timwakeling-1/) (thread: "Wordfence warnings being generated due to file differences"). Published tags must never be edited after release; compatibility bumps now ship as a version like any other change.
- **The review notice no longer depends on jQuery.** It enqueued jQuery on every admin page and printed an inline jQuery block that was not dependency-ordered, so any site that defers or removes jQuery in wp-admin would have thrown `jQuery is not defined` on every screen once the notice started rendering again. It is now vanilla JS, posts to a root-relative same-origin admin-ajax path (matching the reorder endpoints), and delegates its dismiss handler so core's injected `.notice-dismiss` button is caught regardless of script order.
- **The review notice will not reappear all at once on existing sites.** A stored `simple-rate-time` more than 90 days in the past can only have come from the period when the notice was not rendering at all — any install that actually saw it pushed the value forward. Re-enabling would have fired the notice on the very next admin page load for all of those at once, so a long-elapsed timer is given a fresh week instead. Values in the future are never touched: a site that clicked *Don't show again* stays dismissed.
- The review notice's message is no longer passed through `sprintf()`. The string carries no placeholder, and running a translated string through `sprintf()` corrupts any locale whose text contains a literal `%`.
- `Simple_Review` now returns early for users without `manage_options` before touching options, and its AJAX handler verifies the capability as well as the nonce.

## [2.8.6] - 2026-07-27

### Fixed
- **"Couldn't update the order — please try again" from the numeric Order column.** The column script had none of the resilience the drag-and-drop sorter has had since 2.7.0, and collapsed every possible failure into one alert. Three distinct causes produced that identical message:
  - **Expired nonce.** `check_ajax_referer()` answers `-1`/403, which the script treated as a flat failure with no recovery. A list screen left open past the nonce window — or any site whose security plugin shortens `nonce_life` — failed every Order-column save until the page was manually reloaded, while drag-and-drop on the same screen kept working. The script now detects the `-1` body, fetches a fresh nonce from `scpo_refresh_nonce`, and retries once, transparently.
  - **Stray output from another plugin.** The response was parsed with `res.json()`, so a notice or deprecation printed before the JSON made the parse reject — reporting failure for a write that had already succeeded server-side. Parsing is now tolerant, matching the sorter's `JSON.parse`-in-try/catch, and recovers the payload from anywhere in the body.
  - **Transient network errors,** which now retry once after 800ms before reporting.
- **An Order box rendered on rows the user cannot reorder.** `scpo_set_position` has required `edit_post` on the specific row since 2.8.3, but the column is registered off the broad reorder capability, so the two could disagree — most often on a custom post type registered with its own `capability_type` and no `map_meta_cap`, where even administrators fail the meta-cap check. The result was an editable control that rejected every save. `render_order_column()` now checks `current_user_can( 'edit_post', $post_id )` and renders the position as read-only text where the save could not succeed.

### Changed
- The Order column surfaces the server's own message (`Permission denied.`, `Invalid item.`) and distinguishes an expired session and a connection failure, instead of showing one generic string for every cause. Two new localized strings, `expired` and `network`, join `error` in `scpoOrderCol`.

## [2.8.5] - 2026-07-27

### Fixed
- **Stale order values under a persistent object cache.** Every order write in the plugin is a raw `$wpdb` query, so none of them passed through `clean_post_cache()`/`clean_term_cache()`. With Redis/Memcached in play, the written rows kept serving their pre-write `menu_order`/`term_order` — showing as stale or duplicated numbers in the admin Order column until the cache was flushed by hand. Two paths were entirely uncovered: the gapless renumber (`renumber_rows()`) and the sibling shift in new-item placement. Order writes now funnel through a single `invalidate_order_cache()` helper. Reported by [@raveendrawpc](https://github.com/raveendrawpc) (#154).
- **Wrong taxonomy term order on the front end,** from the same root cause. Post ordering really is applied in SQL (`ORDER BY menu_order`), so it reads the live value — but term ordering is re-sorted in PHP by `taxcmp()` on `$term->term_order`, and those `WP_Term` objects come from the object cache. A stale entry therefore produced genuinely wrong term order for visitors, not merely wrong-looking numbers in wp-admin.
- **Term reorders busting the wrong cache entries.** `clean_term_cache()` interprets a bare ID list as **term_taxonomy_ids**, not term_ids, so the existing `clean_term_cache( $term_id )` calls in the drag handler cleared the wrong rows anywhere the two identifiers have diverged. Callers that know the taxonomy now pass it; the drag handler's IDs are resolved per term.
- **A blind spot in the "already gapless?" skip guard.** The pre-check compared `MAX` against `COUNT` only, so a set like `{-1, 2, 3, 4, 5}` read as clean and skipped renumbering. It now also requires `MIN === 1` (`is_already_sequential()`).

### Changed
- **New-item placement is a single-row write.** With `new_post_position` set to `'top'` (the default), publishing ran `UPDATE … SET menu_order = menu_order + 1` across the entire post type — an O(N) write on *every* publish, and, being raw SQL, one that left all N shifted rows stale in the object cache. Top placement now writes `MIN(menu_order) - 1` and bottom writes `MAX(menu_order) + 1`, so both touch exactly one row and the existing `clean_post_cache( $post_id )` covers them. Ordering is unchanged: gaps and negatives sort correctly, and `refresh()` normalizes back to `1..N` before the list screen renders. `menu_order = 0` is never written, as that is the handler's "not yet placed" sentinel.
- Seeding a newly enabled post type or taxonomy in `sanitize_options()` now goes through `renumber_rows()` — one batched `CASE` UPDATE plus cache invalidation, instead of one `$wpdb->update()` per row with none.

### Added
- Filter `scpo_cache_flush_group_threshold` (`int`, default `500`; args `$threshold, $table`) — the row count above which `invalidate_order_cache()` prefers a single `wp_cache_flush_group()` to per-row invalidation. Below the threshold it invalidates row by row, so an ordinary drag save no longer discards every cached post on the site; above it, and only where the backend reports `wp_cache_supports( 'flush_group' )`, it takes the O(1) group flush. Backends without group-flush support always use the per-row path, so the fix applies everywhere rather than silently doing nothing.

## [2.8.4] - 2026-07-14

### Fixed
- **Very slow admin on sites with many posts.** The order-normalization routine `refresh()` was hooked on `admin_init` with no screen check, so it ran on *every* admin page — Dashboard, Plugins, Tools, Settings — not just the sortable list screens. On each run it issued a `COUNT`/`MAX` per enabled type and, whenever a type's order wasn't already gapless, renumbered the whole type **one `UPDATE` per row**. On a site with ~3,000 posts across several enabled types that meant thousands of queries and multi-second TTFB on pages that never display a sortable list (one report measured ~9.5s and 14,000+ queries on `plugins.php`). `refresh()` now runs only on the post/taxonomy list screens where the manual order is actually shown (gated by the same `_check_load_script_css()` check the sorter uses), and off-list admin pages do zero order work. Reported by [@crossy](https://wordpress.org/support/users/crossy/).

### Changed
- The order renumber now writes a gapless `1..N` sequence in a **single chunked `CASE` `UPDATE`** (batched at 1,000 rows, `max_allowed_packet`-safe, fully `$wpdb->prepare()`-bound) via a new internal `renumber_rows()` helper, instead of one `UPDATE` per row. A dirty list of 2,500 items now normalizes in ~5 queries instead of ~2,500. No change to ordering behavior — every read already tolerates gaps (`ORDER BY menu_order`/`term_order`), so the numbering is only tidied right before the ordered list is rendered.

## [2.8.3] - 2026-07-01

### Security
- **Per-object authorization on the reorder AJAX endpoints.** The three reorder writes (`update_menu_order`, `update_menu_order_tags`, `scpo_ajax_set_position`) previously gated only on a nonce plus the broad reorder capability (`scporder_user_can_reorder()`, default `edit_posts`) with no check that the submitted IDs were ones the user may actually edit. Any signed-in user able to reach the endpoints could forge arbitrary post/term IDs and reshuffle their stored order — including posts, pages, or terms outside their own edit permissions (a broken-object-authorization / IDOR pattern; impact bounded to ordering integrity, no content disclosure or editing). Each submitted ID is now validated — the object must exist, belong to an enabled sortable type, and pass `current_user_can( 'edit_post', $id )` (posts) or the taxonomy's `manage_terms` capability (terms) — before its order is written; the drag handlers reject the whole batch (`403`) on any unauthorized ID. No behavior change for the usual reorder users (administrators/editors). Reported by the WordPress.org Plugin Review Team's automated scan.

### Fixed
- Manual post order is no longer ignored on the admin Posts list after using the **"All dates"** or **category** dropdown filters. Those filters submit an empty search field (`s=`) alongside the search box, and WordPress flags any query with the `s` var *present* as a search (`is_search()` keys off `isset()`, not a non-empty value) — so the plugin was skipping its custom order whenever a filter was applied. The order now applies while filtering; genuine searches (a non-empty term in admin, `is_search()` on the front end) are still left untouched. Props [@r-a-y](https://github.com/r-a-y) (#153).

## [2.8.2] - 2026-06-26

### Fixed
- Newly created posts/items no longer default to the **bottom** of the manual order. The 2.8.0 new-item-placement feature shipped with a `bottom` default, which silently reversed long-standing behavior — pre-2.8.0, a new post's `menu_order = 0` sorted first and `refresh()` renumbered it to `1`, so new items landed at the **top**. On every site upgrading from before 2.8.0 the option key is absent, and the getter resolved absent → `bottom`, surfacing as "the latest post is stuck at the bottom of the admin list." The default is back to **top**; an explicit `bottom` choice saved in Settings is still honored. Reported by @ffusion and @deisedesign.

## [2.8.1] - 2026-06-22

### Added
- **Reversible previous/next links** — new **`scpo_reverse_adjacent_posts`** filter to flip the direction of the previous/next post-navigation links for manually-ordered posts and custom post types. The 2.7.2 fix (#146) made "previous" the item *before* the current one in the arranged order and "next" the item *after* — correct for sequential content, but the opposite of what sites built around WordPress's native chronological convention expect. Return `true` from the filter to restore the pre-2.7.2 direction without editing your theme's template tags. Reported by @sarahmelyne.

## [2.8.0] - 2026-06-17

### Added
- **New-item placement** — choose whether newly created posts/pages/items are added to the **bottom** or **top** of the manual order (the default was `bottom` here and became `top` in 2.8.2) (Settings → SCPOrder → Advanced). Props [@mplusb](https://github.com/mplusb) (#45).
- **Optional "Order" column** — an editable position number column on enabled **non-hierarchical** post-type lists. Type an exact position to move an item — including **jumping it across paginated pages** — backed by a new `scpo_set_position` AJAX endpoint. Off by default; toggle via Settings and hide/show via Screen Options. (Hierarchical types like Pages get dedicated tree ordering in a later release — #58.) Props [@mplusb](https://github.com/mplusb) (#76, #89, #136).
- **Role-based reordering** — restrict drag-and-drop to selected roles in Settings, plus a new **`scpo_capability`** filter for developers (default `edit_posts`). Props [@mplusb](https://github.com/mplusb) (#95, #133).

## [2.7.3] - 2026-06-04

### Fixed
- Quick Edit / Bulk Edit fields (`<input>`, `<select>`) were not clickable with the left mouse button on post/page list screens when the **Modern (SortableJS)** engine was active. SortableJS excluded the inline-edit rows from dragging via `filter`, but its default `preventOnFilter: true` still called `preventDefault()` on the mousedown, cancelling native focus and dropdown-open (right-click was unaffected because SortableJS bails on non-left buttons first). Set `preventOnFilter: false` so filtered rows stay undraggable while their fields remain fully interactive. The Classic (jQuery UI) engine was never affected. Reported by @stilografico and @tedmw.

## [2.7.2] - 2026-06-03

### Fixed
- Previous/next post navigation (`get_previous_post()` / `get_next_post()` and the `*_post_link` template tags) returned the wrong adjacent post — often reversed — for manually-ordered posts and CPTs. The plugin rewrote only part of WordPress's adjacent-post `WHERE` clause (leaving the `post_date`/`ID` tiebreaker intact) and used the wrong direction. The clause is now fully rewritten to walk `menu_order`, with previous/next matching the manual order. Props [@beatricelucaci](https://github.com/beatricelucaci) (#146).

## [2.7.1] - 2026-06-02

### Fixed
- Post order could be scrambled on **MariaDB / MySQL 8** when `menu_order` was re-normalized after gaps appeared (e.g. after deleting an item). The gap-compacting step relied on a MySQL user-variable ranking (`@row_number`) whose evaluation order is undefined on those databases. Re-numbering is now done deterministically in PHP. Props [@alexgw](https://github.com/alexgw) & [@sebastiencyr](https://github.com/sebastiencyr) (#147, #119).
- `get_terms()` / `wp_get_object_terms()` calls that request `orderby=include` are now honored instead of being overridden by the custom term order. Props [@glebkema](https://github.com/glebkema) (#67, #66).

### Changed
- Custom term ordering now applies when *any* queried taxonomy is sortable (previously only the first taxonomy in a multi-taxonomy query was checked) and keeps the caller's `orderby` as a fallback tiebreaker. Props [@goaround](https://github.com/goaround) (#104).

## [2.7.0] - 2026-06-02

### Added
- **Modern SortableJS drag-and-drop engine**, now the default — dependency-free vanilla JavaScript, no jQuery UI.
- **Touch support** — press-and-hold to drag on phones and tablets (taps and vertical scrolling still work).
- **Full keyboard accessibility** — Tab to a row, Space to grab, arrow keys / Home / End to move, Space to drop, Escape to cancel; every step announced via an ARIA live region.
- **Visible save feedback** — a "Saving… / Order saved" toast while reordering.
- **"Drag & Drop Engine" setting** (Settings → SCPOrder) — choose Modern (SortableJS) or Classic (jQuery UI).
- **"Drag handle" setting** — show a grip icon on row hover; shown by default, can be turned off, and never affects accessibility.
- **`scpo_use_sortablejs` filter** — force the engine in code (overrides the setting).
- **`scpo_refresh_nonce` AJAX endpoint** — backs transparent nonce refresh.
- Honors the `prefers-reduced-motion` user setting.

### Fixed
- **Reordering silently failing to save** in some environments — the AJAX request is now always same-origin (root-relative), fixing reverse proxies, load balancers, non-standard ports, and HTTP/HTTPS or domain mismatches.
- **Expired security nonce** now auto-refreshes and retries the save, so long-open edit screens (or sites with a shortened `nonce_life`) keep saving without a reload.

### Changed
- Rapid successive drags are coalesced into a single request (the final order always wins), with one automatic retry on transient network errors.
- Admin assets are minified, with unminified sources loaded automatically under `SCRIPT_DEBUG`; `grunt minjs` now builds CSS as well as JS.
- The classic jQuery UI Sortable path is retained as an opt-out fallback.

### Removed
- Unused/dead `assets/taxonomy_order.js`.

### Compatibility
- Fully backward compatible. Existing settings, hooks (`scp_update_menu_order`, `scp_update_menu_order_tags`, `scpo_post_types_args`), the global `$scporder`, and the `scporder_options` structure are unchanged. Two optional keys were added with safe defaults: `engine` (`sortable`) and `show_handle` (`1`).

## [2.6.1] - 2026-06-01
- Confirmed compatible with WordPress 7.0; maintenance release with no functional changes.

## [2.6.0] - 2026-01-09
- Settings page rewritten on the WordPress Settings API; security hardening (SQL injection, XSS); PHP 8.4 compatibility; targeted cache invalidation; "Settings" plugin action link.

---

Older releases (2.5.x and earlier): see the Changelog section of [`readme.txt`](readme.txt).
