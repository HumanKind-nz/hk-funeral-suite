# Changelog

All notable changes to the HumanKind Funeral Suite plugin will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0] - Unreleased

A rewrite of the plugin, plus the new catalogue sync module and opt-in block theme support. 2.0.0 also includes every fix released on the 1.4.x line after 1.4.17 (1.4.18 to 1.4.24), so a site on any 1.4.x release can update straight to it. See "Included from 1.4.18 to 1.4.24" below.

### Architecture
- **Rewritten** entire plugin from class-based architecture to namespaced functions in `inc/`
- **Added** `@wordpress/scripts` dual build system — separate builds for blocks and settings
- **Added** JSX blocks with `useEntityProp` for all 6 CPTs — no more vanilla JS or PHP meta boxes
- **Added** React settings page using `@wordpress/components` and the REST `/wp/v2/settings` endpoint
- **Added** Native block `lock` attributes replacing the old MutationObserver hack
- **Removed** all legacy class files from `includes/` directory
- **Removed** jQuery dependency — the plugin is now fully vanilla JS/React

### Added
- **Construction on caskets and urns** (2.0.0-rc.8). A new field, `_hk_fs_casket_construction` and `_hk_fs_urn_construction` ("Solid wood", "Veneer"), for a fact about the product that's the same at every location. On sites connected to the HumanKind catalogue it comes from the catalogue as `attributes.construction`, and `GET /state` exports it as `meta.construction`. It's also in the casket and urn details block. A value the catalogue sets is marked as the catalogue's (`_hk_fs_{type}_construction_source`); a payload that leaves construction out or sends it empty clears it only if the catalogue set it or the type is catalogue-locked. A value entered on the site is never erased that way, and editing a catalogue value on the site makes it the site's. Ownership changes only when the sync actually writes: if the catalogue sends the value the site already has, it stays the site's, and an editor saving the value that's already stored leaves ownership as it was. Writes claim first: the catalogue's mark is saved and checked before the value, and taken back if the value then doesn't save, so a value is never stored without its claim and a retry always finishes the job. Clearing removes the value, then the mark, and checks that both are gone. Every check reads the database directly, and a write that didn't take fails the product (`construction_write_failed`, `construction_clear_failed`). Shown where a site wants it:
  - **Product Grid:** a "Show construction" setting (`show_construction` in `[hk_product_grid]`), off by default, adds a line under the product name on products that have one
  - **Block bindings:** the `hk-funeral-suite/field` source serves both keys, and an empty value removes the bound block
  - **Beaver Builder and WP Grid Builder cards:** `[hk_custom_field key="_hk_fs_casket_construction" hide_empty="true"]`. The new `hide_empty` option on `[hk_custom_field]` prints nothing at all (no wrapper, no `before` or `after`) when the field is empty and there's no fallback. `[hk_custom_field]` now always escapes construction as plain text, and treats a value of "0" as a value (it used to show the fallback) and whitespace as empty
- **Catalogue sync module** (`inc/catalogue-sync.php`) — connects a site to an external master product catalogue. Disabled by default; enabled per site by provisioning a shared secret via the `HK_FS_CATALOGUE_SECRET` wp-config constant (option fallback: `hk_fs_catalogue_secret`)
  - REST namespace `hk-fs-catalogue/v1` with HMAC-signed requests (`X-HKFS-Timestamp` + `X-HKFS-Signature`, ±5 minute replay window, constant-time compare)
  - `GET /state` exports current products per type (posts, meta, terms, images, master IDs) for import, package visibility, and drift detection
  - `POST /stamp` adopts existing posts by writing stable master IDs, so the first publish updates in place instead of duplicating
  - `POST /sync` full-state reconcile: upserts matched only on master ID (slugs kept on rename), price stored as numeric string or literal `POA`, categories matched on stable master term IDs, images sideloaded only when their version hash changes, stamped posts absent from the payload drafted (soft, reversible), unstamped posts reported as strays and never touched. Idempotent — replaying a payload is a no-op
  - Editor lock via the `hk_fs_catalogue_managed_types` option: server-side capability denial (edit, delete, create) for catalogue-managed types, with a "Managed by HumanKind Catalogue" badge and notice in list tables. Flipping the option per site is the switchover to central management
  - The lock covers each locked type's category taxonomy too: no adding, renaming or deleting terms, and the Categories menu item goes (2.0.0-rc.3). The catalogue owns those names, and the sync still writes them.
  - Every `hk-fs-catalogue/v1` response, including auth errors, is sent with `Cache-Control: no-store` and `Do-Not-Cache` headers. Found live on GridPane hosting: the NGINX Redis page cache stored a signed `GET /state` response and served the full product export to unsigned requests, bypassing HMAC auth. GridPane's srcache ignores `Cache-Control` but honours the upstream `Do-Not-Cache` header
- **Image batching for `POST /sync`.** A first publish can need dozens of image sideloads, more than fit inside a 60 second gateway timeout. Each request now sideloads at most `image_fetch_limit` images (body field, 1 to 100; default 8, filterable with `hk_fs_catalogue_image_fetch_limit`) and always reconciles every product's data in full. Images over the limit are reported as pending and the post keeps its current image until they arrive. Replaying the same payload drains them
  - Response adds `complete`, `image_fetch_limit`, `counts.images_fetched`, `counts.images_pending` and `counts.image_errors`. Each product result adds `image_primary` and `image_secondary` (`none`, `unchanged`, `fetched`, `pending` or `error`) and an `image_error` message when one failed. Existing fields are unchanged
  - A failed download is remembered for its `sync_run_id`, so replays in the same publish don't spend their budget retrying it. The next publish tries it again
  - An image with no version uses its URL as the version, so it is downloaded once rather than on every sync
  - Each request also has a time budget: no new sideload starts once 35 seconds of the request have gone (filter: `hk_fs_catalogue_image_time_budget`), and the rest are reported as pending. Each download gets 15 seconds instead of WordPress's 300 (filter: `hk_fs_catalogue_image_download_timeout`), applied only to the sync's own downloads. A stalled image host can no longer hold a request past the gateway timeout: the worst case is the budget plus one download
- `hk_fs_cache_purged` action, fired after the once-per-request cache purge with the purged post IDs
- Catalogue sync test harness in `tests/catalogue-sync/` (WP-CLI, for disposable local sites only; left out of the release zip)
- **`wp hk-fs roles-audit`**: read-only WP-CLI report on the 1.x `funeral_staff` / `funeral_manager` roles. For each role: whether it exists, how many users hold it, which of its 1.4.23 capabilities it lacks, which capabilities other plugins added (kept), what the update does to it, and which suite posts it can edit afterwards (all, own drafts or none). Also lists every user holding a legacy role, users with no role, and users with application passwords (such as a Google Sheets sync account). Runs against a 1.x site from a 2.x copy of the plugin: `wp --require=<path>/inc/cli.php hk-fs roles-audit`
- **Block theme support**, all opt-in. See `block-theme-guide.md`
  - **Product Grid block** (`hk-funeral-suite/product-grid`) and the matching `[hk_product_grid]` shortcode, one server-side renderer behind both. Products grouped by category in catalogue order (`menu_order`, then name), or by price or name; formatted prices (whole dollars without decimals, prices with cents to two places) with a configurable POA label, legacy price text shown verbatim, empty prices hidden; semantic `section`/`ul`/`li` markup with configurable heading levels; product names keep basic inline formatting and lose any other tag; responsive images with an alt fallback. Its stylesheet loads only on pages that show a grid. The editor previews it with ServerSideRender
  - **Block bindings sources** `hk-funeral-suite/price` and `hk-funeral-suite/field`, so core blocks can show HK prices and fields to visitors. `core/post-meta` cannot: every HK key is protected and the post types are not publicly viewable. The field source serves only the fields the plugin registers for the post type and never the catalogue's internal keys. A paragraph or heading bound to an empty value is removed. Values preview in the editor
  - **Query Loop support**: a `query_loop_block_query_vars` filter restores HK post types that core replaces with blog posts, with catalogue order for loops sorted by menu order (the REST API gets the same tie-break, so the editor preview matches). Query Loop variations per enabled product type ("Caskets (HK)", "Urns (HK)" and so on) with unlinked image and title and a bound price. No post type is made public
  - **Block patterns** in an "HK Funeral Suite" category: a product grid and Query Loop cards per enabled product type
  - Filters: `hk_fs_poa_label`, `hk_fs_product_grid_uncategorised_label`, `hk_fs_product_grid_excerpt_length`, `hk_fs_enable_block_bindings`, `hk_fs_enable_query_loop_support`
  - The four existing shortcodes are unchanged
- **Generic `[hk_content]` shortcode** renders any HK CPT's freeform content (casket, urn, monument, keepsake, package, staff) with the meta block stripped — for page builders that otherwise leak block markup. `[hk_team_member_content]` is retained as a back-compat alias
- **Settings link** on Plugins screen (next to Deactivate)
- **Sortable columns** for price, order, position, and qualification in admin lists
- **Shortcode copy button** in package admin columns

### Changed
- **Requires** WordPress 6.6+ and PHP 8.1+ (previously WP 5.8+ / PHP 7.4+)
- **Simplified** capabilities: suite post types use the standard post capabilities and the settings screen needs `manage_options`. The 1.x `funeral_staff` and `funeral_manager` roles are kept, so their users keep working
- **Modernised** GitHub updater: private constructor, constants, debug logging, better error handling
- **The updater offers the newest release this site can run** (2.0.0-rc.7, as in 1.4.25). It reads the list of releases, not GitHub's "latest" release, skips drafts and prereleases, and walks down from the newest one that is newer than the installed version, reading more pages of the list (up to 5 of 20) while nothing on the pages read so far can be offered. A release is offered only if it has the plugin zip named for its tag (`hk-funeral-suite-<tag>.zip`) and the site meets its requirements: the release's own "Requires PHP" and "Requires at least", and never less than PHP 8.1 and WordPress 6.6 for any 2.x release, even when its header can't be read. A new major version must have its header read, name both, and the site must meet them. Each tag's requirements are read once and kept in the `hk_fs_github_requirements` option (tags don't change); a failed read is tried again after an hour, and at most 4 headers are read per request. When nothing is offered, the Plugins screen shows a short note naming what the newer version needs, and "View details" shows the installed version
  - Before an update of this plugin replaces anything, the downloaded package's own header is checked against this site (never less than PHP 8.1 and WordPress 6.6 for a 2.x package). If the site falls short the update stops with a plain message, and the installed version stays in place and active. The package's folder is renamed to `hk-funeral-suite` at the same point if it has another name. This runs on every update, background and WP-CLI included, as does a check that drops this plugin's update from the update list whenever the list is read if the site no longer meets it
  - When the lookup can't finish (GitHub can't be reached, a later page of the list fails, or the header reads for the check run out), the update on offer stays only if its own header was read (meeting the 2.x floor alone isn't enough), it was offered in the last 7 days, and the site still meets it. Nothing is reported as "no update" until a lookup finishes. "View details" shows exactly what the update list offers, and the installed version when nothing is on offer
  - A site under a release's known floor never spends a header read on that release, and releases never read come before failed reads being retried
  - After an update, the updater only acts on this plugin's own update and returns WordPress's install status unchanged. Before, it answered every plugin and theme update with its install details instead of the status, and its move onto the same folder failed quietly
  - Known limitations, left as they are for now: updates are only looked for in wp-admin requests (the update check isn't loaded in cron or WP-CLI, so `wp plugin update` doesn't see GitHub releases; the install checks above do run there), and on multisite each site keeps its own release cache and requirements
- **Release workflow**: releases 2.x tags (`v2.x.y`, optionally `-rc.N`) only, and refuses any other tag. It stops before building if the plugin header `Version` or `HK_FS_VERSION` doesn't match the tag (`bin/check-version.sh`, which can be run before tagging). 2.x releases are never marked as GitHub's "latest" release: sites on 1.4.24 or earlier update from "latest" without checking requirements, so "latest" stays on 1.x and those sites take 1.4.25 first
- **Improved** admin menu ordering — all CPTs now group together below Posts regardless of enable/disable state
- **Improved** the Image column on suite lists. Team photos fill a portrait frame held to the top, so heads aren't cut off, and caskets, urns and other products show whole on a white tile. The list loads the medium size, not the original upload
- **Funeral Staff see notices only.** A user whose only funeral role is Funeral Staff no longer sees Posts, the suite post types (team members, pricing packages, caskets, urns, monuments, keepsakes) or Relevanssi in the sidebar, nor those types in the admin bar's New menu: they add and remove notices and change their own password. Funeral Managers, Website Owners, Editors and Administrators keep everything. Cosmetic like the Tools and Presto Player hiding: the screens still open by URL. Filters `hk_fs_funeral_staff_hidden_types`, `hk_fs_funeral_staff_hidden_menus` and `hk_fs_full_menu_roles` (2.0.0-rc.6)
- **Added** Posts sits below Pages in the Website Owner menu built by the Weave Dashboard plugin, as funeral sites rarely blog. `hk_fs_posts_below_pages` switches it off
- **Improved** uninstall cleanup — all options, transients, and compatibility settings properly removed
- **Updated** settings page with tabbed interface: General, Compatibility, About
- **The editor lock is read-only through `/wp/v2/settings`.** `hk_fs_catalogue_managed_types` is still readable there, but marked `readonly` and any write is ignored, so a site admin can't unlock catalogue-managed types from the browser. Set it with WP-CLI or `update_option()` when provisioning
- **Uninstall removes the catalogue options**: the editor lock, the option fallback for the secret, and any other `hk_fs_catalogue_*` option or transient. Synced posts, their master IDs and media are left alone
- **Uninstall on a multisite network cleans every site**, not only the main one (2.0.0-rc.7)

### Removed
- **Google Sheets price sync** (2.0.0-rc.7). No site syncs prices from a sheet any more. Where its "managed by Google Sheets" switch was still on, all it did was lock the price fields in the editor, so staff couldn't change a price. The Integration settings tab, the switches, the locked price field and its notice, and the cloud icon in the Price column are gone, and package, casket, urn, monument and keepsake prices save from the editor as normal. The first admin page load after the update deletes the five `hk_fs_{type}_price_google_sheets` options (and the plural names 1.4.x also registered), once, gated on the new `hk_fs_upgrade_version` option, which is only recorded once the options are confirmed gone. Prices still save through the REST API for any type registered with the plugin; the sync's REST shim that copied `meta` into `meta_input` is gone, as WordPress saves registered meta itself

### Fixed
- **Catalogue sync: a category that couldn't be written was reported as success** (2.0.0-rc.8). A term that can't be created or renamed, or a failure assigning or removing the product's category, now makes that product an error in the `/sync` result, with a readable message (`category_insert_failed`, `category_rename_failed`, `category_stamp_failed`, `category_assign_failed` or `category_clear_failed`), so the publish reports the location as partial and can be retried. The product's other data and images are still saved. WordPress doesn't always report a failed write, so the product's terms, a renamed term's stored name and a term's catalogue link are read back, the name and link straight from the database. Renaming a legacy shared term splits it under a new ID, which is then the one stamped and assigned; a term whose catalogue link didn't save is never given to the product, as a later publish would fall back to matching it by name. A product that fails part-way still has its page caches purged
- Catalogue sync: re-adding a product to a range republishes its drafted post instead of creating a duplicate, even when another plugin narrows post statuses during REST requests.
- **Catalogue sync: names containing `&` were rewritten on every publish.** The sync runs as user 0, so kses stores `Harper & Lowe` as `Harper &amp; Lowe`. Titles, content and category names are now compared the way WordPress stores them, so a replay reports `unchanged` with no post update, revision or purge. `GET /state` returns decoded titles and term names
- **Catalogue sync: image failures were invisible.** They are now counted in `counts.image_errors` and flagged per product. An image error never fails the product's data
- **Catalogue sync: HTML descriptions were split into broken paragraphs** (`<p><ul></p>`). Descriptions with block-level HTML (lists, headings, tables and their rows, `details`, `article`, `section`, `header`, `footer`, `nav`, `aside`, `figure`, `pre`, `hr` and the like) now go into one Custom HTML block (loose text lines still get paragraphs); plain multi-line text keeps one paragraph block per line
- **Catalogue sync: categories could gain near-duplicates.** Adoption now matches an existing unstamped site term by name ignoring case, or by slug, before creating one. A term already stamped with a master category ID is only ever matched by that ID, so two master categories whose names differ only in case or punctuation ("Solid Wood" and "Solid-Wood") each keep their own term, and replays stay unchanged
- **Saving a suite post purges the page cache again**, as 1.x did. v2 only purged on REST meta updates, so title, content, status and featured image edits were missed. Still one purge per request, however many posts a sync saves
- **The update no longer removes the 1.x `funeral_staff` and `funeral_manager` roles.** The 2.0.0 cleanup deleted both, which left users whose only role was one of them with no access at all, and took away the capabilities other plugins grant to those roles (a funeral notices plugin, for example). 2.x now keeps both roles and their users as they are and never takes a capability off them. It tops each role up with any capability from its 1.4.23 definition that it lacks, and nothing more: no `unfiltered_html`, no page capabilities. Holders of the 1.x `manage_funeral_content` capability (both roles) can still edit and delete every suite post, as in 1.x, through a `map_meta_cap` rule limited to the suite post types, so a staff-only user does not need `edit_others_posts` or `edit_published_posts`, which would also open every blog post. The catalogue editor lock still wins. On a site where the 2.0.0 cleanup already ran, both roles are re-created with their 1.4.23 capabilities so their users get access back, and administrator gets back `manage_funeral_content` and `manage_funeral_settings`. Runs once on the first admin page load, gated on the `hk_fs_legacy_roles_version` option; changes are logged when `WP_DEBUG` is on
- **Fatal error after every save of a suite post type on Beaver Builder sites, and a cache purge that never ran.** The shutdown purge in `inc/hooks.php` called `FLBuilderModel::delete_asset_cache_for_post()`, which Beaver Builder does not have, and `wcph_purge()`, which Weave Cache Purge Helper does not have. Now `delete_all_asset_cache( $pid )` and `wcph_direct_purge()`. Same fix as 1.4.21 on the 1.x line
- WP All Import block importer no longer escapes pre-formatted content. Content that is already block markup is kept intact, and plain text is wrapped with `wp_kses_post()` instead of `esc_html()`, so migrated descriptions stop rendering as literal `<!-- wp:paragraph -->` text
- Price data now saves correctly via block `useEntityProp` instead of conflicting sidebar meta boxes
- Team admin columns date position now appears after taxonomies
- Proper output escaping on price column formatting

### Included from 1.4.18 to 1.4.24
Every 1.4.x fix released after 1.4.17 is in 2.0.0. Each release keeps its own entry further down.
- **1.4.18** The `[hk_content]` shortcode, with `[hk_team_member_content]` kept as an alias (see Added)
- **1.4.19** The GitHub updater stays quiet under `WP_DEBUG`. In 2.0.0 every updater log line is opt-in via the `WEAVE_UPDATER_DEBUG` constant, not just the version line
- **1.4.20** The WP All Import block importer keeps pre-formatted block markup intact (see Fixed)
- **1.4.21** The Beaver Builder fatal after saving a suite post, and the page cache purge that never ran (see Fixed). The admin output escaping is covered by the rewrite: the settings page is React, and the admin output left in `inc/` is escaped for its context
- **1.4.22** Withdrawn, so there is nothing to carry over
- **1.4.23** The Pricing Packages admin list shows package names again. 2.0.0 never had the jQuery hack that caused it: packages rename their title column through the `manage_{cpt}_posts_columns` filter, like every other CPT
- **1.4.24** Funeral Staff and Funeral Manager users don't see Tools or Presto Player in the sidebar. In 2.0.0 it lives in `inc/admin-menu.php` (`tidy_staff_menu()`), with the same `hk_fs_staff_hidden_menus` filter

## [1.4.24] - 2026-11-25

### Changed
- Funeral Staff and Funeral Manager users no longer see Tools or Presto Player in the admin sidebar. Both menus need capabilities staff keep for notices (edit_posts, publish_posts), so the menus are hidden rather than the capabilities removed. Administrators are unaffected. Sites can change the list with the `hk_fs_staff_hidden_menus` filter.

## [1.4.23] - 2026-09-22

### Fixed
- Pricing Packages admin list no longer shows the word "Name" in place of every package name. A jQuery hack rewrote the contents of everything matching `th.column-title`. On sites running Admin Columns Pro that selector also matches each row's primary cell, because ACP renders it as a `th` rather than core's `td`, so all six package names were replaced with a dead link. The hack is gone and packages now rename their title column through the same `manage_{cpt}_posts_columns` filter used by every other CPT.

## [1.4.22] - 2026-09-22 [WITHDRAWN]

Tagged from a commit that predated the 1.4.21 fatal-error fix, so it reintroduced the
critical error screen after saving a suite post on Beaver Builder sites. Do not install.
Superseded by 1.4.23, which carries the same Pricing Packages fix on top of 1.4.21.

## [1.4.21] - 2026-09-18

### Fixed
- **Fatal error after every save of a package, casket, urn or other suite post type on Beaver Builder sites.** The shared cache purge called `FLBuilderModel::delete_asset_cache_for_post()`, which Beaver Builder does not have (2.11.1 checked). The post saved, then the request died on shutdown, so editors saw the critical error screen instead of the edit screen. Found on a production site, 14 times on 18 Sep 2026. It now calls `delete_all_asset_cache( $post_id )`, behind a `method_exists()` check.
- **The follow-up page cache purge never ran.** It called `wcph_purge()`, but Weave Cache Purge Helper's function is `wcph_direct_purge()`, so a price change could sit behind a cached page until it expired. Fixed in the shared purge and in the REST meta fallback.

### Security
- Every value printed by the admin screens (post type slugs in ids and inline CSS, field labels and types, admin links, the settings section titles, the thumbnail column) is escaped for its context, and translated admin strings print through `esc_html_e()`. The capability redirect uses `wp_safe_redirect()`. No change to what renders.

## [1.4.20] - 2026-06-18
- **Fixed** WP All Import block importer no longer escapes pre-formatted content. Content that is already block markup is kept intact, and plain text is wrapped with `wp_kses_post()` instead of `esc_html()` — so migrated descriptions stop rendering as literal `<!-- wp:paragraph -->` text on the front end

## [1.4.19] - 2026-06-18
- **Fixed** GitHub updater no longer writes its per-request "Current version / Latest version" line to the PHP error log under `WP_DEBUG`. The line is now opt-in via the `WEAVE_UPDATER_DEBUG` constant, stopping a harmless debug line being recorded as an Nginx `[error]` flood on client sites. Genuine API-failure logs are unchanged

## [1.4.18] - 2026-06-18
- **Added** New `[hk_content]` shortcode renders any HK CPT's freeform content (casket, urn, monument, keepsake, package, staff) with the meta block stripped — for page builders that otherwise leak Gutenberg block markup
- **Improved** Generalises `[hk_team_member_content]`, which is retained as a back-compat alias so existing staff layouts keep working

## [1.4.17] - 2025-12-05
- **Added** New `[hk_team_member_content]` shortcode to render paragraph blocks and other content blocks from team member posts
- **Fixed** Team member biography content can now be displayed in Beaver Builder and classic themes using the new shortcode
- **Improved** Shortcode filters out the team-member block and renders only the content blocks (paragraphs, headings, etc.)

## [1.4.16]  
- **CRITICAL FIX** Resolved double save_post issue where imported price data was being overwritten by empty block attributes
- **Fixed** Save handlers now preserve existing meta data when block attributes are empty (preventing import data loss)
- **Fixed** All Import Pro workflow now correctly maintains price data through the entire import → block insertion process

## [1.4.15] 
- **CRITICAL FIX** Modified save handlers for all product CPTs to preserve imported meta data when blocks haven't been added yet
- **Fixed** Price data now properly saves during All Import Pro imports by preventing save handlers from overwriting imported data
- **Fixed** Import workflow now correctly handles the timing between CSV import and block insertion

## [1.4.14] 
- **CRITICAL FIX** Removed restrictive auth_callback that was preventing All Import Pro from saving price meta fields
- **Fixed** CSV imports now properly save price data to database during import process
- **Fixed** Meta field registration no longer blocks legitimate import tools from updating pricing data

## [1.4.13] 
- **Fixed** Imported data not appearing in blocks - improved data loading timing and conditions
- **Fixed** Block data loading now properly handles empty strings and default values
- **Fixed** Script registration timing issues that prevented imported data from appearing
- **Added** Debug logging to help troubleshoot import data loading issues
- **Improved** All product blocks now consistently load imported data into block attributes

## [1.4.11] - 2025-10-22
- **Fixed** All Import Pro integration issues with CPT imports
- **Fixed** Imported content now structured correctly with required blocks first, then content as paragraphs
- **Fixed** Block data loading for imported posts - prices, categories, and images now sync properly  
- **Fixed** Featured images from imports now appear correctly in block image sections
- **Added** Missing useEffect hooks in all product blocks to load meta data into block attributes
- **Improved** Import process ensures proper block-first content structure for all CPTs

## [1.4.10] - 2025-07-25
- **Fixed** Removed debug admin notices that were breaking AJAX requests and causing "Publishing Failed. The response is not a valid JSON response" errors
- **Fixed** Eliminated error page CSS injection that was making admin pages look terrible  
- **Added** Core HTML block (`core/html`) support to all funeral CPTs for enhanced content flexibility

## [1.4.9] - 2025-06-24
- **Fixed** Critical Google Sheets integration issue preventing REST API meta field updates
- **Fixed** Block save handlers conflicting with REST API requests during Google Sheets sync
- **Fixed** Traditional meta box save handlers interfering with REST API meta processing

## [1.4.7] - 2025-04-22
- **Added** new `[hk_custom_field]` shortcode for reliable custom field display in Page Builders, including examples.
- **Changed** default for `[hk_formatted_price]` shortcode to show 0 decimal places (use decimals="2" to display cents)

## [1.4.6] - 2025-04-18 - Keepsakes
- **Added** Support for the Keepsakes CPT in the Block Editor
- **Added** Core button blocks (`core/button` and `core/buttons`) to all CPTs
- **Fixed** issue with slow post saving due to inefficient cache purging. Overall NGINX page cache improvements
- **Fixed** duplicate code in pricing package block save handler

## [1.4.5] - 2025-04-09
- **Added** `decimals="0"` parameter to shortcodes in the package admin column

## [1.4.4] - 2025-04-09
- **Added** Shortcode added to the pricing packages admin for easier content embedding
- **Fixed** useEffect hook issues in Gutenberg blocks to properly sync metadata
- **Fixed** Google Sheets integration edge cases in price management system

## [1.4.1] - 2025-04-08
- **Added** Enhanced cache clearing for REST API meta updates
- **Improved** Compatibility with external data sources and page builders

## [1.4.0] - 2025-04-07
- **Added** Keepsakes custom post type for showcasing keepsakes
- **Added** Custom meta fields for keepsakes including product code, metal type, and stones
- **Added** Keepsake block with specialized fields for easy content management
- **Added** Cache clearing for REST API meta updates to improve compatibility with page builders
- **Improved** REST API support for keepsake meta fields

## [1.3.0] - 2025-03-23
- **Added** Monuments custom post type for showcasing monuments and headstones
- **Added** Moved to shared CPT registration code for simplicity and easier extra CPTs
- **Added** Custom user roles for Funeral Staff and Funeral Manager for permissions and management
- **Improved** Centralised product registration with hooks for plugin extensibility

## [1.2.4] - 2025-03-15
- **Added** Support for hiding SEOPress metaboxes on CPTs and UI cleanup

## [1.2.3] - 2025-03-14
- **Added** Theme & Plugin UI optimisation settings to remove unnecessary meta boxes from funeral content types
- **Added** Support for cleaning up UI elements from GeneratePress, Page Builder Framework and Happy Files
- **Renamed** Admin classes for better consistency in the codebase

## [1.2.0] - 2025-03-13
- **Added** block protection to prevent accidental deletion of required data fields in all custom post types
- **Fixed** synchronization between block editor and meta fields for intro paragraphs
- **Removed** redundant intro meta box from editor screen
- **Added** SEO column management to hide SEO columns when CPTs are set to non-public
- Centralised featured image column handling across all custom post types
- Renamed "Title" column to "Name" in admin lists for better clarity

## [1.1.7] - 2025-03-12
- **Performance:** Added autosave and revision checks to prevent unnecessary processing for cpt updates

## [1.1.6] - 2025-03-12
- minor bug fixes

## [1.1.4] - 2025-03-09
### Added
- **New shortcode** `[hk_formatted_price]` for outputting formatted prices with:
  - Custom currency symbols
  - Prefix and suffix support
  - Adjustable decimal precision
  - Graceful fallback for non-numeric values (e.g., "P.O.A.")
  - Compatible with Page Builders / Beaver Builder
  - More info see [Shortcode Usage Examples](shortcode-usage.md)
- **Admin UI Enhancements**:
  - Updated CPT visibility settings to clarify purpose and improve control
- **Code Structure Improvements**:
  - Moved shortcodes into a separate class (`class-shortcodes.php`) for better modularity
  - Consolidated CPT admin modifications into `class-post-mods.php`
  - Updated documentation and usage examples

### Fixed
- Ensured settings changes properly flush rewrite rules

## [1.1.0] - 2025-03-06
### Added
- Google Sheets integration for pricing management
  - Added settings UI for enabling Google Sheets integration for packages, caskets, and urns
  - Implemented visual indicators for Google Sheets managed pricing in the admin
  - Added cloud icon indicators in admin columns for externally managed prices
  - Added admin notices to clearly show when prices are managed externally
- Enhanced UI for settings page
- Allowed additional core blocks in funeral content types
  - Users can now add headings and lists to all custom post types
  - Maintained structured content approach while adding flexibility

### Changed
- Modified block templates to allow specific additional block types
- Updated CPT meta boxes to handle externally managed prices
- Improved REST API support for external content updates
- Enhanced caching system to ensure pricing updates appear immediately
- Updated admin interfaces for better clarity and usability

### Fixed
- Fixed potential cache conflicts when updating content

## [1.0.2] - 2025-03-04
### Added
- New visibility settings for each CPT to control whether they have public-facing pages
- Admin setting page with checkboxes to enable/disable public visibility for each content type
- Filter hooks to allow themes to override CPT visibility settings

### Fixed
- Real-time updates for meta fields in Casket and Urn block editors
- Fixed syntax error in packages.php

## [1.0.1] - 2025-03-01
- **Added:** Default Blocks Importer functionality to automatically add necessary blocks to imported posts via WP All Import Pro
- **Added:** Default blocks are now properly added to posts created via REST API
- **Added:** GitHub Updates integration for seamless plugin updates directly through WordPress admin
- **Fixed:** Template locking issues to ensure proper block rendering while still allowing block additions


## [1.0.0] - 2025-01-15
- Four custom post types: Staff, Caskets, Urns, and Pricing Packages
- Custom taxonomies for categorisation
- Specialised Gutenberg blocks for each post type
- Settings page for enabling/disabling features
- Custom capabilities for admin control
