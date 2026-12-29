# AGENTS.md — Zero Spam for WordPress

Instructions for coding agents (Claude Code and any other agent) and a
quick reference for humans. `CLAUDE.md` imports this file. Keep it current:
when a convention, tool or process in this repository changes, change it here
in the same PR.

## 1. What this is

- The free **Zero Spam for WordPress** plugin, published on WordPress.org as
  [`zero-spam`](https://wordpress.org/plugins/zero-spam/). GPL-2.0-or-later.
- Blocks spam and malicious submissions on comments, registration, login and
  the forms of integrated plugins, with optional IP reputation from the
  [Zero Spam](https://www.zerospam.org) service, Stop Forum Spam and Project
  Honeypot, geolocation providers, and IP / location block lists.
- **Targets:** PHP 8.2+, WordPress 6.9+ (see `Requires at least` and
  `Tested up to` in `readme.txt`). Text domain `zero-spam`. Plugin slug and
  directory `zero-spam`; main file `wordpress-zero-spam.php`.
- **Not in this repo:** the zerospam.org website (`Highfivery/zerospam`) and
  the service plugin that answers the API (`Highfivery/zero-spam-store`).
  Do not change them from here. The client code that talks to the service is
  `modules/class-zerospam.php` (`v6/report/`, `v2/get-license`, `v3/query`).
- Many users are not technical. Admin UI must be visual and understandable
  without reading docs, with detail available for technical users.

## 2. Repository map

| Path | Purpose |
|---|---|
| `wordpress-zero-spam.php` | Bootstrap: constants, PHP/WP version gates, loads `includes/class-plugin.php`, activation hook: stores the activation time, saves the activating administrator's IP (`Admin_Safe_IPs`) and flags first-run setup on a fresh install activated on its own (`Core\Admin\Onboarding::on_activation()`); a bulk activation gets the recommended settings instead, and a network activation the recommended switches as unlocked network defaults, both applied on the next page load by one request at a time (`Onboarding::apply_recommended()`, `init` 20), and only where no Zero Spam setting is stored (for a network: on the network or any of its sites). Enhanced Protection and Project Honeypot are left to the owner. |
| `includes/class-plugin.php` | `Plugin::instance()` runs at include time: registers the autoloader, instantiates every module, registers REST routes. |
| `includes/class-autoloader.php` | Custom SPL autoloader for `ZeroSpam\`: lowercases the class name, strips underscores, prefixes `class-`. `ZeroSpam\Modules\Zero_Spam` → `modules/class-zerospam.php`. New classes must follow this file-naming rule or they will not load. |
| `core/` | `Access` (block checks on `template_redirect`, `login_init`, XML-RPC; rescue mode), `Settings` (registry built from the `zerospam_settings` filter), `Utilities`, `User::get_ip()` and `User::source()` (how the address was found; `restored` = the server already puts the visitor's address in REMOTE_ADDR, as Hostinger does; it never chooses an address), `Rescue_Link` (emailed rescue link), `core/front/` (`Front\Block_Page`: the blocked, rescue, expired-link, comment-blocked and comment-held pages, sent through `wp_die()` with its own document, inlined `assets/dist/blocked.css`, no JavaScript), `Settings_Schema` (also `sanitize_settings_option()`: every writer of `zero-spam-settings` gets `blocked_email_domains` moved to its own option and `trusted_proxies` validated), `Deprecated_Hooks` (the 5.x screens' hooks: a `_deprecated_hook()` notice when one is used, removed in 7.0), `core/admin/` (`Admin`: the Plugins screen links and the license error notice; `Legacy_Redirects`: the 5.x screens' addresses 302 to the 6.0 pages, arguments mapped, on `admin_menu` and `network_admin_menu`, and the 5.x `zerospam-action` links autoconfigure and the two notice dismissals until 7.0; `Notices`: the one dismissal store of the admin notices (`shared-ip`, `safe-ip`, `setup`; option `zerospam_dismissed_notices`, REST `POST ui/notices/{id}/dismiss`); `Shared_IP_Warning`: the shared-IP notice on the 6.0 areas but the Overview; `Setup_Notice`: says the checks are off where nobody set Zero Spam up (`Onboarding::needs_setup()`, `network_needs_setup()`) and turns the recommended ones on only when its button is pressed; `Dashboard_Widget`, the 6.0 site and network dashboard widgets rendered in PHP from `includes/templates/dashboard-widget.php` with a server-drawn `Sparkline`; `Icons::svg()` prints one symbol of `assets/dist/sprite.svg` as inline SVG for PHP-rendered screens; and `Admin_App`: the admin's menu, pages, shell and assets, with `view_for()` choosing first-run setup over the Overview while it is pending; `Documentation`: the guides in `includes/templates/docs/` plus `zerospam_documentation_sections`, reshaped for Help and passed through `wp_kses_post()` last; `Onboarding`: the site flags `zerospam_onboarding` (pending setup, with each administrator's step per site in `zerospam_onboarding_steps`) and `zerospam_whats_new` (migration `v6_whats_new`), `is_configured()`, and `settings_saved()`, which every settings writer calls (Settings_Resolver, `Utilities::update_setting()`, `Settings::auto_configure()`, network apply and templates) to mark the site configured and end a pending setup unless the request carries the setup's `X-ZeroSpam-Setup` header). |
| `core/admin/class-adminapp.php`, `includes/templates/admin-app-shell.php` | The admin (since 6.0, always on; the 5.x screens are gone and redirect here, `Legacy_Redirects`): top-level "Zero Spam" menu at position 26 (below Comments) with six `manage_options` pages (`zero-spam`, `zero-spam-activity`, `-rules`, `-protection`, `-settings`, `-help`) and the network page `zero-spam-network` (`manage_network_options`). Each page prints the shell (icon sprite, `#zerospam-app.zs-app[data-area]` with a skeleton and a `<noscript>` message), enqueues only its own area's entry point `assets/dist/admin-{area}.js`/`.css` (handle `Admin_App::handle( $area )` = `zerospam-admin-{area}`; the network page's area is `network`) with that entry's `.asset.php` dependencies and version (`Admin_App::asset_file( $area )`), `wp_set_script_translations()` for that handle and the fonts, and preloads its first REST responses (`Admin_App::SHELL_PRELOADS`, `OVERVIEW_PRELOADS`, the news) through `rest_preload_api_request` and `createPreloadingMiddleware`, so the Overview makes no request of its own on load; the Activity page preloads `Admin_App::activity_preloads()` (the heading count, then the log's first page and facets, or with `&tab=reports` the 30-day series and breakdown, plus an `&item=` entry), and those paths must stay identical to `activity/query.js` and `reports-data.js` (the middleware matches query arguments in any order, so only the set matters). The Protection page adds `Admin_App::PROTECTION_PRELOADS` (`settings/schema`; the shell already has `license` and `protection/modules`). The network page preloads `ui/prefs` and `Admin_App::network_preloads( $tab )` (network data only, never a site's license, modules or statistics); its bootstrap carries `network.sites`. The theme and motion attributes come from `Utilities::display_prefs()` (the one place that resolves `ui/prefs`: "auto" follows the device on the plugin's screens and renders light elsewhere). `Admin_App::current_area()` says which area the request shows (from the page slug, not the translated screen ID). |
| `includes/class-db.php` | Table definitions, `dbDelta` upgrades keyed on `zerospam_db_version`, `DB::log()`, `DB::query()`, `DB::blocked()`. |
| `includes/class-migrations.php` | Run-once migrations tracked in `zerospam_completed_migrations`. Add one here for any data/option shape change. |
| `includes/class-networksettings*.php`, `includes/admin/`, `includes/cli/`, `includes/rest/` | Multisite network settings, templates, stats, audit, notifications, REST controllers (`zero-spam/v1`), WP-CLI (`wp zerospam …`). |
| `includes/templates/` | Plain PHP admin templates; `front/` holds the copy of the Block_Page pages (`blocked`, `rescue-sent`, `rescue-confirm`, `rescue-expired`, `form-error`, `comment-blocked`, `comment-held`, overridable with the `zerospam_block_page_template` filter) and `front/parts/rescue-form.php`. Escape everything on output. |
| `includes/class-email.php` | `Includes\Email`: the one email template (HTML tables ≤ 600px, inline styles, the mark as coloured cells, no images) with a plain-text AltBody added by a one-shot `phpmailer_init` callback. The rescue link, API usage alerts and network notifications send through it; messages are data (`heading`, `blocks`), never markup. |
| `modules/` | One directory or file per detection technique or integrated plugin. Third-party modules are only instantiated when that plugin is active (`includes/class-plugin.php`). |
| `assets/` | Flag images (`img/flags/`, the 6.0 screens' `boot.urls.flags`), the mark and menu icon, `blacklist.txt`, `disposable-email-domains.txt`, the fonts and the build (`src/`, `dist/`, next rows). The 5.x CSS, JavaScript, SCSS, vendored Chart.js and jVectorMap and section icons were removed in 6.0. Enqueue a plain file of the plugin's own with `Utilities::asset_version( 'assets/…' )` as the version (file time with `SCRIPT_DEBUG`, else `ZEROSPAM_VERSION`). |
| `assets/src/`, `assets/dist/`, `webpack.config.js` | 6.0 admin front end, built with `@wordpress/scripts` (section 5, Front-end build). Sources in `assets/src/` (never shipped): entries `admin/{area}/index.js` (one per admin page: `overview`, `activity`, `rules`, `protection`, `settings`, `help`, `network`, built to `admin-{area}.*`), `widget-refresh/index.js` (the dashboard widget's Refresh: plain JS, no WordPress dependencies; `model.js` mirrors the PHP sparkline and figures, and both are tested with the same values) and `blocked/index.css` (CSS only); the admin app in `admin/` (each `{area}/index.js` calls `mount()` from `app/mount.js`, which renders `App` from `app/app.js` on `#zerospam-app` with that area's view inside an `AreaView` (the shell) and imports `styles/index.css`; an area's code is only imported by its own entry, and `overview/index.js` shows first-run setup instead of the Overview while it is pending; `app/` the shell, the in-app sidebar and its lower block, the top bar and level chip, the Compare levels drawer, the mark controller and the primitives in `app/primitives/` (Button, Badge, Chip, Switch, Tile, Drawer, toasts with Undo, live regions, unsaved-changes bar); `data/` the REST client and bootstrap (`api.js`, paths exactly as preloaded; `useResource()` keeps only the newest request's answer, and `reload()` always loads the current path), formatting, `?tab=` routing with the History API, theme resolution, and the live feed's scheduler (`poll.js`, `use-live-feed.js`); `overview/` the Overview and its pure chart mapper; `activity/` the Activity area: `query.js` (the log's view ⇄ REST paths and the address, the paths Admin_App preloads), `reports-data.js`, `details-data.js` and `undo.js` (pure, unit tested), `log.js` (filters, bulk bar, table from 1,200px and cards below, pages, the "N new" bar), `details.js` (the details drawer), `reports.js` and `column-chart.js` (keyboard-readable charts with a table); `app/block-form.js` (with `block-data.js`) is the shared Block IP / Edit block drawer; `settings/` the Settings area (tabs and cards in `cards.js`, its own logic in `models.js`); `app/fields/` the generic settings field renderer every area uses for schema settings (`Field`, `SecretField`, `useSettings()`, the PATCH and error model, `fields.css`); `app/system-report.js` the system report; `app/copy.js` every Copy button (`useCopy()`: the Clipboard API, then a hidden textarea with `execCommand( 'copy' )` for admins on plain `http://`, then the text shown in a labelled field, selected and focused; render its `fallback` next to the button); `help/` Help (guides from `ui/help/docs` — the one server-sanitised `dangerouslySetInnerHTML`, guarded by `help/test/inner-html.test.js` — news, support, follow, the member card, developer lists); `onboarding/` first-run setup (`stepper.js` pure state machine, `build-mark.js`); `whats-new/` the Overview tile and drawer for upgraded sites; `network/` the network page (see its row below)), React through `@wordpress/element` with the plugin's own components (no `@wordpress/components`); shared styles in `admin/styles/` (`primitives.css`, `shell.css`, `overview.css`, `areas.css` for the app, every selector under a `zs-` class; `tokens.css` design tokens scoped to `.zs-app` and `.zs-widget` with light, `data-zs-theme="dark"` and `"auto"`, plus `.zs-dark-block` for the hero and Enhanced Protection block; `base.css` reset, typography and reduced motion for `.zs-app`, `.zs-blocked`, `.zs-widget`; `logo.css` mark animation); `blocked/tokens.css` (the blocked pages' own minimal token subset, because `blocked.css` is inlined) and `blocked/page.css` (the pages' own reset and styles; it does not import `base.css`, to stay inside the 8 KB raw budget); `admin/icons/sprite.svg` (marks `zs-mark`, `zs-mark-flat`, `zs-mark-mono` and `zs-i-*` UI icons; no ids inside symbols, bricks are `.zs-b[data-i]`); Vitest tests in `**/test/*.test.js`. Output in `assets/dist/` (committed and shipped): `{entry}.js`, `{entry}.css`, `{entry}-rtl.css`, `{entry}.asset.php` (dependencies and version for enqueueing) and `sprite.svg`. Never edit `assets/dist/` by hand. |
| `assets/fonts/` | Self-hosted Plus Jakarta Sans and JetBrains Mono (variable woff2, Latin and Latin Extended), `fonts.css` (`@font-face`, shipped as is) and each family's `OFL.txt`. Sources, versions and checksums in `assets/fonts/FONTS.md`. |
| `assets/src/admin/protection/`, `assets/src/admin/styles/protection.css` | The 6.0 Protection area (`?tab=` `detection`, `integrations`, `intelligence`; `?card=` opens a card): `protection.js` (heading, "Test my protection", tabs with unsaved counts, the unsaved-changes bar), `cards.js` (pure: one card per settings section of a tab from `settings/schema` + `protection/modules`, built-in looks, `visible` vs Fine-tune settings, status badges, detection lines; third-party sections get the same cards), `card.js`, `self-test.js` + `self-test-model.js` (the self-test state machine), `license.js` + `license-model.js` (Compare levels, the key form, the license panel; no prices or quotas). It renders settings with the shared renderer in `assets/src/admin/app/fields/` (next row). Browser tests: `tests/e2e/specs/protection.spec.ts` and the `v6-protection-*` screens. |
| `assets/src/admin/app/fields/` | The generic settings field renderer, shared by Protection and Settings: `fields.js` (one row per schema entry for every type; secrets write-only, and read-only when they come from wp-config.php, a lock or the network; a number's unit from the schema `suffix`; a row title that repeats its card's title kept for screen readers only via `cardTitle`; a focused date field scrolls clear of the top bar), `settings-model.js` (pure: controls, dirty tracking, the `PATCH /settings` body, Undo, error mapping), `use-settings.js` (drafts and saving), `rich-text.js` (descriptions and help from an allowlist, never innerHTML), `fields.css` (rows, cards, tabs, "On this page" (not sticky), disclosures; scoped to `.zs-protection`, `.zs-settings` and `.zs-network`), tests and fixture in `test/`. `Field` takes an `aside` (shown under the control; the network page's site count and lock switch) and shows an empty network default as "Using the network default: (none)". |
| `assets/src/admin/settings/`, `assets/src/admin/styles/settings.css` | The 6.0 Settings area (`?tab=` `general`, `data`, `api`, `advanced`, `debug`, `io`; `?section=` a card or setting key opens its tab and card): `settings.js` (heading, tabs with unsaved counts, cards, the unsaved-changes bar with per-setting errors), `cards.js` (pure: the cards of each tab by setting key, settings of the area no card lists shown on their group's tab), `models.js` (pure: the quota period, live display preferences, import results and the export file name), `parts.js` (display preferences, rescue mode, no-lockout addresses, alert tests, the next quota reset, the system report), `io.js` (import/export and the error log). `Admin_App::settings_preloads()` preloads the schema plus the opening tab's data (`rules/no-lockout` on Advanced, `settings/error-log` on Import & errors); a `?section=` setting key maps to its tab through its schema group (`Admin_App::settings_tab_of()`). Browser tests: `tests/e2e/specs/settings-v6.spec.ts` and the `v6-settings-*` screens; focus checks shared with Protection in `tests/e2e/support/focus.ts`. |
| `assets/src/admin/rules/`, `assets/src/admin/data/validate.js` | The 6.0 Rules area (`?tab=` `ips`, `locations`, `allowlist`, `email`, `words`, `no-lockout`): `rules.js` (heading, tabs with counts from the bootstrap's `rules.counts` = `Rules_Controller::counts()`, and the one unsaved-changes bar for every list), `blocks.js` (Blocked IPs and locations: table from 1,440px (`query.js` `TABLE_MIN_WIDTH`, wider than Activity's 1,200px: the table holds five fixed columns) and only while it fits its space, cards otherwise (`use-table-fit.js`: a `ResizeObserver` on the list and measures before paint; on an overflow of more than 1px, for example in a longer language or after a new row, it keeps the width the table needed and tries it again only 20px past that, on a change of rows or when the fonts load; pure rules in `query.js`; focus moves to the same row's matching control through `data-zs-row` and `data-zs-ctl`), bulk bar, the shared `BlockForm` drawer with `kind="ip"` or `"location"`), `list-editor.js` (IP Allowlist, email domains, allowed words: add field, paged list, network lock and network-list states), `no-lockout.js`, and the pure `query.js` (tabs and REST paths; `firstPath()` must equal what `Admin_App::rules_preloads()` preloads, `test/query.test.js` reads the PHP to check), `list-diff.js` (unsaved changes as `{ add, remove }`, sent to `PUT rules/lists/{list}`, so a 3,000-entry list is never loaded whole), `actions.js` (removals with Undo). `data/validate.js` mirrors the server's checks (canonical IPs as `User::normalize_ip()` writes them, no CIDR, locations, list entries); use it in every form that takes an address. Browser tests: `tests/e2e/specs/rules.spec.ts` and the `v6-rules-*` screens. |
| `assets/src/admin/network/`, `includes/class-networkreport.php`, `includes/class-networkblocks.php`, `includes/rest/class-networkcontroller.php` | The 6.0 network page (`admin.php?page=zero-spam-network`, `manage_network_options`, `?tab=` `overview`, `settings`, `templates`, `audit`, `comparison`, `io`, `notifications`, `stats`; `&group=` on Settings: `detection`, `integrations`, `intelligence`, `settings`, `rules`): `network.js` (heading, tabs mirrored in the sidebar, Overview), `settings-tab.js` (cards from the settings schema rendered by the shared `Field` with an `aside`: site counts and the lock switch `.zs-lockbtn`; values saved from the unsaved-changes bar with `PATCH settings?scope=network`, locks at once with `network-settings/{key}/lock|unlock` and Undo; a lock on a setting the network does not set uses the plugin default and is flagged `from_lock` in the store, so unlocking removes it; every writer of a network value drops the flag), `templates.js` (cards and the template drawer), `audit.js`, `comparison.js`, `io.js`, `notifications.js`, `stats.js` (multi-site attackers and the network-wide block list), and the pure `model.js` (`PATHS` must equal `Admin_App::network_preloads()`; `networkCards()`, `sitesState()`, `valueText()` (an empty network value reads "(none)"), tested in `test/`). `Includes\Network_Report` reads the sites without loading them: stored settings straight from each site's options table (no `switch_to_blog()`, no registry per site; at most `CHUNK` 100 sites per query, `MAX_SITES` 1,000 in all), log statistics with one `UNION ALL` per question; the overview is cached five minutes (`zerospam_network_report`, cleared when network or site settings change), statistics ten minutes per period; every count of sites is `active_sites_count()`, the current network's sites it reads (not archived, deleted or spam), and each log table comes from those sites, never from table names (every network's share the base prefix). Headline `overrides` and `sites_with_overrides` leave secrets out (Apply keeps them); `custom` per setting keeps them. It also answers `network-settings`, `site/{id}`, `compare` (paged, cached in `zerospam_network_compare`, cleared with the overview) and `status`, secrets masked (`is_hidden()`, `masked_value()`). `Includes\Network_Blocks` is the network-wide block list (`{base_prefix}wpzerospam_network_blocked`, DB 1.6, every read and write scoped to `network_id`): canonical single addresses like site blocks, enforced by `Access::check_blocked()` on every site after the site's own blocks (failed key `blocked_network`), with one cached read on the hot path (site transient `zerospam_network_blocks_{network}`, `transient_key()`: the count, and every block while there are at most `INDEX_MAX` 1,000; above it one indexed query). Site administrators see the network's blocks read-only (`rules/network-blocks`; the list in `rules/network-blocks.js`, the block drawer's lookup and note in `app/network-block-note.js`). The page's entry is `network/index.js` (`admin-network.*`, handle `zerospam-admin-network`). Browser tests: `tests/e2e/specs/network-v6.spec.ts` and the `v6-network-*` screens. |
| `assets/img/zero-spam-mark.svg`, `assets/img/zero-spam-menu-icon.svg` | The 6.0 mark (treatment B "Live core") on a 256 × 256 artboard (gradient ids prefixed `zs-mark-`), and the 20 × 20 one-colour admin menu icon with explicit `fill="#a7aaad"` attributes, which WordPress's svg-painter rewrites per colour scheme (`currentColor` does not work in a base64 data URI); `Admin_App::menu_icon()` serves it. |
| `CHANGELOG.md` | Full release history, newest first (`readme.txt` keeps only the current minor series). Not shipped: listed in `.distignore`. |
| `.wordpress-org/`, `bin/render-listing-assets.mjs` | WordPress.org listing art, not shipped (`.distignore`): `icon.svg` (flat), `icon-256x256.png`, `icon-128x128.png`, `banner-1544x500.png`, `banner-772x250.png` and `-rtl` twins, rendered from the HTML in `.wordpress-org/src/` (Playwright Chromium, no network). The banner ("Bots bounce. People get through.", a 1544 × 500 stage at half size; its `-rtl` twin mirrors the scene but keeps the English lines and the tick in reading order) reads `tokens.css` (dark surfaces and text colours), the fonts and the mark; the scene's colours are written out in `src/banner.html`, and `src/icon.html` and `icon.svg` (the mark on a white tile) hold every colour and brick themselves, so a token or mark change does not reach the icons. Re-render with `node bin/render-listing-assets.mjs` and commit the PNGs after changing any of these (section 5, Front-end build, has the two checks). `README.md` there has the SVN steps, `screenshots.md` how the readme screenshots in `screenshots/` are captured, with their captions. |
| `uninstall.php` | Removes options, tables, transients and cron events. Keep it in sync when adding any of those. |
| `.claude/settings.json`, `.claude/hooks/`, `.claude/agents/`, `docs/superpowers/` | Agent tooling (section 3, Agent workflow and Guardrails): the committed Claude Code project settings and permission rules, the guard hook (`guard.py`) and its tests (`test_guard.py`), the read-only reviewer agents, and committed designs and plans. `.claude/worktrees/` and `.claude/settings.local.json` are git-ignored. None of it ships (`.distignore`). |
| `bin/`, `.githooks/`, `tests/`, `phpstan*.neon*`, `phpcs*.xml.dist`, `phpunit*.xml.dist` | Quality gate and test suite (section 5). `bin/test.sh` and `bin/test-matrix.sh` run PHPUnit; `tests/phpunit/` holds the suites (`unit/`, `integration/`, `multisite/`), the harness (`includes/`) and the pinned versions (`versions.env`); `tests/phpstan/` holds the PHPStan bootstrap and stubs; `tests/e2e/` holds the Playwright suite (with `package.json`, `.nvmrc` and `.wp-env*.json` at the root). Never shipped: see `.distignore`. |

### How a module works
Constructor adds its `zerospam_settings` filter (there, not in `init()`: each
filter added later makes the next read build the registry again) and hooks
`init`; `init()` adds its sections and types through the
`zerospam_setting_sections`, `zerospam_types` and
`zerospam_failed_types` filters; when its own setting is `'enabled'` and
`Access::process()` is true it hooks the relevant form (`zerospam_preprocess_*`
filters, `zerospam_access_checks`), logs with `DB::log()` and fires
`zerospam_share_detection`. Copy an existing small module (for example
`modules/wpforms/`) rather than inventing a new shape.

### Settings
- Core settings live in option `zero-spam-settings`; each module in
  `zero-spam-{module}`. `blocked_email_domains` has its own non-autoloaded
  option. Read through `Settings::get_settings( $key )`.
- `Settings::get_settings()` with no key rebuilds the whole registry on every
  call and reads the blocked email domains (about 1.1 MB with the recommended
  list). Do not call it in loops or hot paths. On what runs for visitors use
  `Settings::get_settings( $key )`, `Settings_Schema::value( $key )` or
  `Settings::get_settings_without_lists()`: these share one registry per
  request and site, without that list's value, built again when a settings
  option changes, a `zerospam_settings` filter is added or removed, the user
  changes, WordPress finishes loading or the query has run
  (`test-settings-front-end-read.php` holds a page view to one build and no
  read of the list). Only the blocked email domains' own key reads the list.
- A switch that is on unless turned off declares `'default' => 'enabled'`
  (its own "on" choice) and reads an absent key as `enabled`; turning it off
  stores `disabled` (the settings form and `PATCH /settings` do this through
  `Settings_Schema::is_default_on()`), so "never set" and "off" differ.
  Examples: `show_news`, `disable_xmlrpc`, `hide_wp_version`.
- The 6.0 admin renders settings from `settings/schema` with one generic
  renderer (`assets/src/admin/app/fields/fields.js`, used by Protection and
  Settings): give new settings a
  `title`, a plain-language `desc`, a `section` (else they belong to their
  module's section) and, for switches, `recommended`; `html` settings are
  shown as help (paragraphs, lists, formatting and links only) or, when
  listed in `settings-model.js` `ACTIONS`, as a `settings/actions` button.
- A switch that by itself sends site or visitor data to an outside service (`share_data`, Usage Data Sharing; `stop_forum_spam`) never gets a `recommended` value: WordPress.org guideline 7 needs the site owner's own yes, and "Recommended settings" (`Settings::auto_configure()`, also first-run setup's first step, Skip setup and `wp zerospam autoconfigure`) store every recommended value. First-run setup step 3 shows each one with what it sends (`stepper.js`: Stop Forum Spam starts on, data sharing off). Switches that do nothing until the owner enters a key (Enhanced Protection, Project Honeypot, geolocation) may keep one: the key is the consent. Each description says what it sends; keep it in step with the readme's External services section.
- Since 6.0 (`feat/rest-foundation`) `Core\Settings_Schema` builds the
  registry once per request and site and describes every setting (type,
  choices, default, area/group, locked, source, secrets masked); prefer
  `Settings_Schema::resolve()` / `registry()` in new code. Optional registry
  keys: `default`, `secret`, `lockable`, `area`, `group`, `depends_on`,
  `order`. `Core\License_Status` is the one license status (header, widget,
  notices, REST); never ask the license API from elsewhere. `inactive` is a
  real key whose subscription lapsed: it reads as Basic in the admin, with a
  renew link. `Zero_Spam::query()` asks nothing while `lookups_paused()`
  (no API request): the subscription is `inactive`, or a lookup was refused
  with `exceeded_requests` within the hour. Only a refused lookup pauses for
  quota: the license route's numbers can lag behind what lookups answer.
- REST controllers extend `Includes\Rest\Base_Controller` (permission
  helpers, `rest_invalid_param` with `data.params`, `per_page` ≤ 100, paging
  headers, `_fields`). Secrets are write-only over REST. A route that takes a
  site ID reads it only through `requested_site_id()` (argument schema
  `site_id_arg()`), in its permission callback and its callback: the current
  site by default; another site needs `manage_network_options` and must be on
  the current network (403, or 404 `rest_site_not_found`). Never pass a
  client's site ID to a query or `switch_to_blog()` without it (6.0.2: the API
  usage export read any site).
- Multisite precedence, as implemented in
  `includes/class-networksettings.php`: **locked network value → site
  override → network default → plugin default.** Network values live in the
  site option `zerospam_network_settings` (`value` + `locked` per key).
  Capabilities: `manage_network_options` for network pages and REST,
  `manage_options` for site pages. Never leak one site's data to another.
- Two storage models on a network, and they never mix: **settings** are
  options (each site's `zero-spam-{module}` options, the network's values in
  the site option `zerospam_network_settings`, resolved by precedence), while
  **records** are tables: per site (`{prefix}wpzerospam_log`,
  `wpzerospam_blocked`) or for the whole network (`{base_prefix}`: audit,
  templates, statistics, API usage and, since DB 1.6, the network-wide
  blocks). A network-wide block is a record, not a setting: it has no lock
  and no site override; a site's IP Allowlist still lets the address in
  (`Access::process()` skips allowed addresses before any block check).
- The network page's routes (`Includes\Rest\Network_Controller`,
  `network/*`) and `network-settings/*` (`Network_Settings_Controller`) are
  for `manage_network_options` only; a site administrator gets 403 on every
  one, and sees the network's blocks only through `rules/network-blocks`
  (read-only, without who added them). In `Network_Settings_Controller` the
  fixed routes (`audit`, `export`, `import`, `templates`, `apply-all`, …) are
  registered before `{key}`, which would otherwise match them. Secrets are
  write-only on all of them: a network value reads `{ set, hint }`, a
  site's `{ set, source }`; `test-network-settings-secrets.php` sweeps every
  GET of `network-settings/*` and fails when a new one is not in its list.

### Comments in the spam folder (6.1.0)
`Modules\Comments\Spam_Folder` holds a detected comment as an ordinary
WordPress comment with the status `spam`. The comment meta `_zerospam_held`
(the failed checks) is what makes it Zero Spam's: only marked comments are
explained, counted and deleted after 30 days. Restored without a user who
can edit it, a held comment is pending, never published. Any change to approved,
pending or spam removes the mark, so spam the owner marked is theirs. The
privacy exporter and eraser cover held comments, because core's skip spam. The hooks stay on when
the setting is off, for comments held earlier. The clean-up runs on core's
`wp_scheduled_delete`. The daily limit counts rows, never a cached number.
The self-test never holds: `Access::is_intercepting_termination()`.

### WooCommerce checkout (6.0.2)
Every checkout goes through `Modules\WooCommerce\Checkout_Guard::check()`,
also a logged-in customer's; only shop staff (`manage_woocommerce`) and
IP Allowlist and no-lockout addresses skip it. The checkout is hooked on
`verify_woocommerce_checkout`, never on `Access::process()`.

The paths:
- the classic checkout, on `woocommerce_checkout_process`;
- the classic pay-for-order page, on `woocommerce_before_pay_action`;
- the Checkout block and the Store API (checkout and pay-for-order routes),
  on `woocommerce_store_api_checkout_order_processed`. A refusal there throws
  `RouteException`. That action gets no request, so the token comes from the
  request kept by `rest_request_before_callbacks`.

The page-view visitor checks never reach these paths, so for guests the
guard runs `Access::get_access()` itself. A refused checkout logs
`log_fields()` only, never the request: gateways can post card fields.

`Card_Testing`:
- counts failures per public, unshared IP, per account and per email, as
  keyed hashes;
- keeps counters and the surge in the non-autoloaded option
  `zerospam_card_testing`, under the `add_option()` lock
  `zerospam_card_testing_lock`, and each pause in its own transient;
- `clear()` starts a new key generation, because transients can't be listed.

Rules that protect real customers:
- an email-only pause refuses only unverified orders, and an email with a
  paid order never counts;
- a retry of an already failed order counts as one more failure, because
  WooCommerce reuses the order and no status changes;
- `Checkout_Token` is a signal, never a refusal on its own, because express
  payment buttons order from pages without the script. Only during a surge is
  a missing token refused.

Tests use `ZeroSpam\Tests\FakeOrder` and
`tests/phpunit/includes/stubs/woocommerce*.php`, because WooCommerce is not
installed in the suite.

### Registrations on a network
A network registers through `wp-signup.php` (main site only; core redirects
subsites and `wp-login.php?action=register` there), which fires neither
`registration_errors` nor `register_form` and never `template_redirect`.
`Registration` checks it from `before_signup_header`, which is what scopes
the `wpmu_validate_user_signup` filter to that page: core runs that filter for
`wp user create`, REST and Add User as well, and those have no honeypot or
David Walsh key. Both steps of the form validate the user again, so a
token counts one use per step. `Access` runs its block check on the same
action. `Registration::is_spam()` is the shared check, log and share.

### Data
- Per-site tables `{prefix}wpzerospam_log`, `{prefix}wpzerospam_blocked`;
  network-wide (`base_prefix`) `wpzerospam_api_usage`,
  `wpzerospam_stats_daily`, `wpzerospam_stats_monthly`,
  `wpzerospam_network_templates`, `wpzerospam_network_audit`,
  `wpzerospam_network_blocked` (since DB 1.6; these last three carry
  `network_id`; see `DB::$tables`; the
  statements are in `DB::schema()`, the audit actions in
  `DB::AUDIT_ACTIONS`). `wpzerospam_blacklist` is listed there; 4.x created it and
  current versions do not, but uninstall still drops it. Schema changes go through `DB::update()` and a
  `DB_VERSION` bump.
- `Utilities::is_disallowed()` matches an entry anywhere in ordinary text, as
  WordPress's list does, and whole inside an email address (an entry with an
  `@` also inside a message): `123@` must not refuse jane123@example.com.
  Comments use WordPress's own check, which WordPress runs again itself.
- `API_Usage_Tracker` stores an endpoint's address only, and no parameters on
  cache hits: request URLs carry the license key and visitor data, which must
  not reach the usage table. Report calls are not tracked (they use no queries).
- Passwords and card details never reach the log (6.0.4): `DB::log()` runs
  `Includes\Log_Privacy::redact()` on every detection. A module for a form
  plugin whose field names say nothing (`input_5`) adds a
  `zerospam_log_secret_fields` callback that reads the password and card
  fields from the form, using the logged details alone: the `log_secrets`
  migration calls it for old entries too.
- Logged submission data is sanitized on write (keys and values) and must be
  escaped on read: it has carried a stored XSS before (CVE-2026-96752).
  The REST routes (`activity/{id}`) return it as stored; the client escapes
  (JSX text only, never `dangerouslySetInnerHTML`). Data printed into an
  inline script (the app's bootstrap and preloaded answers) is encoded with
  `Admin_App::JSON_FLAGS` (`JSON_HEX_TAG | JSON_HEX_AMP`), so logged text
  such as `</script>` or `<!--` cannot end or change the script.
- The dashboard widgets (6.0, `feat/dashboard-widget`) read the site's
  figures from `Stats_Controller::timeseries_data()` (the same cache as
  `GET stats/timeseries`) and the network's from every site's log table (one
  `UNION ALL`, cached five minutes in `zerospam_dashboard_data_network`).
  Refresh uses the REST routes; the 5.x AJAX action
  `zerospam_refresh_dashboard` stays registered but is deprecated
  (`_doing_it_wrong()` once per request). Links into the activity log go
  through `Utilities::activity_url()`; other admin links go through
  `Utilities::admin_link( $view )` (activity, api-monitoring, license,
  settings, no-lockout, allowlist, proxies, network-activity,
  network-license, network-settings). The
  `data-zs-theme` and `data-zs-motion` of a Zero Spam root come from
  `Utilities::display_prefs( $plugin_screen )` (defined by the 6.0 shell):
  an explicit light or dark ui/prefs theme everywhere; `auto` follows the OS
  on the plugin's own screens and is light elsewhere in wp-admin (the
  dashboard widget calls `display_prefs( false )`). The activity route's
  `date_gmt` carries `+00:00`; clients read an offset-less time as UTC.
- **Dates in the 6.0 admin.** Three kinds, and only these: site-local dates
  without a zone (`date_added`, the log, the network audit, templates) are
  shown as they are; absolute times ending in `Z` (a block's `start` and
  `end`, stored in UTC) go through `assets/src/admin/data/site-time.js`
  (`siteWall()`, or `siteDay()` from `data/site-day.js`), which uses the
  bootstrap's `timezone` (`Admin_App::site_time_zone()`: `name` for
  `Intl.DateTimeFormat`, the offset of that date with its DST rules; `name`
  is `''` on a manual offset such as UTC+5:30; `offset`, today's offset in
  seconds, is the only value then, and the fallback for a name the browser
  does not know, right to the hour only on today's side of a DST change);
  and `nowLocal()` is for "now" alone (relative times, today's date), since
  it corrects the browser's clock. **Never use `nowLocal() - Date.now()` as a
  time zone offset:** it also holds the page's latency and the clock's error
  (an exact midnight lands on the day before) and is only today's offset
  (`data/test/no-offset.test.js` fails on it).
- **The block drawer's dates.** A datetime-local input holds a wall-clock
  minute, which cannot hold every stored date (a date-only end's 23:59:59, the
  second 01:30 of the night the clocks go back). So `blockBody()` does not
  send a date still at its `editBaseline()` value and the server keeps the
  stored one to the second: saving without edits changes nothing. A date
  that was edited is sent as a wall clock without an offset and read by
  `Rules_Controller::parse_utc()` in the site's time zone. On the night clocks
  go forward, a time that does not exist moves forward by the gap (02:30 in
  New York is stored as 03:30 EDT; a date alone whose midnight is skipped
  starts at the first moment of that day); on the night they go back, a
  time that happens twice is its first occurrence (01:30 EDT). That is PHP's
  `date_create()` behaviour, which `get_gmt_from_date()` uses;
  `test-rest-rules.php` pins it.
- 6.0 data routes (`feat/rest-data`): `stats/*`, `activity*`, `undo/{token}`,
  `rules/*`, `protection/modules`, `settings/actions|export|import`,
  `self-test`, `news`; the internal `ui/help/docs` (GET, `manage_options`:
  the Help guides, server-sanitised) and `ui/onboarding` (GET the setup
  state; POST `{step}` or `{status: done}`, `manage_options`); and (PR 8) `settings/error-log` (GET, `manage_options`:
  the last 64 KB of the site's own `uploads/zerospam.log` from a whole line,
  read-only, no parameters, never follows a symbolic link); and (PR 9) the
  network routes `network/overview|sites|comparison|stats|blocks[/{id}]|notifications`,
  `rules/network-blocks`, `network-settings/templates/{slug}` PUT (custom
  templates only; built-ins answer 403 `zerospam_template_built_in`),
  `network-settings/audit` with `page`/`per_page` paging headers and
  `site_id`, `user_id`, `setting_key`, `action_type`, `after`, `before`
  filters (each entry gains `summary`, plain language, secrets masked),
  `network-settings/export` without secrets and `import` with checked values
  (`skipped_keys`, `invalid`). Network audit entries go through
  `Network_Settings_Manager::record()`, which masks secrets; the settings
  change emails show a secret as "••••". Log statistics are cached in the transients
  `zerospam_stats_summary`, `zerospam_stats_timeseries` and
  `zerospam_protection_detections`, tagged with `MAX(log_id)` (a new
  detection refreshes them); code that deletes or restores log rows calls
  `Stats_Controller::flush_cache()`. REST deletions keep the rows for two
  minutes in `zerospam_undo_{token}` (`Includes\Undo_Store`, at most 500 rows,
  bound to the user and the site, single use). The live feed (`activity?since_id=`)
  must stay at three queries or fewer and never build the settings registry.
  `activity` also takes `no_count` (no COUNT and no paging headers, for
  lists that are not paged: the Overview's latest blocks and the widget's
  Refresh), `days` (last N days of the site's calendar, as
  `stats/timeseries` counts them), `detections_only` and `network_only`;
  rows carry `network` (`Stats_Controller::is_network_detection()`, the
  row-level twin of `network_only_sql()`), facets carry `network_only` and
  `max_id` (where a filtered live feed starts), and `activity/{id}` carries
  `allowed` (`Rules_Controller::is_allowed_ip()`, no settings registry).
  The self-test runs real checks inside `Access::intercept_termination()`,
  which makes `terminate_execution()` and every `Front\Block_Page` page throw
  (caught) instead of sending a page or headers; use it for any dry run.
  Alert webhooks go through `wp_safe_remote_post()` (private addresses are
  refused; the `http_request_host_is_external` filter allows a trusted host).
  Read settings in per-request paths with `Settings_Schema::value()` (one
  registry build per request), not `Settings::get_settings()`.
  `Includes\News_Feed` is the only code that reads the zerospam.org feed
  (site transients `zerospam_news` and `zerospam_news_backoff`); every outbound
  service is listed in the readme's External services section: keep it
  current when adding one. Stop Forum Spam (`modules/class-stopforumspam.php`)
  sends only emails and IPs, each looked up on its own (never usernames: the
  service lists common first names, so refusing on them blocks real people),
  keeps answers in `zerospam_sfs_{md5}` transients (a day when nothing is
  listed, the Cache Expiration days otherwise) and has its own circuit
  breaker (five outages in a row pause lookups for ten minutes).

## 3. Workflow

- **Branches:** `develop` is the default and integration branch. `main` always
  equals the latest WordPress.org release. Branch from `develop` as
  `fix/…`, `feature/…`, `security/…`, `perf/…`, `chore/…`, `docs/…` and open
  the PR against `develop`. Both branches are protected: PR only, no force
  pushes. Release = PR `develop` → `main` with a merge commit, tag on `main`,
  then fast-forward `develop`. Full steps: `CONTRIBUTING.md`.
- **No hosted CI.** GitHub Actions is not used for this project and must not
  be added. Checks run locally (section 5) and their output goes in the PR.
- **Commits:** `type(scope): what and why` as in the existing history
  (`fix(login): …`, `security(davidwalsh): …`, `feat(woocommerce): …`,
  `perf(dashboard-widget): …`, `docs: …`, `chore: …`).
- **Changelog:** new entries go in `readme.txt`. Every user-visible or
  behavioral change adds a bullet under the next `= vX.Y.Z =` heading in the
  existing `**type(scope):** description` style, linking issues or support
  topics. Fill the PR template's "Changelog Entry" too. `CHANGELOG.md` holds
  the full history (Markdown: `## vX.Y.Z`, `- **type(scope):** text`).
  `readme.txt` carries the user-facing summary (plain language, benefit
  first, no hook, class or migration detail); `CHANGELOG.md` the full entry.
  Release PRs write both. `readme.txt` keeps only the current minor series (6.1.x),
  because WordPress.org truncates the readme changelog at 5,000 words and
  `composer version:check` fails above 4,500. When a new minor series starts
  (for example 5.8.0), move the previous series out of `readme.txt` into
  `CHANGELOG.md` (each release's full entry is already there; confirm
  before deleting) and keep the "full changelog on GitHub" line below
  the last readme entry.
- **Versions:** `Version:` header, `ZEROSPAM_VERSION` and `Stable tag` must
  agree and never go backwards (`composer version:check`). Bump
  `Tested up to` only after testing on that WordPress release.
- **WordPress.org SVN `assets/`:** the directory's listing art lives in the SVN working copy's top-level `assets/`, not in `trunk/`, and goes live on commit, without a release. The sources are in `.wordpress-org/`; copy them as `.wordpress-org/README.md` describes. Claude Code may prepare that working copy; the commit is an SVN write and waits for the maintainer's yes (section 3, Guardrails).
- **Docs:** when behavior changes, update `readme.txt` (description, FAQ) and
  the in-admin docs in `includes/templates/docs/`. The 6.0 Help screen shows
  them through `Core\Admin\Documentation` (`zero-spam/v1/ui/help/docs`): keep
  the accordion markup (`.zerospam-docs-accordion` with a toggle button and a
  content block), which becomes `<details>`; headings are moved below the
  screen's own and the HTML always goes through `wp_kses_post()`. A new guide
  is added to `Documentation::defaults()`. Network settings
  extensibility is documented in `NETWORK_SETTINGS_DEVELOPER_GUIDE.md`.
- **Public contract:** option keys, table names, hook names and REST routes are
  public API for site owners and developers. Changing or removing one needs a
  migration, a changelog entry and, ideally, a deprecation period.

### Agent workflow (Superpowers and the reviewer agents)

Claude Code sessions in this repository use the
[Superpowers](https://github.com/obra/superpowers) plugin, enabled in the
committed `.claude/settings.json` (from the official marketplace, with its
telemetry turned off). Its skills run the work; this file still sets the
rules, and where the two differ this file wins:

- **Questions:** brainstorming asks one question at a time, each with a
  recommendation (section 7).
- **Designs and plans** go to `docs/superpowers/specs/YYYY-MM-DD-<topic>-design.md`
  and `docs/superpowers/plans/YYYY-MM-DD-<feature>.md`, committed on the
  feature branch and linked from the PR. `docs/` is in `.distignore`, so
  they never ship. Plans that change settings, multisite behaviour or a
  release still need the maintainer's approval before editing (section 7).
- **Worktrees** live in `.claude/worktrees/<branch>` (git-ignored; WPCS and
  compat already exclude `.claude/`), never `.worktrees/`. Branch from
  `develop` with the prefixes above.
- **Tests first:** test-driven development is this file's failing-first
  rule; a known defect loses its `known-defect` tag in the PR that fixes it
  (section 5, PHPUnit).
- **Finishing a branch** always means push and open a PR against `develop`
  with the section 5 evidence. Never merge locally: `develop` and `main`
  are PR-only. The agent may merge its own verified PR into `develop` when
  the maintainer has said so; merging to `main`, tagging and SVN commits
  pause for the maintainer's yes at the prompt (section 3, Guardrails;
  section 7).
- **Verification before completion** means section 5's "Done means proven".

Reviewer agents in `.claude/agents/` (read-only; adapted from
[ECC](https://github.com/affaan-m/ECC), MIT, see
`.claude/agents/LICENSE-ECC.md`) run before a PR is opened, alongside
Superpowers' code review, on the parts they cover:

| Agent | When |
|---|---|
| `php-reviewer` | Every PHP change. |
| `security-reviewer` | Input, output, REST, admin actions, SQL, files, outgoing HTTP, secrets or visitor data. |
| `performance-optimizer` | Anything on a visitor's request, settings reads, queries, caches, multisite paths or admin bundles. |
| `a11y-architect` | Any UI change (admin, widget, blocked pages, emails). |
| `silent-failure-hunter` | Calls to outside services, the database, the filesystem or WordPress APIs that can fail. |

Their findings, and what was done about each, go in the PR. ECC's
installer, hooks, commands and rules are not used; never send code or
diffs to another AI service (for example ECC's `/astra-review`).

### Guardrails (what Claude Code may do on its own)

Claude Code does the coding and runs releases end to end (develop → main
PR, tag, GitHub release, WordPress.org SVN, deploys), pausing for the
maintainer at each outward step (decided 2026-11-11). The committed
`.claude/settings.json` and its guard hook enforce that in the tool:

- **Never** (denied): force or mirror pushes (`--force`, `-f` in any flag
  bundle, `--force-with-lease`, `--mirror`, `+refspec`, abbreviations such
  as `--forc`) and `git push --no-verify`, which skips the quality gate.
- **Stop and ask the maintainer at the prompt** (his approval there is the
  yes, each time): SVN writes to the repository (`svn commit`/`ci`/`import`,
  `svnmucc`, `git svn dcommit`, copy/move/delete/mkdir/propedit against a
  repository URL, including `^/`, and revision properties); pushing to
  `main` or `develop` and local changes on them; creating, deleting or
  pushing tags; GitHub releases, PRs into `main`, merges whose base is not
  `develop`, PR reviews, and any other GitHub write (`gh api` writes,
  GraphQL other than a literal query, repo settings, issues, secrets,
  workflows, `curl` writes to GitHub, WordPress.org or zerospam.org) and
  anything acting on another repository; deploys, `ssh`/`scp`/remote
  `rsync`, remote WP-CLI and npm/composer/make deploy, release or publish
  tasks; `SKIP_QUALITY_GATE`, `GIT_*`/`GH_*` variables, git settings other
  than name, email and display options, remotes and aliases; and any change
  to `.claude/settings*.json`, `.claude/hooks/`, `.githooks/` or
  `.git/config`.
- **Allowed without a prompt** (once the folder is trusted): the quality gate
  (`composer`, `npm run`, `bin/` checks, `vendor/bin/` tools, wp-env), git
  work on feature branches (including `git push -u origin <branch>`), opening
  PRs into `develop`, merging PRs whose base is `develop`, commenting on PRs,
  local SVN work (`svn up`, `status`, `diff`, `add`, `cp` inside the working
  copy), and the guard's own tests.

The prompts are a speed bump, not the boundary. The boundary is the
maintainer's credentials: keep the WordPress.org SVN password in the macOS
Keychain (never cached in plaintext) and the deploy SSH key behind Touch ID
or a passphrase, so an outward step also waits for him there.

Permission rules only match the literal command text, so
`.claude/hooks/guard.py`, a `PreToolUse` hook on every Bash call, reads each
command itself and **fails closed**: a command that uses git, gh, svn, a
remote shell, a deploy, a network client or the guardrails must match a
known-safe shape, or the guard asks. It follows separators, comments, line
continuations, heredocs and here-strings, subshells and substitutions,
`bash -c`, `eval`, `env -S`, `find -exec`, `flock`, wrappers,
`git -C`/`-c`/`--git-dir`, `cd` and branch switches earlier in the same
command, inline Python/Node/PHP/Perl code, push settings that push more than
one branch, and new or changed scripts (run by path, by a shell or an
interpreter, or through `npm`/`composer`/`make` when `package.json`,
`composer.json`, a `Makefile` or `bin/` changed; committed scripts were
reviewed in a PR). It asks when a program or target comes from a variable or
a pattern, when commands come from input it can't see, when it can't parse a
command, when a lookup fails, and after 20 seconds. The hook entry runs
`python3 guard.py || exit 2`, so a missing interpreter or a crash blocks the
command instead of letting it through. The guard is standard-library
Python 3; its tests are
`python3 -m unittest discover -s .claude/hooks -p 'test_*.py'`. It is not a
sandbox: a committed program that runs git or svn by itself is not seen.
Never weaken, skip or work around a guardrail; when one stops something
that should be allowed, say so and propose the change in a PR.

## 4. Engineering standards (non-negotiable)

- **WordPress Coding Standards** (`phpcs.xml.dist`, WordPress-Core/Extra/Docs)
  and 10up engineering practices. Every file you touch is left fully clean,
  not only the lines you changed. A `phpcs:ignore` needs a justification
  comment and is only for cases WPCS cannot understand.
- **Security:** capability check + nonce on every admin action and AJAX
  handler, `permission_callback` on every REST route, `wp_unslash()` then
  sanitize on input, escape on output (`esc_html__`, `esc_attr`, `wp_kses`),
  `$wpdb->prepare()` for every query, `wp_safe_redirect()`, `wp_safe_remote_*`
  for URLs an admin can configure, `hash_equals()` for secrets, HttpOnly
  cookies. Never trust client-supplied flags for scope (`is_network`, etc.).
  Never trust proxy or geo headers unless the request comes from a configured
  trusted proxy.
- **Performance:** this plugin runs on every front-end request. No new work on
  hot hooks without need, no repeated option reads, cache per request (static)
  and across requests (transients / object cache) with sensible TTLs, bound
  every query (`LIMIT`), never load whole tables into memory, no external CDN
  assets in admin (bundle them under `assets/`).
- **PHP:** `declare( strict_types=1 )` in new files, typed parameters and
  returns, no dynamic properties, guard superglobals with `isset`, PHP 8.2
  through 8.4 compatible (`composer compat`).
- **Accessibility (WCAG 2.2 AA minimum, aim for AAA):** semantic markup, labels
  for every control, visible focus, keyboard operability, 4.5:1 contrast,
  `aria-live` for async updates, no information conveyed by color alone,
  respect `prefers-reduced-motion`.
- **UX:** plain-language setting titles and descriptions with a recommended
  value, progressive disclosure for advanced options, clear empty/error
  states, actionable notices, consistent with the existing admin design.
- **i18n:** every string through the `zero-spam` text domain, no variables
  inside `__()`, translator comments for placeholders.
- **Architecture:** match existing patterns (namespaces, autoloader naming,
  hook strategy, option strategy). Reuse or refactor existing utilities
  instead of duplicating. If there is no established pattern for what you need,
  stop and ask. Large, well-tested refactors are welcome; clever hacks are not.
- **Multisite:** every feature works on single site and on subdirectory and
  subdomain networks, honors locked network values, and is tested on both
  Local sites (section 6).

## 5. Quality gate and definition of done

```bash
composer install     # installs tooling and points git at .githooks/
npm ci               # Node 22 (nvm use): the front-end build, its linters and tests, and the e2e suite
composer check       # built assets and budgets (check:dist), version check, WPCS on changed files
                     # and tests, PHP 8.2+ compat, PHPStan, PHPUnit
composer check:all   # check:dist, WPCS on every file and the tests, compat, PHPStan, the PHPUnit
                     # matrix (green since the 6.0 cutover cleared the WPCS backlog)
composer lint:fix    # apply the WPCS fixes phpcbf can make
```

- `.githooks/pre-push` runs the same checks as `composer check` (step 0/6 is
  `bin/check-dist.sh`, PHPUnit is step 6/6, `bin/test.sh --mode=all`) and
  refuses the push on failure.
  `SKIP_QUALITY_GATE=1` is for a genuine emergency only and must be mentioned
  in the PR.
  Pushes that only delete branches or only push tags skip the gate.
- `phpstan-baseline.neon` holds pre-existing findings. Fix new findings; never
  regenerate the baseline to hide them. Shrink it when you touch a listed file.
- **Done means proven:** the PR description contains the `composer check`
  summary (including the PHPUnit result), the e2e `summary.md` (Playwright
  section below) with the targets it ran on, the manual smoke-test steps and
  results on both Local sites (single site and multisite), screenshots or
  recordings for any UI change, the `readme.txt` changelog entry, and a note
  of anything not verified and why. Do not claim something works without
  having run it.
- Designs and plans are committed under `docs/superpowers/` (section 3,
  Agent workflow) and linked from the PR. Do not create other markdown
  process files (`NOTES.md`, `PLAN.md`, "what I did" files) anywhere else;
  findings go in the PR or in the conversation.

### Front-end build (`@wordpress/scripts`)

```bash
nvm use                  # Node 22 (.nvmrc; engines ^22)
npm ci                   # with install scripts (the e2e packages need them)
npx playwright install chromium   # the render unit test and the e2e suite use it
npm run build            # production build of assets/src into assets/dist (commit the result)
npm start                # development build with source maps, rebuilt on change; never commit it
npm run lint:js          # ESLint (@wordpress/eslint-plugin, eslint.config.cjs; text domain zero-spam)
npm run lint:css         # stylelint (@wordpress/stylelint-config, .stylelintrc.json)
npm run test:js          # Vitest unit tests (wp-scripts test-unit-js; vitest.config.mjs)
npm run check:dist       # bin/check-dist.sh (also composer check:dist and pre-push step 0)
npm run check:budget     # budgets of the committed assets/dist only, no build
bin/check-dist.sh --twice   # build twice and require byte-identical output
```

- `webpack.config.js` extends the `@wordpress/scripts` default: one entry per
  admin area (`admin-{area}` from `assets/src/admin/{area}/index.js`, the
  `adminAreas` list) plus `network`, `widget-refresh` and `blocked`; output
  in `assets/dist/` (`ZEROSPAM_DIST_DIR` overrides it), no split chunks
  (WordPress loads translations per script handle, so a lazily loaded or
  shared chunk would never be translated; `LimitChunkCountPlugin` folds any
  `import()` back in), so the shared code (`app/`, `data/`, `styles/`) is
  bundled into every admin entry and each page loads only its own area's
  code (the admin entries' CSS is still all of `styles/index.css`, the same
  file in each); no source maps in production, no JavaScript stub for the
  CSS-only `blocked` entry, and `sprite.svg` copied in. Enqueue a built script with the
  `dependencies` and `version` from its `.asset.php` and call
  `wp_set_script_translations()` for it. `assets/dist/` is excluded from WPCS
  (generated); `.distignore` keeps `assets/src/` and the tool configs out of
  the release.
- **`bin/check-dist.sh`** runs when `assets/src/**`, `assets/dist/**`,
  `assets/fonts/**`, `package*.json`, `webpack.config.js`, the lint and test
  configs (`eslint.config.cjs`, `.stylelintrc.json`, `vitest.config.mjs`),
  `.nvmrc`, `.distignore`, `.wordpress-org/**`,
  `bin/render-listing-assets.mjs`, `assets/img/zero-spam-mark.svg` or the
  script itself changed against `origin/develop`
  (`--force` always). It needs Node 22 and loads nvm from `$NVM_DIR`
  (default `~/.nvm`) when the `node` on `PATH` is another version, because
  git hooks do not read shell profiles; refuses to run when `node_modules` is
  missing or older than `package-lock.json` (run `npm ci` yourself; it never
  installs, because an install without scripts would break the e2e
  packages); runs `lint:js`, `lint:css` and `test:js`; builds into a
  temporary directory; refuses the push when that build differs from
  `assets/dist/` in any byte; checks that every admin entry
  (`admin-{area}.js`) kept its `zero-spam` strings and `translators:`
  comments; and enforces the budgets (KB = 1,024 bytes; every built file
  is reported, any one over fails): gzip -9 JS 75 and CSS 25 for each admin
  area entry (`admin-{area}.js`/`.css`, each on its own; the network page
  is the `network` area, `admin-network.*`), widget JS 6 and CSS 6; raw `blocked.css` and
  `blocked-rtl.css` 8 each (inlined into every blocked response); fonts
  (woff2 as stored) 110. `sprite.svg` is reported without a budget.
- **Adding or building out an admin area**: the page's entry is
  `assets/src/admin/{area}/index.js`, which only calls
  `mount( () => <AreaView area="{area}"><View /></AreaView> )` (`app/mount.js`,
  `app/app.js`; on the network page `AreaView`'s child is a function of the
  current network tab and its setter, `( { tab, setTab } ) => …`). Never import an area's view
  from `app/` or `data/` (that would bundle it into every page); share
  helpers through `app/` or `data/` instead. For a new area, add it in the
  same PR to `adminAreas` in `webpack.config.js`, `admin_areas` in
  `bin/check-dist.sh` (budgets and the translation check; both checked
  against `Admin_App` by `assets/src/admin/test/areas.test.js`), `Admin_App`
  (`AREAS` or its own page; `handle()`, `entry()` and `asset_file()` derive
  from the area) and `data_area_pages()` in
  `tests/phpunit/integration/admin/test-admin-app.php`; then `npm run
  build` and commit `assets/dist/admin-{area}.*`. A view that replaces the
  whole shell on one page (as first-run setup does on the Overview) is
  chosen in that page's entry, not in `app/app.js`.
- **Listing art (`.wordpress-org/`)** has two checks. `assets/src/admin/test/listing-assets.test.js`, in every unit test run, compares a fresh render by pixels (at most 3% of a file's pixels may move by more than 16/255) and only catches art that is clearly stale or broken; it also checks dimensions, under 500 KB, the mark and text in the central 1200 px, 4.5:1 contrast and `icon.svg`'s bricks and colours. `bin/check-dist.sh` runs `node bin/render-listing-assets.mjs --check`, a byte comparison of all six PNGs, only when `.wordpress-org/**` (except its Markdown), the render script, the mark, `tokens.css` or `assets/fonts/**` changed against its base, so unrelated pushes never meet it. The bytes depend on the machine (text rasteriser, PNG encoder): when it fails, re-render on your machine, look at the PNGs and commit them. That can happen after a change that does not alter the art, if the PNGs came from another machine.
- **Reproducible builds:** the same sources must give byte-identical output,
  on any machine and from any checkout path, or the stale-dist check could
  never pass. `--twice` proves it (two builds, `diff -r`, SHA-256 per file).
  Keep it that way: no timestamps, absolute paths, random ids or
  environment-dependent values in the build, and pin build dependencies to
  exact versions (`package-lock.json` is committed; `npm ci` only).
- **Unit tests:** `@wordpress/scripts` 36 runs Vitest 5 for `test-unit-js`
  (Jest moved to `test-unit-jest` without WordPress defaults). Tests live next
  to the sources in `test/` directories as `*.test.js`, import `describe`,
  `it` and `expect` from `vitest`, and run in Node.
  `admin/test/tokens.test.js` resolves tokens as the browser does (a `var()`
  in a custom property is resolved on the element that declares it) and fails
  when a text colour drops below 4.5:1 or a UI colour (controls, focus,
  status, sparkline, chart series) below 3:1 against its surfaces in either
  theme or inside a dark block (including every colour of the hero
  gradient), when the `dark` and `auto` blocks differ, when the blocked
  subset disagrees with the admin tokens or misses one `base.css` uses, or
  when a selector can reach outside Zero Spam markup.
  `admin/test/render.test.js` renders in Playwright's Chromium: `<use
  href="#zs-mark">` must match an inline copy at 32 and 256 px (at most 1% of
  pixels off), the focus ring and eyebrow inside `.zs-dark-block` must be
  peach, and a root's `data-zs-theme` must win over an ancestor's.
  `admin/test/icons.test.js` checks the sprite (no ids in symbols, animation
  layers hidden by attributes) and the exported marks.
  `vitest.config.mjs` transforms the admin sources' JSX (they are `.js`
  files), so a test can render a component to markup with
  `react-dom/server`'s `renderToStaticMarkup()` after putting the answers
  it reads in `window.zeroSpamPreload` (`rules/test/render.test.js`, `protection/test/protection.test.js`); there
  is no DOM, so effects and portals do not run. A test that needs effects,
  focus or events renders with `react-dom/client` in happy-dom (pinned dev
  dependency) by starting the file with `// @vitest-environment happy-dom`
  and wrapping updates in React's `act()`
  (`protection/test/key-form-focus.test.js`).
- **Moving focus after a state change** (a field enabled again, a tab shown,
  a panel replaced): request it with `useFocusAfterRender()`
  (`admin/app/use-focus-after-render.js`), which runs after the change is
  committed and falls back when the target is missing or disabled. Never
  focus in a `requestAnimationFrame` or a timer after a state update made
  outside an event handler (a promise callback, an effect): React may
  commit after the frame, `focus()` then hits a disabled or missing control
  and focus falls to the body.
- **Design tokens** are the only source of colour, type, radius, spacing,
  motion and layer values for 6.0 screens: `var(--zs-…)`, never a literal.
  Everything is scoped (`.zs-app`, `.zs-blocked`, `.zs-widget`, or a `zs-`
  class); nothing styles wp-admin outside those roots. Put `data-zs-theme` on
  the root (it wins over an ancestor's). Alias tokens (`--zs-eyebrow`,
  `--zs-sx-label`) resolve where they are declared, so a surface that
  redefines the colour underneath must set them again, as `.zs-dark-block`
  does; compose values from themeable tokens where they are used (the focus
  ring is `outline: var(--zs-focus-width) solid var(--zs-focus)`), never in
  another token. Overlay layers (`--zs-z-scrim` … `--zs-z-skip`, 100062–100100)
  sit above the admin bar (99999) and below the media modal (159900+). Motion
  animates `transform` and `opacity` only and stops under
  `prefers-reduced-motion` or `data-zs-motion="reduce"`. Elements a `<use>`
  instance must hide get attributes (`opacity="0"`), because page CSS cannot
  reach inside it.

### PHPUnit

```bash
composer test            # single site + multisite, latest WordPress, the php on PATH
composer test:unit       # one suite; also test:integration and test:multisite
composer test:wp         # PHP 8.2/8.4 x WordPress min/latest x single/multisite,
                         # then checks readme.txt "Tested up to"/"Requires at least"
composer test:defects    # only the @group known-defect tests (they fail on purpose)
composer test:coverage   # HTML report in build/coverage/ (needs pcov: pecl install pcov)
composer lint:tests      # WPCS on tests/phpunit (phpcs.tests.xml.dist)
bin/test.sh --php=8.2 --wp=min --mode=multisite -- --filter Test_Access
```

- **Every change comes with tests**; a bug fix starts with a failing test.
  Tests extend `ZeroSpam\Tests\TestCase` (`tests/phpunit/includes/TestCase.php`),
  live in `unit/`, `integration/` or `multisite/` as `test-*.php` with
  `Test_*` classes, and use its helpers (`set_setting()`,
  `set_network_setting()`, `set_request()`, `insert_log_rows()`, `block()`,
  `mock_http()`, `capture_queries()`, `expect_redirect()`, `as_role()`,
  `admin_screen()`, `create_site_with_tables()`, `rest()`) instead of ad-hoc
  set-up.
  Groups: `ms-required` (network only), `ms-excluded` (single site only),
  `known-defect`.
- **Known-defect policy:** a confirmed bug that is not fixed yet gets a test
  that asserts the correct behaviour, tagged `@group known-defect`. Those tests
  are excluded from `composer test` and the hook, run with
  `composer test:defects`, and must fail for the documented reason (not a
  harness error). The PR that fixes the bug removes the tag so the test joins
  the gate. Never tag a test `known-defect` to get a red test past the gate.
- **Database safety:** the suite installs WordPress into
  `zerospam_tests_<checkout-id>` (single) and `zerospam_tests_<checkout-id>_ms`
  (multisite) on the Homebrew MySQL, where the id is a hash of the checkout
  path so parallel worktrees never share a database or plugin link; never a
  Local site database. Two runs in the same checkout do share it: never start
  a second `bin/test.sh` there while one runs (each recreates the database,
  so both fail at random). The bootstrap and `tests/phpunit/wp-tests-config.php`
  refuse any name that does not match `^zerospam_tests(_\w+)?\z`, and drop
  and recreate the database on every run, because the WordPress installer
  drops tables. Do not weaken that check. Choose the install type with
  `--mode`; each PHPUnit configuration declares the type it runs
  (`ZEROSPAM_TESTS_EXPECT_MULTISITE`) and the bootstrap refuses a mismatch.
- **Files a run writes** are per checkout too: `wp-tests-config.php` sets
  `WP_CONTENT_DIR` to `content-<checkout-id>/` in the test cache (uploads/
  with the plugin's `zerospam.log` and `uploads/sites/{id}/`, upgrade/, an
  empty themes/ so the installer prints no `wp_is_block_theme` notices) and
  `WP_TEMP_DIR` to its `tmp/` (`get_temp_dir()`, `wp_tempnam()`), and
  `bin/test.sh` empties that directory before each run, as it recreates the
  database. The WordPress cores and the test library in the cache are only
  read. Before, uploads/ was the shared core's, so one worktree's run could
  leave a `zerospam.log` that another's `Test_Uninstall_Network` then found.
  `Test_Environment::test_writes_go_to_this_checkouts_content_directory`
  guards it; a test that writes a file uses `wp_upload_dir()`,
  `get_temp_dir()` or `wp_tempnam()`, never a path under `ABSPATH`.
- **Tables:** the plugin tables are created for real while WordPress loads.
  Inside a test, WordPress rewrites `CREATE/DROP TABLE` to `TEMPORARY` tables,
  which `SHOW TABLES` (and so `DB::log()`/`DB::query()`) cannot see. Never call
  `DB::update()` in a test; assert `DROP TABLE` statements with
  `capture_queries()`; create extra network sites with
  `create_site_with_tables()` from `wpSetUpBeforeClass()`.
- **No network:** every WordPress HTTP API request is answered by
  `tests/phpunit/includes/HttpMock.php`; an unmocked request fails the test
  (`mock_http()` to answer one), including requests made while WordPress
  loads or in `wpSetUpBeforeClass()`. DNS (`checkdnsrr`, `dns_get_record`),
  `setcookie()`, `headers_sent()`, `header()` and `header_remove()` are stubbed
  in the plugin namespaces that call them (`header()` lines land in
  `Stubs::$headers`, for the Block_Page headers)
  (`tests/phpunit/includes/stubs/`); add a stub when code in another namespace
  starts calling a network or header function.
- **Versions:** `tests/phpunit/versions.env` pins the WordPress versions
  tested (`WP_LATEST`, `WP_MIN`), their checksums, the test library versions
  and `PHP_MATRIX`. For a new WordPress release: update the pins and
  `wp-phpunit/wp-phpunit` in `composer.json`, run `composer test:wp`, then
  bump `Tested up to`.

### Playwright (e2e, accessibility, visual)

Browser tests live in `tests/e2e/` (specs, page objects, the test mu-plugin,
the runner in `tests/e2e/bin/`). They are **not** part of `composer check` or
the pre-push hook (they need Docker or the Local sites and take minutes);
they are required before a PR is opened and their summary goes in the PR.

```bash
nvm use                          # Node 22 (.nvmrc); the runner refuses older Node
npm ci && npx playwright install chromium   # or: composer e2e:install
npm run env:start                # wp-env single site, http://localhost:8900
npm run env:start:ms             # wp-env subdirectory network, http://localhost:8910
npm run test:e2e:wp-env          # everything on both wp-env sites (latest WordPress)
npm run test:e2e:wp-env:min      # the same on the minimum WordPress, then back to latest
npm run test:e2e:matrix          # both wp-env sites on latest, then on the minimum, then back
npm run test:e2e                 # both Local sites (after npm run e2e:setup:local, section 6)
npm run test:a11y                # accessibility only; test:visual / test:visual:update for baselines
npm run test:e2e:report          # print the summary of the last run again
npm run env:stop                 # stop both wp-env sites
```

- Composer delegates for convenience: `composer e2e:install`, `test:e2e`,
  `test:e2e:wp-env`, `test:e2e:wp-env:min`, `test:e2e:local`,
  `test:e2e:network`, `test:a11y`, `test:visual`.
- **Projects:** `setup` (logs every role in through the real `wp-login.php`
  form), `functional`, `a11y`, `visual`, `destructive` (uninstall, after the
  rest). One worker per target; the two wp-env targets run in parallel.
  The `@single-only` and `@multisite` tags pick the targets. Ctrl-C stops
  the run but still switches wp-env back to the latest WordPress after a
  min run (a second Ctrl-C exits at once).
- **Output:** `artifacts/e2e/<timestamp>-<sha>/<target>/` (HTML report,
  traces, `summary.json`, `summary.md`, `gallery/index.html`) and
  `artifacts/e2e/latest`. The last line printed is always
  `E2E RESULT: PASS|FAIL …`; the exit code matches. **Done** includes pasting
  the run's combined `summary.md` into the PR (targets, counts, known defects
  still reproducing, accessibility per screen, blocked external requests).
- **Test-only mu-plugin** (`tests/e2e/mu-plugins/zero-spam-e2e.php`, linted
  by `composer lint:tests`): inert unless `ZEROSPAM_E2E_TOKEN` is defined.
  While its stubs are active it blocks every outgoing HTTP request (canned
  answers for Zero Spam's services and WordPress.org update checks, "no
  updates" for core, plugins and themes); see section 6 for when that is.
  For requests carrying the token it uses the `X-ZeroSpam-E2E-IP` header as
  the visitor IP, records the plugin's PHP notices, warnings, deprecations,
  fatal errors and `_doing_it_wrong()` calls (they fail the test), and offers
  REST routes under `zero-spam-e2e/v1` for resets, seeding and inspection.
  **Only TEST-NET addresses** (192.0.2.0/24, 198.51.100.0/24,
  203.0.113.0/24, 2001:db8::/32) are accepted as the fake IP, by `/block`
  and by `/seed-log`; anything else is refused with a 400, so a test can
  never block your own IP. Its own state is prefixed `zs_e2e_` so the
  uninstall test never mistakes it for plugin data. `/ping` returns the run
  marker the runner writes to the git-ignored `tests/e2e/.run-marker`, and
  the preflight refuses a site that does not return it (another checkout's
  wp-env on the same port, or a Local site loading another copy).
  Its canned zerospam.org answers: a valid Business license for any key
  (`get-license`), an empty `v3/query` result in the shape the module reads,
  and eight fixed articles for the news feed. Stop Forum Spam lists nothing except a
  username or email containing `e2esfslisted` or `e2e-sfs-listed` and the IP
  198.51.100.66 (the plugin never sends usernames; a listed one must still
  register). `/reset` also clears every
  user's `zerospam_ui` (6.0 preferences) and the cached news, and takes
  `level=enhanced` (saves the key `e2e-license` and turns Enhanced
  Protection on); `/ui-prefs` merges preferences for the current user;
  `/first-run` puts the site in a first-run state (`mode` fresh: no
  settings and setup pending; provisioned: the same with settings written
  straight to the options; upgraded: `zerospam_whats_new` set; none);
  `/news` (`down`) makes the zerospam.org feed fail until the next reset.
  A reset (and `/first-run` fresh or provisioned) that cannot empty a table
  (`TRUNCATE`, or the `DELETE` of TEST-NET rows on a Local network) answers
  500 `zs_e2e_reset_failed` naming the table and the database's error (the
  statement runs with wpdb's error display off: under `WP_DEBUG` its HTML
  would send a 200 and break the JSON first), and `ZsApi.call()` throws "the site was NOT reset" with that message, so a
  full Docker disk stops the run at the reset instead of leaving rows that
  fail unrelated tests later. The Local snapshot restore (`POST
  /snapshot`) stops at the first `CREATE`, `TRUNCATE` or `INSERT` the
  database refuses and answers 500 `zs_e2e_restore_failed` naming the table
  (earlier tables restored, later ones untouched); the restore teardown
  fails with that message and the path of the kept `snapshot.json`.
  `tests/phpunit/integration/test-e2e-mu-plugin.php` loads the mu-plugin in
  PHPUnit and forces each failure through the `query` filter.
- **Uninstall** always runs `wp plugin uninstall zero-spam --skip-delete`;
  the plugin directory is this repository. The CLI helpers
  (`tests/e2e/support/cli-guard.cjs`, shared by the runner scripts and the
  Playwright helpers) refuse `plugin delete` and `plugin uninstall` (with or
  without `--all`) without `--skip-delete`, also inside shell scripts run in
  a wp-env container. On Local it only runs with `E2E_ALLOW_DESTRUCTIVE=1`.
  Every Local run snapshots first and restores at the end: every site's
  plugin options with their autoload values (`zerospam_blocked_email_domains`
  stays non-autoloaded), `users_can_register` and `default_role`, the error
  log, the network's plugin options, and every `wpzerospam_*` table of the
  install with its schema (uninstall drops them; restore recreates them). A
  table above 50,000 rows stops the run before it starts instead of being
  saved in part. The network reset empties `wpzerospam_network_audit`,
  `wpzerospam_network_blocked` and `wpzerospam_network_templates` on wp-env
  only; a Local network keeps its audit history and loses only the
  TEST-NET network blocks and the `e2e-` templates the tests made.
- **Known defects:** a confirmed bug gets a test that asserts the correct
  behaviour, marked `test.fail( true, '<reason, AGENTS.md §8>' )`; the run
  stays green while the bug exists and fails once it is fixed ("Fixed (remove
  test.fail)" in the summary), which forces the marker's removal. Check that
  a new expected failure fails for the documented reason, not a harness error.
- **Accessibility policy** (`tests/e2e/support/a11y.ts`): axe-core with the
  WCAG 2.0–2.2 A/AA, AAA and best-practice tags. A critical or serious A/AA
  violation fails the run unless it is in `tests/e2e/a11y/allowlist.json`;
  moderate and minor, AAA-only, best-practice and "needs manual review"
  results are reported only. Every allowlist entry needs a real reason (empty
  or TODO fails the run); `kind: "debt"` (plugin markup) also needs an issue,
  `kind: "external"` (WordPress core or third-party markup) a reason. An entry
  with `target: "*"` covers every node of its rule on its screen, so it needs
  a `count` (the nodes it covered when recorded; only `external` entries may
  omit it): more matching nodes fail the run, fewer print "lower the count"
  (and list it in the summary). An entry that no longer matches fails the
  run, so the list only shrinks: fixing debt means lowering counts or
  deleting entries in the same PR. Entries have no per-target field; a
  screen's `sites` already limits where it runs. `E2E_A11Y_BASELINE=1`
  writes proposed entries to `artifacts/` instead of failing and accepts
  entries without a count; each entry's matched node count is in
  `summary.json` (`a11y[].allowlistUsage`).
- **Visual baselines** (`tests/e2e/__screenshots__/`, committed): element
  screenshots recorded on wp-env with the latest WordPress only (single site
  for shared screens, the network for network screens), 1280px plus 782px
  for key screens, with dates, counts, charts and the map masked or hidden
  (`tests/e2e/support/visual.css`). Other targets only write the gallery.
  Transparent text and a mask still take up the text's width, so hidden
  text can still move what is around it. A table with `table-layout: auto`
  moves its columns when a hidden date changes: in a baseline, the Rules
  tables' Date and Starts cells take one fixed text in `visual.css`, and Ends
  keeps its text because seeds never vary it ("Never" or a fixed date). A real
  change in a date's width is deliberately invisible to these baselines.
  (Activity's table is fixed-layout; Network audit's date column has a fixed
  width.) Keep the fixed text close to a real date, or a baseline can show a
  layout the page never has. The Overview's Busiest day gains a year in early
  January, so it stays on one line in baselines too. To test a baseline
  against the date, run it with the WordPress container's clock moved
  (libfaketime through `/etc/ld.so.preload`) and the browser's `Date` moved by
  the same amount, because the widget's relative times read the browser's
  clock; include January 1.
  Update them only with `npm run test:visual:update`, in a commit of its own,
  with Playwright's expected/actual/diff images in the PR. They are recorded
  and compared on macOS only (`-darwin`; other platforms only write the
  gallery); re-record after a macOS upgrade changes font rendering. Budget
  15 MB in total: above it the run fails. The summary warns about images
  over 300 KB.
- **Screens** are listed once in `tests/e2e/support/screens.ts` (smoke crawl,
  accessibility, visual, gallery). A settings section that lands on an
  area tab without a screen fails `settings-v6.spec.ts` ("every area and
  tab … has a screen"). `specs/legacy-redirects.spec.ts` follows the 5.x
  addresses through their redirects. Screens use the `AREA(
  area, tab, extra )` path helper, `theme: 'both'` (each gets a `-dark` twin
  scanned under prefers-color-scheme dark; only screens with `visual.dark`
  keep a dark baseline) and `level: 'enhanced'` where the license matters
  (set before the page opens; the next state reset undoes it). The e2e
  context runs with reduced motion; `specs/admin-v6.spec.ts` covers the
  shell's keyboard paths and measures an idle Overview's main-thread time
  (Chrome DevTools Protocol TaskDuration over 10 s: at most 0.3 s animated,
  0.05 s reduced). `specs/activity.spec.ts` covers the Activity area
  (no requests on load, filters, sorting, the drawer's focus paths, Undo,
  the stored-XSS fixture through the mu-plugin's `seed-log` `data`
  argument, cards at 375px, the live bar, Reports).

## 6. Local environment

| Site | URL | Purpose |
|---|---|---|
| `~/Local Sites/wordpress-zero-spam` | http://wordpress-zero-spam.local/ | Single-site development. This repo is `wp-content/plugins/zero-spam` there. |
| `~/Local Sites/zero-spam-network` | http://zero-spam-network.local/ | Subdirectory multisite for network testing. |
| `~/Local Sites/zero-spam` | https://zerospam.local/ | Local copy of zerospam.org (separate repos; out of scope here). |

- Sites run under LocalWP. WP-CLI needs Local's MySQL socket:
  `php -d mysqli.default_socket="$HOME/Library/Application Support/Local/run/<site-id>/mysql/mysqld.sock" $(which wp) …`
  from the site's `app/public`. The site id is the directory under
  `~/Library/Application Support/Local/run/` whose `mysql/` matches the site.
- Keep WordPress current on all three sites; `Tested up to` must be earned.
- The PHPUnit suite does not use Local's MySQL. It needs Homebrew MySQL on
  `127.0.0.1` (`brew services start mysql`; user `root`, no password;
  override with `WP_TESTS_DB_HOST`, `WP_TESTS_DB_USER`,
  `WP_TESTS_DB_PASSWORD`). `bin/test.sh` checks the connection first.
- `--php=8.4` resolves to Homebrew PHP; `--php=8.2` to the newest LocalWP
  PHP 8.2 binary, which has no `php.ini` (the script passes
  `memory_limit=512M`).
- WordPress cores and the test library for the minimum version are downloaded
  once, checksum-verified, into `~/Library/Caches/zero-spam-tests/`
  (override with `ZEROSPAM_TESTS_CACHE`). Delete a directory there to force a
  fresh download. Those are shared by every checkout and only read. The
  test WordPress loads plugins from `plugins-<checkout-id>/` there, where
  `bin/test.sh` links `zero-spam` to the current checkout, so the suite
  works from a checkout with any directory name and never sees the Local
  site's other plugins, and writes its files to `content-<checkout-id>/`
  (section 5, Files a run writes). Old `plugins-*` and `content-*`
  directories of removed worktrees can be deleted.
- The plugin's email checks reject `.test` addresses; use `@example.com` in
  test data.
- **Previewing a branch on the Local site:** the single-site Local plugin
  folder *is* the main checkout, normally on `develop`, so merged work shows
  there after `git pull`. To preview an unmerged branch, run
  `git fetch origin <branch> && git checkout --detach origin/<branch> && composer install`
  in the main checkout, then hard-refresh the browser: admin assets are
  versioned by `ZEROSPAM_VERSION`, so the browser keeps the old CSS/JS until
  the version changes (unless the site defines `SCRIPT_DEBUG`, which versions
  them by file time). Afterwards run `git checkout develop && composer install`.
  Never switch it while `composer check` or the pre-push hook is running
  there. Agents work in their own worktree and never rely on the main
  checkout's branch.

### e2e environments

- **Node 22** (`.nvmrc`; `nvm use`; `engines` `^22`): `@wordpress/env` 12
  needs 22.13+ and `@wordpress/e2e-test-utils-playwright` 22.19+. The
  front-end build gives byte-identical output on 22.19 and 22.23
  (`@wordpress/scripts` 36 declares 22.22.2+, which only makes npm warn).
- **wp-env** (Docker Desktop): `.wp-env.json` serves the single site on port
  **8900**, `.wp-env.multisite.json` the subdirectory network on **8910**
  (8888 is taken by another project on the maintainer's Mac). Each config is
  its own Docker Compose project. `afterStart`
  (`tests/e2e/bin/wp-env-after-start.mjs`) activates the plugin and creates
  `e2eadmin` (super admin on the network), `e2eeditor`, `e2eauthor`, on the
  network `/site2/` and `e2esiteadmin` (administrator of `/site2/` only), and
  the "E2E comments" post. The checkout is mapped to
  `wp-content/plugins/zero-spam` whatever its directory name. The pinned
  WordPress versions are in `tests/e2e/wp-versions.json`
  (`npm run env:core:min` / `env:core:latest` switch). Never run
  `wp-env destroy` or `stop` for other configs than these two.
  Both configs define `ZEROSPAM_RESCUE_KEY`, so the accessibility scans and
  visual baselines only ever see the Rescue Mode card's "Active" state; the
  "Rescue key not set" state is covered by PHPUnit only (known e2e gap).
- **Local targets** need a one-off set-up that changes the Local sites
  (approve it first). The network site's `wp-content/plugins/zero-spam` is a
  symlink to the single-site checkout (since 2026-10-22), so both Local
  sites run the main checkout and show `develop` after `git pull` (the
  preflight still checks that the site loads this checkout). Then
  `npm run e2e:setup:local` (add `-- --rescue` to test rescue mode). That
  asks first, then adds a `ZEROSPAM_E2E_TOKEN` constant (and with `--rescue`
  a `ZEROSPAM_RESCUE_KEY`) to both `wp-config.php` files (`wp config set`),
  symlinks the test mu-plugin into each site's `wp-content/mu-plugins/`,
  creates `e2eadmin`, `e2eeditor` and on the network `e2esiteadmin`
  (administrator of `/test-site-1/`) with random passwords passed to WP-CLI
  on stdin (`--prompt=user_pass`), the "E2E comments" post, sets
  `users_can_register=1` on the single site, and writes the git-ignored
  `tests/e2e/.env`. A constant a site already had is never overwritten (its
  value is used); `.env` records which constants setup created
  (`E2E_LOCAL_CREATED_CONSTANTS`, `E2E_NETWORK_CREATED_CONSTANTS`) and
  `npm run e2e:teardown:local` removes only those while undoing the rest.
  Local's WP-CLI runs on Local's PHP 8.2 with
  `-d mysqli.default_socket=<socket> /opt/homebrew/bin/wp --skip-packages`.
- **When the mu-plugin stubs outgoing HTTP:** on every request that carries
  the token; on wp-env always (`ZEROSPAM_E2E_DISPOSABLE` in `.wp-env*.json`);
  on a Local site only while a run is in progress: the `setup` project sets
  the `zs_e2e_run_active` option (site option on the network) to an expiry
  three hours ahead and the `restore` teardown deletes it. Outside a run
  your own browsing of a Local site, its cron and its update checks reach
  WordPress.org and Zero Spam's services as usual. If a run is killed before
  its teardown, the stubs stop when the mark expires (or delete the option).
- The preflight (`tests/e2e/bin/preflight.mjs`) checks Node, Docker or the
  Local site and socket, the mu-plugin, the plugin version and path, the run
  marker (that the site loads this checkout), the WordPress version and DNS
  for `example.com`, and stops with one line saying what to do.

## 7. Working with the maintainer

- Never assume or guess. When anything is unclear, ask **one question at a
  time, with a recommendation**, and wait. Present suggestions the same way.
- For multi-file changes, refactors, settings or multisite work, and anything
  release-impacting: present the plan (files, patterns found, steps, risks,
  acceptance criteria) and get approval before editing.
- Outward-facing actions need explicit approval each time: merging to `main`,
  tagging, SVN commits, WordPress.org changes, vulnerability-program
  submissions, anything that posts or emails. Claude Code runs these steps
  itself and stops at the prompt for that approval (section 3, Guardrails).
- When reviewing or touching code, also report nearby cleanup, performance,
  security and bug opportunities, each as its own suggestion.
- Report outcomes faithfully: failing checks with their output, skipped steps
  as skipped.

## 8. Known debt and pitfalls (November 2026, 6.0.0)

- WPCS backlog: 0 errors / 0 warnings since the 6.0 cutover (PR 13; 44 / 54
  in 18 files before it, 143 / 172 in 32 files at 5.7.14, 293 / 292 in 52
  at 5.7.13): keep `composer lint` clean. PHPStan level 5 baseline: 38
  findings in 33 entries after 6.0.1 session 2 (48 in 39 after the cutover, 81 in 53 after PR 9, 135 in 93
  at 5.7.14, 144 in 99 at 5.7.13), with no unmatched entries; shrink it
  file by file with tests, not in one sweep. `phpcs.xml.dist` excludes
  `.claude/` (agent worktrees hold full plugin copies), `artifacts/` and
  `build/`; `composer compat` runs the `phpcs.compat.xml.dist` ruleset with the
  same exclusions, relative, so it still scans a checkout that itself lives
  under `.claude/worktrees/` (a `--ignore=*/.claude/*` on the command line
  matched the worktree's own path and scanned nothing).
- Fixed in 5.7.13 (tests now in the gate): the multisite locked-settings UI
  and site-save rule (locked keys are never stored; a saved value equal to the
  network value follows the network; REST returns 403 `rest_setting_locked`
  and WP-CLI warns and exits non-zero on locked keys), the `uninstall.php`
  cleanup, the
  detection-log table (pagination, filtered count, `prepare()` notice, region
  sort, lost type filter, bulk-delete capability), the Security module's
  cross-wired settings, the unprotected `.htaccess` refresh (now an
  `admin_post` action), the Stop Forum Spam cache group, `DB::log()` pruning,
  the never-loaded Elementor Pro module, the login cookie guard, and the
  1970 end date on permanent blocks.
- Fixed in 5.7.14 (tests in the gate): the client IP behind CDNs and proxies
  (`CF-Connecting-IP` / `X-Forwarded-For` read only from Cloudflare or the
  Trusted Proxy IPs setting, `zerospam_trusted_proxies` with CIDR, #430);
  logins refused on lapsed David Walsh keys, including WPMU DEV Defender Pro
  and other two-step logins (#429); lockouts without a way back in (emailed
  rescue link and saved administrator addresses, #432); network-screen
  textarea settings losing their newlines (#430); IPv6 matching in the IP
  Whitelist and blocked IPs (canonical form, IPv4-mapped addresses, #430);
  `Settings::get_settings()` registering `rescue_mode` after the
  `zerospam_settings` filter (missing from the first call, invisible to
  filters); and, from #433, keyboard-accessible settings switches, a
  `prefers-reduced-motion` rule and button contrast.
- Confirmed defects awaiting a fix (each gets its own PR with a failing-first
  test tagged `@group known-defect`, run with `composer test:defects`):
  - Subsites rarely followed the network's IP Allowlist: 5.x saves and
    Recommended settings stored `ip_whitelist` (`false` or `''`) on the
    site, and a stored value is a site override. Decided by Ben
    (2026-11-02): migration `v6_allowlist_follows_network` removes a stored
    empty IP Allowlist on every site of a network once (lists with entries
    stay; the precedence is unchanged). `Settings::auto_configure()` stores
    only settings with a `recommended` value (and keeps what a site already
    stores), so applying the recommended settings no longer makes them site
    overrides again (`test-auto-configure-network.php`).
- Fixed by the 6.0 cutover (PR 13), with the 5.x screens: the blocked
  table's bulk delete, capability check and location search; the Log
  table's N+1 query and page past the end; the block modal's focus; the
  header logo's 320px overflow, images without `alt`, unlabelled controls,
  the Facebook iframe title, the `#ff2929` link contrast and the promo
  notice's contrast (the a11y allowlist is empty: keep it so); the settings
  row `label_for` mismatch; the network page's native checkboxes; the
  admin.css/SCSS drift; the API monitoring notice's links; the 🔓 emoji;
  Chart.js from a CDN, the Twitter script and Facebook iframe and the
  dashboard loading every log row; `Settings::update_blocked_email_domains()`
  rewriting `zero-spam-settings` (it writes only the domains option now,
  as the REST action; WP-CLI uses it); secrets in clear in the network
  page's AJAX export and comparison and in `wp zerospam network-settings
  export|list|compare|overrides` (masked or left out); loopback and
  unspecified addresses as blocks (`rules/blocks` and `rules/blocks/bulk`
  refuse them as the network page does; private ranges stay allowed).
- The 5.x AJAX actions and admin-post/admin-action handlers are deprecated
  shims (`Includes\Legacy_Endpoints`, run the REST routes
  through `rest_do_request()`); remove them, and the `zerospam-action`
  shims in `Legacy_Redirects`, in 7.0 (postponed from 6.2 in 6.1.1: nothing in the plugin uses them, but custom code on a site may). `Core\Deprecated_Hooks` lists the
  5.x screens' hooks until 7.0; it checks for callbacks once, on
  `admin_init`, so one added later in the request (or only on the front
  end) gets no notice. Left as it is (review of #463). The 5.x options of removed notices
  (`zerospam_api_monitoring_notice_dismissed`,
  `zerospam_show_settings_review_notice`, `zerospam_activation_time`, user
  meta `zerospam_promo_dismissed`, `zerospam_shared_ip_warning_dismissed`)
  are left for a downgrade and removed by uninstall.
- 6.0 Overview data (PR 4): "caught by the Zero Spam network" is derived
  from the log (`Stats_Controller::network_only_sql()`: `blocked` rows whose
  `failed` is `zero_spam`, or whose reason starts with the 5.x "High
  Confidence Score:" sentence in English, the site language or the user's
  language); a visitor the network blocks on several requests counts once
  per blocked request, like every other detection, and a row logged in a
  third language before 6.0 is not counted. Still missing: the API reports no
  renewal date (`License_Status` renewal.date is always null), so the renewal
  reminder never shows; all-time totals are not kept, so the milestone counts
  the last 30 days (a lifetime counter is a follow-up).
- Network settings live in `zerospam_network_settings` only. The 5.x REST
  option `zero-spam-network-zerospam` is merged into it once per network
  (migration `v6_network_store`, guarded by the site option
  `zerospam_network_completed_migrations`) and kept, unread and unwritten,
  for a downgrade; remove it, and `zerospam_backup_5x`, in 6.1.
- Fixed in PR 9 (tests in the gate): an empty network value reads "(none)"
  on subsites instead of an empty box; network
  statistics label a site Enhanced only when its license validates
  (`License_Status::site_level()`, from the cached answer, no API request);
  locking a secret the network does not set no longer copies the main
  site's key to every site, and unlocking a key the network does not set no
  longer creates a network value; the built-in templates use real keys
  (`v6_template_orphans` removed the 18 orphan keys); the `{key}` route of
  `network-settings` no longer swallows `audit`, `export`, `import`,
  `templates`, `status`, `compare` and `apply-all`; the blocked table's
  `key_type` enum no longer differs from what dbDelta reads (it re-ran an
  ALTER on every DB version bump).
- Admin CSS (6.0.1): every area's built CSS is the same file
  (`styles/index.css`), so every page enqueues one of them,
  `Admin_App::STYLES_ENTRY`, under `Admin_App::STYLES_HANDLE`, versioned by
  its content: cached once for all pages and across releases that do not
  change it (`test_area_stylesheets_are_identical` fails if they differ).
  Splitting the CSS per area (next entries) means enqueueing each area's own
  file again.
- Network page (PR 9) limits and follow-ups: the overview's site-change
  counts, the statistics and the multi-site attackers read at most 1,000
  sites (the page says so when a network has more); network-wide blocks
  are single addresses (no CIDR, like site blocks) and are enforced by the
  PHP check only, also in an .htaccess block mode (they are not written to
  .htaccess); a network value can be changed but not removed from the new
  page; "Apply to all sites" now means
  "sites follow the network again" (`apply-all` mode `follow` removes their
  own values of unlocked network settings) instead of copying network
  values into every site, which stopped later network defaults from
  reaching them (the `all`, `locked_only` and `defaults_only` modes are
  unchanged for REST callers); settings change
  emails are still sent synchronously, one
  per affected site, in the request that changed the setting; the
  Activity drawer does not say when an address is blocked by the network
  (only Rules and the block drawer do).
- Setting titles are sentence case since 6.0.1 (product and feature names
  keep their capitals: WordPress, Stop Forum Spam, Enhanced Protection, IP
  Allowlist, Usage Data Sharing, Rescue Mode, Contact Form 7 …). Write new
  titles the same way. The shared field renderer still hides a row title
  that repeats its card's title (`cardTitle`).
- API alerts (6.0.1): quota alerts once per quota period; other alerts once
  per type every 24 hours, or every 6 hours when critical. The quota check
  and the alert email's "Queries used" read one report,
  `API_Usage_Tracker::quota_snapshot()` (the latest of the quota period, or
  of today without a Quota Reset Date), never the day's `MAX()` columns,
  which come from different reports. The network quota alert still reads
  `get_network_usage_stats()` (`MAX()` across sites). Refused lookups
  (`exceeded_requests`, `subscription_inactive`) are `api_call` rows with
  that word in `error_message`; the spike check counts answered lookups only,
  against the 7 days before today, and needs lookups on 3 of them. On a
  quota period's first day the quota alert's throttle lasts that day only.
- `.htaccess` on a network (6.0.1): only the main site writes it
  (`Utilities::refresh_htaccess()` returns false on a subsite); every site
  blocks in PHP whatever its IP block method.
- `DavidWalsh::validate_token()` caches accepted tokens in a function-level
  `static $accepted`, which tests cannot reset; use a fresh token per test.
- The `zerospam_blacklist` table is defined but never created.
- `Utilities::detection_title()` (with `zerospam_detection_title`) and
  `Utilities::country_flag_url()` are deprecated since 6.0.1; remove them
  in 7.0.0.
- A 5.x multi-network install moves every audit entry and custom template
  to the main network on the DB 1.6 upgrade (`DB::upgrade_network_tables()`,
  `UPDATE IGNORE`: a template whose slug the main network already has stays
  at `network_id` 0, unreachable; only rows inserted outside the plugin can
  collide). Say so in the 6.0.0 release notes.
- The WordPress.org readme validator reports a fatal error for the name "Zero Spam for WordPress" (restricted term "wordpress"). The name predates the rule, every release has been accepted with it, and Ben decided to keep it (2026-11-03): do not rename the plugin header or readme title to clear it.
- Release pitfall: in March 2026 a release shipped as 5.5.8 instead of 5.7.8.
  `composer version:check` exists because of it.
- Multi-network: the 6.0 network page, its REST routes, `Network_Report`,
  `Network_Blocks`, `Network_Settings_Manager` and the settings change emails
  stay on the current network (`Network_Report::active_site_args()`,
  `is_on_network()`, `only_on_network()`), and network caches are per network
  (`Network_Settings::network_key()`: under a persistent object cache core
  keys site transients by name alone). Tests use a real second network:
  `create_network_with_site()`, `on_network()` in `TestCase`. Audit entries
  and custom templates carry `network_id` (DB 1.6; rows from before it go to
  `get_main_network_id()` in `DB::upgrade_network_tables()`, and a template
  slug is unique per network; built-in templates are on every network; another
  network's slug answers 404). `Apply` still reaches archived and spam sites of
  the same network, as in 5.x. Still not scoped:
  - `wp zerospam` network commands' site lists, `Stats_Aggregator` and
    `API_Usage_Alerts` read every network (their writes through the manager
    and templates are guarded).
  A development copy that ran DB 1.5 keeps an extra unique `user_ip` key on
  `wpzerospam_network_blocked` (dbDelta never drops one), which refuses one
  address on a second network on those copies only.
  A development copy that already ran DB 1.6 before audit and templates got
  `network_id` (the PR's commits up to 7342b62) does not upgrade by itself: set
  `zerospam_db_version` back to 1.5 on each site once.
- `GET network-settings/{key}` counts sites through
  `Network_Settings::get_application_status()`: one `switch_to_blog()` and
  option read per site (no registry build since 6.0.1); `Network_Report`
  reads them in chunks and could serve it instead. `Network_Settings` adds
  its hooks once per request (`$hooked`), however many instances exist.
- Blocked email domains (#404): a visitor's page view reads the list neither
  from the site's own option nor, on a network, from
  `zerospam_network_settings`: the network settings cache leaves each list's
  value in the store (`Network_Settings::without_lists()`, marked
  `VALUE_IN_STORE`; read it with `list_value()` or `get_network_settings()`,
  never by reading the store on a per-request path), and a form reads and
  parses the list once per request. On a network, a site's own list
  (`zerospam_blocked_email_domains`) overrides an unlocked network list
  since 6.0.1, as every other unlocked setting does (Ben, 2026-11-12;
  `Network_Settings::own_list()`); an empty or whitespace-only stored
  list, or one identical to the network's, does not count, so the site keeps
  the network's. Apply `follow`/`all` and `reset_site()` delete a site's own
  list (Apply never copies a list into a site), and `is_using_default()`
  compares lists by `MD5()` in the database, never loading them. The network page's override counts
  (`Network_Report`) read only `zero-spam-{module}` options, so they do not
  count a site's own list (reading every site's list would cost up to
  1.1 MB each). `ip_whitelist` and `allowed_words` stay in the autoloaded
  `zero-spam-settings` (3,000 addresses are 32 KB; the 100,000 a list may hold
  are 1.4 MB). `zerospam_settings_audit` keeps a list's old and new
  values summarised above 2 KB (`Settings_Controller::AUDIT_VALUE_MAX_BYTES`)
  and stays under 256 KB (`AUDIT_MAX_BYTES`), oldest entries dropped first.
- Rules lockout questions (6.0.1): creating or changing a site block of
  the administrator's own address, or of a location their address is in
  (`Utilities::geolocation()`), answers 409 `rest_would_lock_out` unless
  `confirm: true` (`Rules_Controller::lockout_question()`), and nothing is
  asked while the address is on the no-lockout list or the IP Allowlist,
  or when an edit keeps the block's address or location. `rules/blocks/bulk`
  never blocks the administrator's own address (it is listed in `invalid`).
  Every lock-out question puts focus on its safe answer ("Don't block" or
  Cancel, described by the question; `Confirm` in `network/parts.js` takes
  `safe`), never on the button that locks the administrator out (Ben,
  2026-11-12).
  A block's reason is stored entity-encoded and answered decoded
  (`Rules_Controller::reason_text()`): plain text, which clients escape.
- Activity's switch at 1,200px keeps focus (6.0.1), as Rules does: every
  log control carries `data-zs-ctl` (rows `data-zs-row`); `log.js` notes the
  focused one in `useMedia()`'s before-change callback and asks
  `useFocusAfterRender()` for its twin (`app/row-focus.js`:
  `rowControlOf()`, `findControl()`, shared with Rules); its drawers return
  by entry id.
- Follow-up (6.0 admin build): split the area CSS per entry point. Every
  `admin-{area}.css` is still all of `styles/index.css` (the same file under
  seven URLs, so pages cannot share a cached copy). `settings.css` and
  `protection.css` are only used by their own areas and can move into their
  entries; `overview.css`, `activity.css`, `rules.css`, `areas.css` and
  `app/fields/fields.css` hold rules other areas or the shared drawers use
  (`.zs-legend`, `.zs-wk-*`, `.zs-newbar`, `.zs-cards`, `.zs-pcard`, `.zs-dh`,
  `.zs-netnote` …), so moving them changes the cascade and needs the visual
  baselines re-checked on every area.
- 6.0 area baselines (policy since PR 5): capture `.zs-areabody` only (the
  shell is covered by the Overview baselines), 782px for one key screen per
  area, one dark 1280px screen per area, 8–10 seeded rows (a screen's own
  `before`), table and card text hidden by `tests/e2e/support/visual.css`.
  Rules is cards at 1280px and 782px, so its block tables have baselines of
  their own at 1,440px (`v6-rules-ips-table`, `v6-rules-locations-table`).
