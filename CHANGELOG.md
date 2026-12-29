# Changelog

The `readme.txt` changelog (shown on WordPress.org) carries only the current minor series. This file carries the full release history, newest first.

## v6.1.1

- **fix(ip):** no "untrusted proxy" warning where the server already puts the visitor's address in `REMOTE_ADDR` and a CDN still sends forwarding headers, as Hostinger does with its CDN. `User::get_ip()` is unchanged: it used `REMOTE_ADDR` there before, and no header from an unknown source is trusted.
  - **How it is told apart.** The new `User::source()` answers `none`, `cloudflare`, `trusted_proxy`, `restored`, `untrusted_proxy` or `direct`. `restored` needs a public `REMOTE_ADDR` that is not a trusted proxy, and forwarding headers that name that address and no other public one. It only describes the setup and never chooses an address. The Overview, "Test my protection" and the system report all use it.
  - **Also fixed there.** The shared-IP warning stays away when the administrator's address differs from the one in the log.
  - **Unchanged.** The administrator's address is still not saved as a no-lockout address by itself behind an unknown proxy. The headers cannot prove whose address it is.
  - **Copy.** The warning that remains, for a header naming another address, says how to check whether the address shown is your own. The Trusted proxy IPs setting no longer names Hostinger CDN as an address to add.
- **feat(setup):** `Core\Admin\Setup_Notice` tells administrators when Zero Spam is active, stores no settings and has its spam checks off. This covers sites activated in bulk or network-wide before 6.1.0, and sites whose setup was never opened.
  - **Where.** The Dashboard, the Plugins screen and the Zero Spam screens except the Overview. The Network Admin has its own notice, only while neither the network nor any site stores a Zero Spam setting.
  - **What it does.** "Turn on recommended checks" applies what a bulk or network activation applies since 6.1.0, and a network-wide change is written to the audit log with the user. Enhanced Protection, Project Honeypot, Stop Forum Spam and data sharing stay off. Nothing changes without the button, and no email is sent.
  - **Dismissing** covers the site (`zerospam_dismissed_notices`, `setup`) or the network (`zerospam_network_setup_dismissed`), for every administrator.
- **fix(multisite):** deleting a site drops its `wpzerospam_log` and `wpzerospam_blocked` tables, and the 4.x blacklist table, through `wpmu_drop_tables`. The main site's tables and the network's are never in the list. WordPress asks only where Zero Spam is loaded, and tables left by sites deleted earlier stay.
- **fix(sharing):** a checkout refused for the Zero Spam score alone is not reported to zerospam.org, because the report would raise the score it came from. `share_detection()` skips it, and one queued by an earlier version is dropped. Refusals by the site's own checks are still reported.
- **chore(deprecated):** the 5.x admin AJAX actions, form handlers and settings links stay until 7.0.0 instead of 6.2.0. Nothing in the plugin uses them, but custom code on a site may. They now go together with the 5.x screens' hooks.

## v6.1.0

- **feat(comments):** detected comments are saved in WordPress's spam folder instead of being refused.
  - **Setting.** `comment_spam_folder` ("Keep detected comments in the spam folder"), on unless turned off, also on updated sites. Off brings back the 403 block page and saves nothing. Logging and sharing are the same either way.
  - **Holding.** The comment gets the status `spam` through `pre_comment_approved` and the failed checks in the comment meta `_zerospam_held`. WordPress sends no email for spam. The status WordPress would have given it is kept in core's `_wp_trash_meta_status`, so "Not Spam" publishes it, or leaves it pending where the site's own rules ask for approval. Restored without a moderator, as another anti-spam plugin can do, it is always pending.
  - **The commenter** gets a 200 page that says the comment is waiting for a check (new Block_Page template `comment-held`).
  - **A second try.** The same comment sent again is accepted when it passes the checks, and replaces the held copy. Detected again, it is a duplicate as before.
  - **Signed-in users.** A comment sent over XML-RPC by a signed-in user is no longer checked, as comments of signed-in users on the site never were.
  - **Review.** The spam list has a column with the reason in plain words.
  - **Counting.** Each held comment restored by a moderator counts once, in total and per failed check, in the non-autoloaded options `zerospam_not_spam_comment` and `zerospam_not_spam_comment_{check}`. Nothing is sent.
  - **Expiry.** Held comments are kept for up to 30 days and deleted on core's daily `wp_scheduled_delete`, which itself never deletes spam. Other spam is never touched.
  - **Floods.** At most 100 comments are held in 24 hours, none longer than 20,000 bytes; the rest get the block page.
  - **Privacy.** WordPress's personal data export and erasure leave spam out, so Zero Spam adds the comments it holds to both.
  - Uninstall removes the counts and the marks. Comments still in the spam folder stay, as ordinary spam.
- **fix(setup):** a bulk activation on the Plugins screen and a network activation turn the recommended checks on. Both skip first-run setup, so every check stayed off until someone opened Zero Spam. `Onboarding::on_activation()` now leaves a flag, and `Onboarding::apply_recommended()` (`init`, priority 20, one request at a time) acts on it at the next page load, when every module has registered its settings.
  - **Bulk.** The site gets what "Skip setup" applies, without the two services below. A setting the network has set stays the network's. A site that stores any Zero Spam setting is left alone.
  - **Network.** The recommended switches are stored once, as network defaults without a lock, so sites added later follow them too. Only on a network where neither the network nor any site stores a Zero Spam setting, and with at most 1,000 sites; a site that only has a list of blocked email domains counts as new. No email goes to the sites, and the audit log has one automatic entry.
  - **Not turned on.** Enhanced Protection and Project Honeypot, which need a key, and Stop Forum Spam and data sharing, which are never recommended.
  - **Limits.** On a network, checks for a form plugin are included only when that plugin is active on the main site or network-wide. `wp plugin activate` with several plugins still leaves first-run setup pending.
- **fix(copy):** Enhanced Protection looks up IP addresses only, so the texts about it no longer promise email checks (level comparison, sidebar, Overview, Protection, Help and setup). The level list now counts five layers.
- **fix(admin):** on WordPress 7.2 the level comparison showed `&lt;10 ms` as typed; it shows `<10 ms` again.
- **chore(deprecated):** the 5.x admin AJAX actions, form handlers and settings links that were to go in 6.1.0 stay until 6.2.0.

## v6.0.4

- **security(log):** passwords and card details are removed from a detection before it is stored. `DB::log()` passes the details through the new `Includes\Log_Privacy`, which replaces a value with `[removed]` when the field's name says what it holds (`password`, `user_pass`, `card_number`, …), when the details carry the field's type (WPForms), or when the form plugin's module names it: Gravity Forms, Formidable, Fluent Forms and Elementor Pro fields are looked up in the form, since `input_5` says nothing. JSON inside a value is cleaned too, and so is the query string of the page address. A blocked WooCommerce registration was logged with the whole posted form, including the password on stores that let customers choose one; GiveWP and the form plugins could log one the same way. Reports to zerospam.org never held these fields. Other plugins can name fields with the new filter `zerospam_log_secret_fields`.
- **security(log):** the run-once migration `log_secrets` cleans entries logged by earlier versions, each site its own log, at most 500 entries or one second per request, one request at a time. An entry over 1 MB is emptied instead of read. This also covers checkouts logged before 6.0.2. Forms changed or deleted since, or whose plugin is inactive, are cleaned by field name and type only. Database backups are not changed.
- **fix(email):** `Utilities::is_email()` accepts a domain without a mail server when it has an IPv4 or an IPv6 address; it required both. A DNS server that does not answer no longer makes the address invalid.

## v6.0.3

- **chore:** the plugin's author is now named Highfivery LLC, the legal entity that publishes Zero Spam, instead of Highfivery Studio: the `Author` header (shown in the Plugins screen and on WordPress.org), the file docblock, `composer.json` authors, and README, CONTRIBUTING and SECURITY. Contact addresses and links are unchanged.
- **chore:** tested up to WordPress 7.2. The PHPUnit and browser test pins move from 7.1.3 to 7.2, and tests that relied on how older WordPress versions order HTML attributes and refuse unknown admin pages accept both. No plugin code changes.

## v6.0.2

- **feat(woocommerce):** card-testing protection ([#396](https://github.com/Highfivery/zero-spam-for-wordpress/issues/396)). It comes on with "Protect checkout": a new default-on switch, "Stop card testing" (`woocommerce_card_testing`), with Fine-tune settings `woocommerce_card_testing_failures` (3), `_minutes` (60) and `_surge` (10).
  - **Counting.** `Card_Testing` counts failed payments: `woocommerce_order_status_failed` on orders created via `checkout` or `store-api`, plus every payment attempt on an order that already failed, since WooCommerce reuses it and a second decline changes no status. Shop staff (`manage_woocommerce`) changing a status, and IP Allowlist or no-lockout addresses, never count.
  - **Keys.** Failures count per IP address (Zero Spam's, saved on the order as `_zerospam_ip`; never WooCommerce's own customer IP, which trusts any forwarding header), per customer account and per billing email. Private, reserved and shared addresses (the shared-IP check's verdict) never count, so a proxy in front of the site can't pause every guest. An email that already paid an order never counts.
  - **Pauses.** At the limit within an hour, that key is paused at checkout only, for the set time. A pause on the email alone refuses only orders that did not come from the checkout page, since anyone can type someone else's email.
  - **Surge.** Failures across the store (10 in 10 minutes) start a 30-minute surge, during which orders without a valid `Checkout_Token` are refused. The site administrator gets one email, sent from cron (`zerospam_card_testing_surge_alert`).
  - **The token** comes from a small script on pages with the Checkout block (`extensions['zero-spam']`, registered with `woocommerce_store_api_register_endpoint_data()`, and set again whenever the checkout store loses it). The classic checkout counts as from the page when it carries the honeypot field, and a logged-in customer's always does. A missing token alone never refuses an order (express payment buttons), but counts a visitor one failure sooner.
  - **Storage.** Counters and the surge are in one non-autoloaded option, `zerospam_card_testing`, written under a short lock (`zerospam_card_testing_lock`) so simultaneous webhooks are all counted. Each pause is a transient of its own (`zerospam_ct_pause_*`). Everything is keyed hashes, capped, and removed on uninstall.
  - **Refusals** log as `card_testing` and `card_testing_surge`, always, even with "Log blocked checkouts" off. With Usage Data Sharing on, they share the IP address only, and nothing for an email-only pause.
- **fix(woocommerce):** "Protect checkout" now checks every checkout, also a logged-in customer's (card testers register accounts first):
  - the Checkout block and the Store API, which it never reached (`woocommerce_store_api_checkout_order_processed`, for both the checkout and pay-for-order routes; refused with a 403 `zerospam_checkout_refused` and the checkout message);
  - the classic pay-for-order page (`woocommerce_before_pay_action`).

  The classic checkout and both Store API routes also run the visitor checks for guests: blocked IPs and locations, network-wide blocks, and the reputation services that are on. Page-view checks never reached `?wc-ajax=checkout` or the Store API (`Access::get_access()` is static now). One `Checkout_Guard` runs the checks for every path.
- **security(woocommerce):** a refused checkout logs the billing email, name and country, the payment method, the total and the checkout path only. It logged the whole posted form, which with payment gateways that post card fields to the store could put card numbers into the site's own log. Rows logged before 6.0.2 are not changed: clear the Activity log to remove them.
- **fix(activity):** "IP lookup" in the activity details and on blocked IPs opens zerospam.org's lookup page, `/lookup/{ip}/`; it linked to `/ip-lookup/{ip}/`, which does not exist ([#499](https://github.com/Highfivery/zero-spam-for-wordpress/issues/499)). zerospam.org (store 2.1.12) redirects the old address for sites still on 6.0.0 or 6.0.1, and an address nobody has reported now gets a page saying so instead of a 404.
- **security(api-monitoring):** `GET api-usage/export` no longer answers for any `site_id` it is given: a subsite administrator could read another site's API usage figures (counts, response times, quota numbers; no visitor data). Reported by Swan Htet Naing. Both API usage routes now read their site through `Base_Controller::requested_site_id()`, the one check for routes that take a site ID: the current site by default; another site needs a network administrator and must be on the current network (a network administrator of one network could read another network's sites through `api-usage` too), otherwise 403 or 404 `rest_site_not_found`. The check runs in the permission callback as well as the route, and checks the ID itself as well as through the route's schema. `site_id` must be a positive integer (0 read as "this site" before, now 400; so does an empty or non-numeric value); on a single site another ID is a 404. `scope=network` needs a network administrator in the permission callback too, and on a network with several networks counts only the current network's sites (`get_network_usage_stats()` and `get_per_site_breakdown()` read every network's; the breakdown is also capped at `Network_Report::MAX_SITES`), which also scopes the network quota alerts. The per-site usage cache is one site transient per site (it was a transient of whichever site read it, so a network administrator could see another site's figures an hour late) and the network cache is per network.

## v6.0.1

- **fix(rules):** when Zero Spam asks before blocking your own address (the block drawer, the network page) or removing it from the no-lockout addresses, focus goes to the safe answer ("Don't block" or Cancel), which is described by the question, so a held or repeated Enter can no longer confirm a lock-out; the risky answer is one Tab away. The network page's `Confirm` takes `safe` for this.
- **fix(multisite):** a site's own blocked email domains list now overrides an unlocked network list, as every other unlocked setting does and as the site's Rules screen already showed (before, the network's list was used and the site's list ignored). A locked network list still wins; an empty stored site list, or one identical to the network's, keeps following the network. "Sites follow the network again", Apply "all" and resetting a site remove a site's own list (Apply never copies the network's list into a site, where it would stop later network changes from reaching it), and the network admin compares sites' lists in the database without loading them. The network page's override counts do not include a site's own list.
- **fix(admin):** focus lands where the screen moves it after a server answer, also on a slow page: blocking your own address puts focus on "Block it anyway" instead of sometimes on the address field. `useFocusAfterRender()` ran a focus request from the effects of a commit that finished before the request was made, so the target was not on screen yet and its fallback ran; each request now waits for the commit that carries its own change. Every screen that moves focus this way (Rules, Activity, Protection, Settings, the network page) gains the fix. When the server refuses a block over one of its fields, focus goes to that field once its error is shown (it was focused in an animation frame, which could run before the error rendered or be overridden).
- **perf(admin):** the plugin's admin pages share one stylesheet URL (`zerospam-admin-styles`, versioned by its content), so the browser downloads it once for every Zero Spam page instead of once per page, and keeps it across releases that do not change it.
- **chore(copy):** setting titles are in sentence case, like the rest of the 6.0 screens ("Blocked email domains", "Delete data on uninstall"); product and feature names keep their capitals. Translations of these titles need updating.
- **docs(readme):** the description says Zero Spam protects more than 30,000 sites (the Zero Spam service also serves sites outside WordPress, so this is not the WordPress.org install count).
- **fix(api-monitoring):** the alert email's "Queries used" and "Queries left" come from the latest report the API made, so they add up (they took the day's highest counts from different reports: "0 of 10 used" when the API left out its count, and pre- and post-reset figures mixed on the reset day). Without a Quota Reset Date, quota alerts judge today's latest report instead of the day's highest remaining count, which understated use.
- **fix(api-monitoring):** a critical alert other than the quota (High Error Rate) is sent at most every 6 hours instead of on every hourly check, with a throttle of its own so an earlier warning of the same type does not hold it back; warnings stay at once a day. The admin notice and the webhook follow the same throttle as the email.
- **fix(api-monitoring):** no more "Usage spike" alert on the day a used-up quota resets, or on the first busy day after a quiet week: refused lookups (a used-up quota or lapsed subscription) are recorded as refused (`error_message`), and the spike check compares today's answered lookups with the daily average of the 7 days before today, judged only with lookups on at least 3 of them. On the reset day itself, a quota alert is held for that day only, so one sent from reports made before the service's own reset (its clock may differ from the site's) no longer holds back a real alert for the rest of the period. The alert email shows the quota figures under "This quota period".
- **fix(multisite):** a subsite in an .htaccess IP Block Method no longer rewrites the network's shared .htaccess with only its own addresses after every block change; only the main site writes it, and the subsite's setting says it blocks in PHP. Every site still blocks its addresses in PHP.
- **fix(activity):** when the log switches between table and cards at 1,200px (resizing, zooming), the focused checkbox, Details or Block button of an entry keeps focus on the same entry instead of falling to the page.
- **fix(network):** the network page's "Spam by site" and "Multi-site attackers" tables can be scrolled sideways with the keyboard (focusable regions with a name), as the comparison table already could.
- **fix(protection):** the Stop Forum Spam card says it also checks the email addresses entered in comments and registrations, as its setting and the readme do.
- **feat(rules):** blocking your own address, or a location your address is in (as Zero Spam looks it up), asks first in the block drawer: "Block it anyway" or Cancel. `POST`/`PUT rules/blocks` answer 409 `rest_would_lock_out` unless the body has `confirm: true`; nothing is asked when your address is on the no-lockout list or the IP Allowlist, which already keep you in. Changing a block without changing its address or location does not ask again. `POST rules/blocks/bulk` (Activity's "Block selected") leaves your own address out and lists it under `invalid`. The 5.x `admin_action_add_blocked_ip` shim sends `confirm`, as 5.x never asked. Locations are compared ignoring case and accents, as at login. Before, a location block of your own country could lock you out with no warning (the emailed rescue link still worked).
- **fix(rules):** a block's reason is shown as it was typed (`Score < 10 & "rude"`), not with HTML entities; this also fixes reasons saved before 6.0.1, on Rules and on the network page's blocks. For developers: `reason` in `rules/blocks`, `network/blocks` and `rules/network-blocks` answers is plain text, so escape it when printing it as HTML. A reason sent back unchanged keeps its stored form.
- **fix(rules):** blocked IPv6 addresses sort by number (`2001:db8::9` before `2001:db8::10`) where the database has `INET6_ATON()` (MySQL 5.6.3+, MariaDB 10.0.12+, not SQLite); a database that refuses the sort shows the addresses sorted as text instead of an empty page; IPv4 addresses still come first.
- **fix(security):** "Disable XML-RPC" (on by default) now blocks `xmlrpc.php` with a 404 and removes the pingback address; the blocker was added to `init` while `init` ran at the same priority, so WordPress skipped it and only the login-protected XML-RPC methods were off. "Remove resource query parameters" removes `ver` only when it is exactly the WordPress version (a plugin's `ver=6.9.1` on WordPress 6.9 kept losing it).
- **fix(security):** "Disable emojis" also removes the emoji styles WordPress enqueues since 6.4 (`wp_enqueue_emoji_styles` on `wp_enqueue_scripts`, `admin_enqueue_scripts` and `enqueue_embed_scripts`) and the emoji script in embeds, and removes the admin's emoji hooks on `admin_init` (WordPress adds them after `init`, so removing them there did nothing in the admin); `remove_resource_query_params` is hooked with the one argument it takes.
- **fix(cli):** every `wp zerospam network-settings` command needs a super admin (`--user=<login>`), as the network page and its REST routes do. Without one, writes stopped with "Failed to set setting" and `export` and `audit` printed an empty result; now each stops with "This command needs a super admin. Run it with --user=…". `list`, `show`, `status`, `compare`, `overrides` and `template-list`, which answered without a user, now need one too: add `--user` to scripts that run them. `audit` filters by user with `--user-id=<id>` (its `--user=<id>` was WP-CLI's own run-as option and never filtered). The network settings guide's examples include `--user`.
- **deprecated:** `Utilities::detection_title()` (and its `zerospam_detection_title` filter) and `Utilities::country_flag_url()`, unused since 6.0.0, raise a deprecation notice; removed in 7.0.0.
- **chore:** removed `core/class-cli.php`, a 4.x file that was never loaded.
- **fix(geolocation):** Project Honeypot, ipbase, IPinfo and ipstack read their object cache from the group they write it to (`zerospam`), so a repeated lookup in one request no longer goes back to the service. ipbase also stores its answer under its own key (it wrote to an undefined key, and read IPinfo's), and uses its timeout and cache settings, which it ignored. An ipbase answer other than 200 is no longer cached. The four modules key their caches by a hash of the address (IPv6 addresses that differed only in their colons shared an entry) and send nothing that is not an IP address. Project Honeypot asks IPv4 addresses only, remembers an address it does not list for a day, and no longer writes its access key to `zerospam.log`.
- **fix(geolocation):** when no location service answered (a refused key, a timeout), `Utilities::geolocation()` keeps that for 15 minutes instead of a week, so location rules apply again soon; a `zero_spam_ip_address_details` callback that returns something other than an array no longer replaces the details.
- **security(ipstack):** ipstack is asked over HTTPS only; the API key and the visitor's address are never sent in clear. A key ipstack refuses over HTTPS gives no location and a plain log message; the card says to use ipbase or IPinfo then. The readme's External services line is updated.
- **perf(settings):** migration `v6_blocked_domains_option` moves a `blocked_email_domains` copy left in the autoloaded `zero-spam-settings` option into `zerospam_blocked_email_domains` (an existing own option wins, even empty) and turns autoload off on that option, which `update_option()` does not correct while the value is unchanged ([#404](https://github.com/Highfivery/zero-spam-for-wordpress/issues/404)). On a network, a copy that was overriding an unlocked network default stops overriding it, as on any save since 5.5.9.
- **perf(settings):** a visitor's page view no longer reads `zerospam_blocked_email_domains` and builds the settings registry far fewer times: `Settings::get_settings( $key )`, `Settings_Schema::value()` and the new `Settings::get_settings_without_lists()` share one registry per request and site. Only `get_settings()` with no key and `get_settings( 'blocked_email_domains' )` read the list. Modules add their `zerospam_settings` filter in the constructor instead of on `init`. For developers: the registry passed to `zerospam_access_checks` and a `zerospam_settings` filter on these reads has no `value` for `blocked_email_domains`; use `Utilities::get_blocked_email_domains()`.
- **fix(settings):** `Settings_Schema::sanitize_settings_option()` no longer lets an old copy carried along by a save replace the newer list in `zerospam_blocked_email_domains`.
- **perf(settings):** a submitted form reads and parses the blocked email domains once per request, however many addresses it checks: `Settings::get_settings( 'blocked_email_domains' )` keeps its answer for the request (cleared when the list or the network store changes) and `Utilities::is_email_domain_blocked()` looks domains up by key instead of scanning the list ([#404](https://github.com/Highfivery/zero-spam-for-wordpress/issues/404)). `Utilities::get_blocked_email_domains()` returns each domain once.
- **perf(multisite):** on a network that sets the blocked email domains, a page view no longer loads the list: the network settings cache (`zerospam_network_settings_{network}`) holds every value but the lists', which code reads from the store only when it needs them (`Network_Settings::get_network_settings()` still returns them; `get_network_settings_without_lists()` and `cached_without_lists()` are the cached copy). A cache written by 6.0.0 is rewritten without the list on first use. The David Walsh form selectors, `Settings_Schema` and `Settings_Resolver` read the cached copy instead of the store ([#404](https://github.com/Highfivery/zero-spam-for-wordpress/issues/404)). For developers: `zerospam_network_settings_applied` now receives the cached network settings, whose lists carry `value_in_store` instead of their value (`Network_Settings::list_value()` reads one), and the per-setting network hooks fire for a list only when the registry carries it. The network settings cache is also cleared when the store is first created or deleted.

- **perf(settings):** the settings audit (`zerospam_settings_audit`) keeps a summary (lines, bytes, SHA-1) instead of an old or new value over 2 KB, and stays under 256 KB by dropping its oldest entries: saving a long list (the blocked email domains, the IP Allowlist) used to store it twice in each of up to 100 entries ([#404](https://github.com/Highfivery/zero-spam-for-wordpress/issues/404)).
- **perf(multisite):** `Network_Settings` adds its hooks once however many instances are created (the plugin, the manager, REST and CLI each made one, and each added the resolver to `zerospam_settings` again); `is_using_default()`, `get_site_override()` and `get_application_status()` (`GET network-settings/{key}`) no longer build the settings registry on every site they check, and the status counts the sites in one pass.
- **fix(multisite):** `Network_Stats_Tracker::clear_cache()` escapes its `LIKE` patterns, so it deletes its own transients only (`_` matches any character).

## v6.0.0

Release notes:

- The new admin replaces the 5.x screens. Old admin links and bookmarks redirect (302) to the page that replaced them. Requirements are unchanged: PHP 8.2 or later and WordPress 6.9 or later.
- Review your settings after upgrading: the alert thresholds, the Quota Reset Date and "Delete Data on Uninstall" now take effect, XML-RPC and the WordPress version have switches of their own (on, as 5.x behaved), and on a network a site's stored empty IP Allowlist is removed so the site follows the network's list.
- Multi-network installs: 5.x network audit entries and custom network templates had no network. On upgrade (DB 1.6) every one of them, from every network, moves to the main network; the other networks start with an empty audit log and no custom templates.
- Deprecated for one release (removed in 6.1): the 5.x AJAX actions and form handlers, and the `zerospam-action` links listed below. Deprecated hooks are removed in 7.0.

Changes:

- **feat(admin)!:** the 6.0 admin is the admin: the top-level **Zero Spam** menu (below Comments) with Overview, Activity, Rules, Protection, Settings and Help, and **Zero Spam** in the network admin. The `ZEROSPAM_ADMIN_V6` constant and `zerospam_admin_v6` filter (never released) and `Utilities::admin_v6()` are gone. The 5.x screens are removed: Dashboard › Zero Spam (Reports, Log, Blocked IPs, Blocked Locations), Settings › Zero Spam (every subview, Documentation, Import/Export, Error Log), Network Admin › Settings › Zero Spam Network and Zero Spam Stats, with their list tables, templates, `assets/css`, `assets/js` (jQuery admin script, network scripts), `assets/src/scss`, vendored Chart.js and jVectorMap, the PNG/SVG section icons and the core sections' `icon` keys (the registry still accepts `icon` from other plugins).
- **feat(admin):** the 5.x addresses redirect (302) to the page that replaced them, arguments mapped (`Admin\Legacy_Redirects`, on `admin_menu` and `network_admin_menu`): the dashboard to Activity › Reports, its Log to Activity (`type`, `country`, `s` → `ip`, `paged`, `orderby`/`order` → `sort`), Blocked IPs and Blocked Locations to Rules; settings subviews to Settings tabs, Help, or the module's card on Protection (other plugins' sections on Integrations); `admin.php?page=wordpress-zero-spam-settings&ip=` to Activity for that address; the network settings tabs to the network page's tabs (`import-export` → `io`) and Network Stats to its Network stats tab (`period` mapped; `start_date`/`end_date` have no 6.0 equivalent and are dropped). A 5.x link's `#setting` fragment opens that setting. Users who may not open the target get WordPress's permission error, as before. One-shot `zerospam-msg`/`-type`/`-error`/`-success`/`-id` arguments are dropped; the `zerospam-action` links `autoconfigure`, `dismiss-settings-review-notice` and `dismiss-api-monitoring-notice` still work (nonce checked, deprecated, removed in 6.1).
- **deprecated:** the 5.x screens' AJAX actions (`zerospam_network_*`, 13, and `zerospam_export_network_stats`) and form handlers (`admin_action_add_blocked_ip`, `admin_action_import_settings`, `admin_post_zerospam_refresh_htaccess`, `admin_post_zerospam_remove_admin_safe_ip`) are shims for one release (`Includes\Legacy_Endpoints`): same capability and nonce, a deprecation notice, and the work done by the REST route that replaced each (so its validation applies; the AJAX answers carry the route's data). Removed in 6.1. `zerospam_refresh_dashboard` stays, deprecated, with the dashboard widget.
- **deprecated:** hooks only the 5.x screens fired: `zerospam_settings_page_top`, `zerospam_setting_field_before`, `zerospam_setting_field_after`, `zerospam_setting_field_disabled`, `zerospam_google_map`, `zerospam_display_promo_notice`, `zerospam_promo_notice_displayed`, `zerospam_promo_notice_dismissed`, `zerospam_promo_notice_clicked`. They no longer fire; a callback on one raises `_deprecated_hook()` (6.0.0) in the admin (`Core\Deprecated_Hooks`). Removed in 7.0.
- **feat(admin):** notices: the welcome, settings review, API monitoring and Enhanced Protection promo (pricing, `WELCOME15`) notices are removed (first-run setup, What's new and the Compare levels drawer replace them), with the promo's two AJAX actions. The license error notice, the shared-IP warning and the "your address was saved" notice stay, pointing at Protection › Intelligence, Settings › Advanced › Trusted proxies and Rules › No-lockout addresses; the shared-IP warning shows on Activity, Rules, Protection, Settings and Help (the Overview lists it under Needs attention). Notices are dismissed in one place, `Core\Admin\Notices` (site option `zerospam_dismissed_notices`), from their Dismiss button or `POST zero-spam/v1/ui/notices/{id}/dismiss` (`shared-ip`, `safe-ip`; administrators). The Plugins screen's Settings link opens Zero Spam › Settings; the 5.x "Enjoyed Zero Spam?" footer is gone.
- **refactor(settings):** what the 5.x settings screen's sanitize callback did on admin requests now applies to every writer of `zero-spam-settings` (`Settings_Schema::sanitize_settings_option()`): `blocked_email_domains` goes to its own non-autoloaded option (network "Apply to sites" and templates stored it in the module option before) and `trusted_proxies` keeps only valid entries. `Site_Admin_Overrides` keeps only its save filters (the 5.x page's lock badges, notices and `site-overrides.css` are gone).
- **fix(settings):** applying the recommended settings (REST `settings/actions/autoconfigure`, first-run setup, the 5.x autoconfigure link) stores only settings that have a recommended value and keeps the site's own values of the others; it stored every setting with its resolved value, which on a network site turned network defaults, such as the IP Allowlist, into site overrides again.
- **fix(settings):** `Settings::update_blocked_email_domains()` (WP-CLI `wp zerospam set --update_blocked_email_domains` and `update-blocked-domains --recommended`) writes only the blocked email domains, as the REST action; it rewrote the whole `zero-spam-settings` option, which on a network turned every network default into a site override.
- **feat(migrations):** `v6_allowlist_follows_network`: on a network, a site's stored empty IP Allowlist (`false`, `''`, white space) is removed once, so the site follows the network's list; 5.x stored it on every settings save, which made it a site override. Lists with entries stay. `v6_remove_google_api`: the Google Maps key, unused since the detection details link to Google Maps, is deleted from every site (`zero-spam-google`), the network settings and custom templates (the 5.x backup keeps it; uninstall still deletes `zero-spam-google`); the Google Maps section and setting are removed. `v6_dismissals`: the shared-IP warning's dismissal moves to the notices store (the 5.x option stays for a downgrade).
- **fix(rules):** `rules/blocks` and `rules/blocks/bulk` refuse loopback and unspecified addresses (127.0.0.0/8, ::1, 0.0.0.0, ::) as the network page does, with the same message, and the block drawer checks the same; private ranges stay allowed, and a block of such an address saved by 5.x can still be edited or removed.
- **fix(network):** the move of 5.x audit entries and custom templates to the main network (DB 1.6) uses `UPDATE IGNORE`, so a template slug the main network already has no longer leaves every row behind. Note for the release: a 5.x multi-network install moves all its audit and template rows to the main network.
- **fix(cli):** `wp zerospam network-settings export` leaves secrets out (license and API keys, webhook addresses), as the REST export does, and `list`, `compare` and `overrides` show a secret only as its hint (`••••a1b2`).
- **fix(admin):** every 6.0 fallback that pointed at the classic screens now points somewhere that exists: the no-JavaScript message (mentions WP-CLI), the error screen (support forum), the Overview's "Turn it on" (the module's Protection card); `boot.urls.legacy` is gone. The network Statistics tab opens on a link's `?period=`.
- **docs:** menu paths in the rescue email, the API usage alert email, the readme FAQ and the Help guides follow the 6.0 menu; `NETWORK_SETTINGS_DEVELOPER_GUIDE.md` marks the settings page hooks deprecated. The readme no longer lists Google Maps, Facebook, X (Twitter) or jsDelivr: nothing loads them.
- **test:** e2e: the 5.x screens, their specs, page objects, 81 accessibility allowlist entries (the list is now empty) and 43 visual baselines are gone; the 320px reflow test runs on one 6.0 screen per area, with no expected failure; `legacy-redirects.spec.ts` follows the redirects in a browser. PHPUnit: every redirect row and argument mapping, the three migrations from 5.7.14-shaped data run twice, the notices route, the shims, deprecated hooks, loopback blocks, CLI secret masking, built-in template deletion (403), `capped` in `Network_Report::log_tables()`, and the `UPDATE IGNORE` move.
- **fix(access):** a block saved without a start date (`start_block` NULL or empty: 5.x rows, imports, hand-written rows) is enforced on every request. `Access::get_blocked_details()` read the clock twice, microseconds apart, and used the second reading as the missing start, so the block applied only when both fell in the same microsecond (1 request in 14 in the smoke test); the same check decides network-wide blocks, the `.htaccess` deny rules and the `active` flag of the Rules, Activity and network routes. A missing start now means the block has started, every comparison uses one reading of the clock, dates are read as UTC explicitly, and an unreadable date no longer throws (a start is treated as missing, a temporary block's end as absent, so it does not apply).
- **fix(admin):** Copy system report (Overview, Settings › Debug, Help) and Help's copy buttons work on sites whose admin runs over plain `http://`, where browsers do not offer the Clipboard API: a copy falls back to a hidden, selected textarea and `document.execCommand( 'copy' )`, and when the browser refuses that too, the text is shown in a labelled, read-only field, selected and focused, with Hide returning focus to the button, so the toast's "press Ctrl+C or Cmd+C" can be followed. One shared `useCopy()` (`assets/src/admin/app/copy.js`) replaces the two copies of `copyText()`.

- **fix(admin):** clearing the start of an existing block in the block drawer and saving now starts the block now, as the field's hint ("Empty starts the block now") says. The drawer did not send an emptied start, so the server kept the old one: a scheduled block the administrator meant to start at once never took effect, with no warning. An emptied start is now sent as `start: ''`, which `PUT rules/blocks/{id}` reads as now; an unedited date is still not sent. An emptied end of a temporary block is refused in the drawer ("Choose when the block ends, or make it permanent.") and by the server, as before; tests now cover both (Vitest `block-data.test.js`, PHPUnit `test-rest-rules.php`, Playwright `site-dates.spec.ts`). Clearing the start of a block whose end has already passed now says on End that "The end must be in the future and after the start." (it said "A temporary block needs an end date." while the field still showed the old date).
- **fix(admin):** a list or detail could show an older request's answer when it arrived after a newer one (for example a sort chosen during a slow Undo refresh); `useResource()` now keeps only the newest request's answer, and its `reload()` always refreshes the path shown now (a refresh kept from before a change of sort no longer brings the old order back), for every screen that uses it.
- **fix(rules):** the Blocked IPs and Blocked locations tables no longer cut off Remove at common laptop widths: Rules shows its table from 1,440px and only while it fits its space, and its card list otherwise (Activity keeps its 1,200px rule). 1,440px stays the minimum whatever the room, for example with the WordPress menu collapsed. When the table overflows by more than rounding (a longer language, a new row), the list shows cards before the page paints, remembers the width the table needed and tries the table again only 20px past that, or when its rows change or the fonts finish loading. In English the table fits at 1,440px even with a year in all three date columns, a long place name or a long reason. Focus stays on the same row's matching control when the layout switches, and a drawer returns to it. IP cards gain the table's lookup link ("Look up"); card actions wrap on narrow screens, so nothing is cut off at 320px, also in longer languages. A reason breaks only a word wider than its cell. Dates in the Rules lists leave out the weekday when they show a year ("Jan 15, 2099"), which is what makes that fit. A location's type moves under its name, and country names no longer break mid-word ("Germ/any"). A card's main button now includes its visible text in its accessible name (WCAG 2.5.3). The cards' Sort menu says "Custom order" when the table's sort has no entry in it. Rules' `TABLE_QUERY` moves from `rules/blocks.js` to `rules/query.js`. Tests: the seeded Blocked locations list has 8 rows and both tables have a 1,440px baseline.
- **fix(admin):** block dates in the 6.0 admin use the site's real time zone for that date: an exact midnight no longer shows as the day before, a summer date no longer takes today's winter offset, and a wrong browser clock or a slow page moves nothing. The offset was worked out as `nowLocal - Date.now()`, which also holds the page's latency and the browser clock's error and is only today's offset. Affected Rules › Blocked IPs and Blocked locations and their toasts, the block drawer from Rules, Activity and Reports, Activity's and Reports' block toasts and the details line "Temporary · ends". The bootstrap gains `timezone` (`name`, the IANA name or `''` on a manual offset; `offset`, today's offset in seconds, also the fallback for a name the browser does not know); `data/site-time.js` formats with `Intl.DateTimeFormat`. Relative times keep `nowLocal()`, so "2 min ago" stays right with a wrong browser clock.
- **fix(admin):** saving the block drawer without changing a date no longer moves it (saving twice stored 23:59, then 23:58, and turned a date-only end's 23:59:59 into 23:59:00, or the second 01:30 of the night the clocks go back into the first). A date the form did not change is not sent, and the server keeps the stored one to the second; so a block that has ended can also be edited without changing its end. A date that was edited means that wall clock on the site: on the night clocks go forward a time that does not exist moves forward by the gap, and on the night they go back a time that happens twice is its first occurrence. REST routes and stored formats are unchanged.
- **fix(privacy):** Usage Data Sharing (`share_data`) is opt-in, as WordPress.org guideline 7 requires for sending data to an outside service. First-run setup started with "Share anonymous spam data — never personal information" ticked, and the setting's `recommended` value made "Recommended settings" (`Settings::auto_configure()`, `wp zerospam autoconfigure`, the REST `autoconfigure` action) turn it on, while it sends the visitor's IP address, the email address and names entered and the site's administrator email to `v6/report/`. Setup now starts with it off, `blockingFrom()` treats an unset value as off, the setting has no `recommended` value (autoconfigure leaves it as the site has it), and the setting and setup say what it sends. Sites that turned it on keep it on. Stop Forum Spam (`stop_forum_spam`) sends visitors' IP addresses and the emails entered to stopforumspam.com, so it no longer has a `recommended` value either: setup step 3 shows it with what it sends (on, `stepper.js`), and autoconfigure, Skip setup and the "Use Recommended Settings" action leave it as the site has it.
- **fix(privacy):** the API usage table kept the license key and visitor addresses in plain text while API Monitoring was on (since #389, 5.x): `endpoint` held whole request URLs, and a cache hit's `request_params` held the visitor's address. `API_Usage_Tracker` now stores the address of the endpoint and no parameters on cache hits, and migration `v6_usage_endpoint_privacy` cleans stored rows by primary key range, one range per request, under the migration lock, once per network. Nothing reads either column. Report calls (`v6/report`) are no longer tracked: they use no queries, and most were too long for the column before, so they were rarely stored.
- **fix(enhanced):** when a lookup is refused with `exceeded_requests`, `Zero_Spam::query()` asks nothing for an hour (`License_Status::mark_quota_exceeded()`, `lookups_paused()`, transient `zerospam_lookups_paused`); each new visitor waited 0.6 to 0.9 s for a 403 before. Only a refused lookup pauses: the license route's numbers can lag behind what lookups answer, so they only show on screen. `quota_exceeded` and `inactive` answers are kept for an hour (`PAUSED_TTL`). "Test my protection" still asks while paused, ends the pause if it is answered, and says when lookups are used up; Needs attention gets `quota_used_up`. Answers are cached for `zerospam_cache` days instead of `zerospam_confidence_min` (30 "days" by default), and that field's placeholder is 14, not 604800.
- **fix(license):** a new license status `inactive` (`License_Status::INACTIVE`, site level `LEVEL_INACTIVE`, kept for an hour, so a renewal is seen then; "Check again" and Remove license key on the panel). The API answers `subscription_inactive` without a `license_key` for a real key whose subscription lapsed; `Zero_Spam::get_license()` treated that as an unexpected answer, so the admin said "Not reachable right now". It now shows on the license panel with a renew link, the card, Needs attention (`license_inactive`), the network statistics and the dashboard widget. The key can still be saved, and Enhanced Protection reads as off in the admin. `Zero_Spam::query()` asks nothing while the cached status is inactive (`is_inactive()`, no API request; a lookup that finds it inactive records it with `mark_inactive()`). "Test my protection" skips the lookup then and says the subscription is not active, records a lapse it finds, and counts a 403 `exceeded_requests` as the network answering.
- **fix(forms):** disallowed words match whole inside email addresses. `Utilities::is_disallowed()` matched every entry as a substring, so with the imported list `123@` refused jane123@example.com and `ugg` refused hugg@example.com. In a value that is an email address, a letter or digit at an entry's edge must not run on into another; an entry holding an `@` (anywhere, also inside a message) must match the whole name or domain label next to it, so `123@` passes jane.123@example.com and still refuses 123@example.com; `@gmai.` matches as before. Ordinary text still matches anywhere, as WordPress's list does. Applies to Contact Form 7, WPForms, Gravity Forms, Formidable, Fluent Forms and Elementor. Comments use WordPress's own check (`wp_check_comment_disallowed_list()`), unchanged: WordPress runs it again itself. `stripos()` now skips the regular expression for entries not in the content.
- **fix(messages):** the default message of a blocked submission (`Utilities::spam_message()`, also `detection_message()`'s fallback) no longer says "Your IP has been flagged": it was shown for every failed check, also the hidden trap, disallowed words and blocked email domains. Migration `v6_spam_message_wording` removes a stored old default (English or the site's language) from each site and gives a network value the new wording, keeping its lock; a message the owner wrote stays. GiveWP uses the same message now. The page of an address that really is blocked is unchanged.
- **fix(stopforumspam):** Stop Forum Spam registration protection works on single sites. `preprocess_registrations()` was written for WordPress's `registration_errors` arguments but hooked to `zerospam_preprocess_registration_submission`, whose arguments are `( array $errors, array $post, string $detection_msg_key )`: it sent the whole form post as the `username` parameter and the message key as `email`, so nothing was ever found, and a hit would have been a fatal error (`$errors->add()` on an array). It now looks up the email and the IP (each on its own, so the IP's answer from the visit's access check is reused) and adds `zerospam_stop_forum_spam_email` and `_ip` errors; the registration module refuses the registration with the Flagged Message, logs each one (`failed` = `stop_forum_spam_email`, `_ip`) and shares it. The username is no longer sent at all: the service lists many common first names (john, james, karen, admin at 80–98 % confidence), so refusing on it blocked real people. `Registration::process_form()` gives the filter the email WordPress is registering in `user_email`; other callers of the filter can use `user_email` or `email`. Networks register through `wp-signup.php`, which fires neither `registration_errors` nor this filter, so registrations there are not checked (nor by any other Zero Spam registration check). Comment detections are logged as `stop_forum_spam_email` instead of `0`; old rows are not changed, and the Activity view labels `0` "Stop Forum Spam (earlier version)" (`zerospam_failed_types`).
- **fix(stopforumspam):** answers are kept across requests in the transient `zerospam_sfs_{md5}` (an answer that lists a value for the Cache Expiration days, one that lists nothing for a day, to keep `wp_options` small), so sites without a persistent object cache no longer ask the service on every check, and without the `value` the service repeats, so no email address stays in the options table (nor in new log rows' details). Only an HTTP 200 with JSON `success` counts and is kept: errors, timeouts, rate limits and malformed answers never block a visitor and are retried. After five outages in a row (errors, timeouts, 429 or 5xx, including the daily-limit 503) a circuit breaker skips lookups for ten minutes (transients `zerospam_sfs_failure_count`, `zerospam_sfs_circuit_open`, removed on uninstall). A field counts as listed only when it `appears` with a numeric confidence at or above the minimum. Answers are read up to 64 KB, and emails over 254 characters are not sent. `StopForumSpam::query()` now returns false for a failed lookup instead of the body, and the `CACHE_GROUP` constant is gone. readme.txt's External services section now says exactly what is sent.
- **chore(listing):** new WordPress.org listing art in `.wordpress-org/` (not shipped): `icon.svg`, `icon-256x256.png`, `icon-128x128.png`, and `banner-1544x500.png`, `banner-772x250.png` with `-rtl` twins, rendered reproducibly from the HTML sources in `.wordpress-org/src/` by `bin/render-listing-assets.mjs`; `assets/src/admin/test/listing-assets.test.js` compares a fresh render with the committed files by pixels and checks dimensions, file size, the safe area and contrast. `bin/check-dist.sh` now also runs when these inputs or `.distignore` change, and runs the byte comparison `bin/render-listing-assets.mjs --check` only when the art or its inputs changed. `.wordpress-org/README.md` has the SVN `assets/` steps and `.wordpress-org/screenshots.md` the eight readme screenshots to capture after the cutover.
- **chore(build):** the network page has its own entry (`assets/dist/admin-network.js`/`.css`, handle `zerospam-admin-network`), which renders the 6.0 network page. The unused placeholder entry `network` (`assets/src/network/index.js`, `assets/dist/network.*`, which nothing enqueued and which carried the whole admin CSS a second time) is removed, with its budgets in `bin/check-dist.sh`. A unit test fails when `adminAreas` (webpack.config.js), `admin_areas` (bin/check-dist.sh) and `Admin_App`'s areas drift apart.
- **chore(build):** the 6.0 admin is built as one entry point per page (`assets/dist/admin-{area}.js` and `.css` for Overview, Activity, Rules, Protection, Settings, Help and the network page) instead of one `admin.js` for every page, so each page loads only its own area's code (the largest, the Overview with first-run setup, is 33.8 KB gzip instead of 89.2 KB for every page). Each page enqueues only its own handle, `zerospam-admin-{area}` (was `zerospam-admin`), with that entry's `.asset.php` and its own `wp_set_script_translations()`. There are still no split chunks (WordPress loads translations per script handle), so the shared app code and styles are bundled into each entry. `bin/check-dist.sh` budgets every admin entry on its own (JavaScript 75 KB and CSS 25 KB gzip; the temporary 110 KB limit is gone) and checks the translations of each.
- **fix(admin):** after an invalid license key on Protection › Intelligence, focus could fall to the page instead of returning to the key field (the field was still disabled when focus moved, a race seen on slow devices); it now moves once the field is enabled. After a license key is saved or removed, focus moves to the Enhanced Protection card (it went to a heading that cannot take focus). After a save refused for one setting, Protection and Settings focus that setting once its tab is shown (they used a fixed delay), and Settings' `?section=` link focuses its setting once its tab is shown. New `useFocusAfterRender()` hook (`assets/src/admin/app/use-focus-after-render.js`); component tests run in happy-dom (new pinned dev dependency).
- **feat(admin):** the 6.0 network page (`admin.php?page=zero-spam-network`, super admins only), with eight tabs (`&tab=`): Overview (sites, network settings, locked settings and site changes, "Apply to all sites", which now makes sites that changed a network setting follow the network again), Settings (every setting a network can set, in cards built from the settings schema by the shared field renderer, filtered with `&group=` Detection, Integrations, Intelligence, Settings or Rules; each with the network value, how many sites use it or changed it, and a lock switch; values saved together from the unsaved-changes bar, locks at once, both with Undo; keys write-only; an empty network value reads "(none)"), Templates (built-in and custom templates as cards; a drawer to make one or change it, choosing settings by search, with "Apply to sites…" (every site or chosen ones, keeping or replacing what sites changed); "Apply to network defaults" and Delete with Undo; built-ins are copied, not changed), Audit log (every network change in plain language, 25 per page, filtered by action, setting, dates, user and site), Comparison (the network values against five sites at a time, sorted by name or by the most site changes), Import/Export (copy or download the network settings without keys; import a file in Merge, Replace or Add only, checked and confirmed first), Notifications (the weekly summary and the settings change emails) and Network stats (totals, every site's detections with its change from the period before and a protection level that says Enhanced only for a valid license, the addresses seen on several sites with "Block network-wide", the addresses blocked on every site, CSV export; no world map). Each tab loads with its data (no request of its own).
- **feat(network):** network-wide IP blocks: an address the network administrator blocks (from Network stats, or `POST zero-spam/v1/network/blocks`) is blocked on every site, after the site's own blocks, with the same canonical address matching (no ranges), the same start and end rules and the same blocked page; they are checked by Zero Spam's PHP check on each visit only and are never written to .htaccess, also on sites whose block method is .htaccess; the visit is logged with the reason "Blocked by your network" (`failed` = `blocked_network`). A site's IP Allowlist still lets the address in. Site administrators see these blocks read-only on Rules › Blocked IPs ("Your network blocks N addresses on every site") and in the block drawer ("Blocked by your network"). The check reads one cached index per request (none of it when the network blocks nothing). Loopback and unspecified addresses are refused (private ranges are allowed); blocking your own address asks first (409 `rest_would_lock_out` unless `confirm`); an address blocked at the same moment by another request answers 409 `zerospam_block_exists`. A network block also counts as "blocked" for the no-lockout list and its guard. New table `{base_prefix}wpzerospam_network_blocked` (DB 1.6, a `network_id` on every row, reads and writes scoped to the current network, dropped by uninstall).
- **feat(rest):** new routes for network administrators (`manage_network_options`; 403 for site administrators): `network/overview`, `network/sites`, `network/comparison` (a page of at most 20 sites against the network values; the page's sites' options are read with one query, no settings registry per site), `network/stats` (`period` today, yesterday, 7 or 30; per-site rows paged and sorted by `blocked`, `name` or `trend`, totals, multi-site attackers with their block state, and a `level` per site: enhanced, basic, invalid or unverified, from each site's cached license answer, never asking the API), `network/blocks` (GET, POST) and `network/blocks/{id}` (DELETE, with an `undo_token` only a network administrator can redeem), `network/notifications` (GET, PUT `weekly`, `changes`); for site administrators `rules/network-blocks` (read-only). `network-settings/templates/{slug}` gains PUT (custom templates; 403 `zerospam_template_built_in`), `POST network-settings/templates` takes `settings` (checked: settings a network can lock, no keys, valid values), `templates/{slug}/apply` takes `force` (with `scope=sites`; locked settings are never written to sites), `apply-all` takes a new `mode=follow` (see below), and `network-settings/audit` takes `page`/`per_page` (with paging headers) and `site_id`, `setting_key`, `after`, `before` filters; each entry gains `id`, `date`, `user`, `action_label`, `key_title`, `site_name`, `old`, `new` and a plain-language `summary`. `rules/blocks` counts (`Rules_Controller::counts()`) gain `network`.
- **feat(network):** "Apply to all sites" on the 6.0 network page uses the new `apply-all` mode `follow`: each site drops its own values of the unlocked settings the network sets, so it follows the network value again (and every later change to it); locked settings are left alone (a site's earlier value comes back if the setting is unlocked). The existing modes are unchanged: `all` (the default), `locked_only` and `defaults_only` copy the network values into each site's own settings, which then no longer follow later network changes. The 5.x network settings page kept its button and its modes until the 5.x screens were removed (first entry above).
- **fix(rest):** the `network-settings/{key}` route was registered before the fixed routes, so `GET network-settings/audit`, `export`, `templates`, `status` and `compare` answered as a setting named "audit" (and so on), and `POST import` and `apply-all` failed with 400; the fixed routes now come first.
- **fix(rest):** `GET network-settings`, `network-settings/site/{id}` and `network-settings/compare` returned license and API keys and webhook addresses in clear (and `compare` and `status` are reachable now, see the routing fix above). Secrets are write-only there too: a network value reads `{ set, hint }`, a site's `{ set, source }`; a key the registry does not know (it could be an inactive extension's secret) is masked the same way and left out of the export; a secret saved in a 5.x template is not returned by `network-settings/templates`. `compare` is paged (`page`, `per_page` at most 100, `X-WP-Total`) and cached with the overview (`zerospam_network_compare`, cleared when network or site settings change); `sites` is now `id`, `name`, `url`. `status` and the site counts of `GET network-settings` come from the cached overview, and all four read stored settings directly, with one settings registry build per request instead of one per site and key. `status` also returns `checked_sites` and `capped`.
- **fix(network):** on an install with several networks, the network page stays on its own: `network/overview`, `sites`, `comparison` and `stats`, `network-settings`, `compare`, `status` and `{key}`, and Apply to all sites in every mode, read and write only the current network's sites (a site named in `sites` that is on another network is skipped). `network-settings/site/{id}` and `site/{id}/reset` answer 404 for a site on another network. Log tables come from the network's sites. Network caches are per network (`zerospam_network_settings_{network}`, `zerospam_network_blocks_{network}`, `zerospam_network_report_{network}`, `zerospam_network_compare_{network}`, statistics): under a persistent object cache one network's blocks, locks and reports answered for another. `zerospam_network_settings` predates 6.0.
- **fix(network):** audit entries and custom templates belong to one network: `wpzerospam_network_audit` and `wpzerospam_network_templates` gain `network_id` (DB 1.6). Upgrades keep every row and give it to the main network. Another network's administrator no longer reads this network's audit entries, or lists, reads, changes, applies or deletes its custom templates (`network-settings/templates/{slug}` answers 404). A template slug is unique per network (the `template_slug` unique key becomes `network_slug`); built-in templates are on every network. `DELETE network-settings/templates/{slug}` answers 404 for an unknown slug and 403 for a built-in one (was 500).
- **fix(network):** Network stats lists and counts active sites only. The network overview's `overrides` and `sites_with_overrides` leave secrets out, as Apply to all sites keeps them, so "Site changes" and "Every site already follows" agree; `custom` per setting still counts them.
- **fix(network):** no `apply-all` mode writes an empty network secret over a site's own key (a secret locked empty is still enforced).
- **fix(network):** undoing a lock on a setting the network never set emails every site, as the lock did; the end of any lock now reaches every site, also one that stores its own value.
- **fix(network):** "Apply to all sites" (`apply-all` mode `follow`) keeps a site's own license and API keys and webhook address; it removed them, with no way to see what was lost. The confirmation says so.
- **fix(network):** locking a setting the network does not set (`network-settings/{key}/lock`, the legacy page, `wp zerospam network-settings lock`) copied the main site's value to every site; it now uses the plugin's default. Unlocking, and so Undo, removes that value again unless the network has saved one since.
- **fix(network):** the network overview, statistics and page count only active sites, the ones they read; an archived, deleted or spam site made "Site changes are counted on the first N sites" appear on small networks.
- **fix(network):** Network stats › Export CSV exports every site (at most 1,000), not just the page shown; a leading tab or line break is neutralised like `=`, `+`, `-` and `@`, and numbers such as a negative change stay numbers.
- **security(network):** `network-settings/export` leaves out license and API keys and webhook addresses; `network-settings/import` imports only known settings with values checked like `PATCH /settings` (unknown keys are skipped and listed, invalid values reported); network audit entries never store a key in the clear (masked to its last four characters); the emails site administrators get when network settings change show a key or webhook address as "••••"; locking a key the network does not set locks it empty instead of copying the main site's key to every site.
- **fix(network):** the built-in network templates (Strict, Balanced and Relaxed Protection) use the plugin's real setting keys; 18 of their keys were names no setting has (such as `comments_enabled` and `api_daily_limit`), so applying them changed only the confidence threshold. The `v6_template_orphans` migration removes exactly those 18 keys from the network settings and from custom templates, once per network, with an audit entry; keys of integrations whose plugin is not active are kept. Applying a template to the network defaults is one write (one settings change email, one audit entry) instead of one per setting.
- **fix(network):** on a subsite, a setting whose network value is empty shows "Using network default: (none)" instead of an empty box; Network Stats (and `wp zerospam network-stats`) label a site Enhanced only when its license key was found valid, not whenever the setting is on; unlocking a setting the network does not set no longer creates a network value from the main site's.
- **perf(network):** the settings change emails find the sites that follow a network value by reading their stored settings directly (at most 1,000 sites, 100 per query) instead of rebuilding every site's settings registry once per changed setting; the network dashboard widget and the network page share `Network_Report::log_tables()`.
- **fix(db):** the blocked table's `key_type` definition matches what dbDelta reads, so a DB version bump no longer re-runs an ALTER on every site's blocked table. DB 1.6 adds the audit actions `block`, `unblock` and `migrate`.
- **dev(db):** `DB::schema()` returns the CREATE TABLE statements `DB::update()` passes to dbDelta; `DB::AUDIT_ACTIONS`. New `License_Status::site_level()`, `Network_Settings_Manager::record()`, `describe_audit_entry()`, `count_audit_log()`, `Network_Notifications::save_preferences()`, `Utilities::admin_link()` views `settings` and `network-settings`; `Rules_Controller::parse_utc()` and `utc_date()` are public. The 6.0 field renderer's `Field` takes an `aside`.
- **chore(tooling):** `composer compat` (and so `composer check` and the pre-push hook) runs the `phpcs.compat.xml.dist` ruleset, which excludes `.claude/`, `artifacts/` and `build/` like `phpcs.xml.dist` does (relative patterns, so a checkout under `.claude/worktrees/` is still scanned), so an agent worktree inside the checkout cannot fail the main checkout's gate. `/node_modules` is ignored whether it is a directory or a symbolic link; a link to it had been committed by mistake.
- **fix(rules):** removing your own no-lockout address while it is blocked now asks first ("Your address … is blocked; removing it here locks you out of this site"): `DELETE rules/no-lockout/{ip}` answers 409 `rest_would_lock_out` unless `confirm=1`, and the list says which address is blocked (`blocked`). Before, in .htaccess mode the server denied you at once, so Undo and the rescue link could not get through.
- **fix(rules):** a city or region made only of markup is refused instead of saved as an empty block; values and words with `<` or `>` are refused (words were stored as `a&lt;b`), and the error names the entries as sent; blocked IPv4 addresses sort by number (192.0.2.9 before 192.0.2.10, IPv4 before IPv6; IPv6 still sorts as text); "Customize for this site" survives a change of tab; a locked minimum word length is read-only (still focusable) with its own explanation; tab and chip counts read "Blocked IPs, 8"; the first selection on a narrow screen is announced; the Location field shows an example for its type; no-lockout Undo compares addresses in canonical form.
- **fix(rules):** on a network, Refresh .htaccess is refused on subsites (403 `zerospam_htaccess_subsite`: every site shares the main site's .htaccess) and the Rules screen hides the button there; the bootstrap carries `isMainSite`.
- **fix(admin):** after a change, the first reload no longer shows the page-load answer again on screens that read preloaded data with `request()` (the Activity log): a request of a preloaded path uses up the page's copy, and the preload drain never sends a real request.
- **feat(admin):** the 6.0 Rules screen, with six tabs: Blocked IPs and Blocked locations (search, sort, a table on wide screens and cards with a Sort menu on narrow ones, Edit block and Remove on every row, Remove selected, Undo for every removal, and one drawer to add or change a block: temporary with an end date or permanent, with a reason; addresses and location values are checked as you type, and ranges are refused with the same message as the API), Allowed IPs, Email domains and Words (add entries, search and remove them; changes wait in an unsaved-changes bar until you save; "Replace with recommended domains" and "Replace with recommended words" ask first; the minimum disallowed word length sits with the words), and No-lockout addresses (the administrator addresses Zero Spam never locks out, with Remove and Undo). On a network, a list the network administrator locked shows "Locked by network" and cannot be changed, and a subsite that uses the network's list sees it read-only until it chooses "Customize for this site". In an .htaccess block mode the Blocked IPs tab keeps the 170-address advice and a Refresh .htaccess button. The page loads with its data (no extra requests).
- **feat(rest):** `zero-spam/v1/rules/no-lockout/{ip}` DELETE returns an `undo_token` that `undo/{token}` redeems (once, by the same user on the same site, within two minutes); `rules/blocks?orderby=end` lists temporary blocks by their end and permanent ones last (first when descending), and `orderby=key` sorts location blocks by country name (other locations by value); new `settings/actions/refresh-htaccess` rewrites the .htaccess deny rules (400 when the block method is PHP).
- **ui(settings):** the "IP Whitelist" setting is now called "IP Allowlist", with a clearer description; its option key (`ip_whitelist`) is unchanged.
- **feat(zerospam):** detections made by the Zero Spam network check are now logged with their own reason, "Zero Spam network (high confidence)" (`failed` = `zero_spam`, plus the `confidence_score`), instead of the "High Confidence Score: N%" sentence, so the Detection Log and its filters show them as one reason and the 6.0 Overview can count what only the network caught. Rows logged by earlier versions are still recognised by their sentence (in English, the site language and the user's language).
- **feat(admin):** the 6.0 app shell (top-level Zero Spam menu with Overview, Activity, Rules, Protection, Settings and Help, and a network page) and the Overview, with a live feed of new detections, a protection status that says when comment, login or registration protection is off, and light, dark and automatic themes.
- **feat(admin):** the 6.0 Activity screen: search and filter detections by type, country and, with Enhanced Protection, network-only, with live counts (and by date through the address); sort by date, type, IP address, country or region; a table on wide screens and cards on narrow ones; delete or block several at once; open a detection to see why it was blocked, where it came from (with an "Open in Google Maps" link instead of an embedded map) and what was sent (as plain text), and block, allow or delete it from there with Undo; a "N new · Show" bar for detections that arrive while the screen is open. Reports: one period (7, 14 or 30 days) for every card — by type, by location (a country list replaces the world map), the addresses with the most detections, by the hour, and with Enhanced Protection what the Zero Spam network caught beyond Basic; charts can be read with the keyboard and shown as tables.
- **feat(rest):** `zero-spam/v1/activity` accepts `no_count` (skips the total for lists that are not paged; used by the Overview's latest blocks and the dashboard widget's Refresh), `days`, `detections_only` and `network_only`; rows carry `network`; facets add `network_only` and `max_id`; `activity/{id}` adds `allowed` and `allowlist_locked`. New `POST zero-spam/v1/rules/blocks/bulk` blocks up to 500 addresses in one request, with one undo token.
- **security(admin):** data the 6.0 admin preloads into inline scripts (including logged submissions) is JSON-encoded with `<`, `>` and `&` escaped, so logged text cannot end or change the script.
- **feat(admin):** the 6.0 Protection area: Detection, Integrations and Intelligence tabs with a card per settings section (switch, status, last detection and 7-day count, supported signals, and every other setting under "Fine-tune"), a generic renderer for every setting type (switches, text, numbers, dates, segmented choices, tag pickers, write-only key fields with Replace and Remove, help and action buttons), the unsaved-changes bar with per-setting errors and Undo, "Locked by network" badges on network sites, integrations whose plugin is not active shown as "Install and activate" cards, "Test my protection" (each check laid down in turn, the result spoken to screen readers), and the Enhanced Protection card: Compare levels and "I already have a license key" (verified before it is saved, and Enhanced is switched on) on Basic, the license panel (key, plan, network status, early access, "Remove license key" under Advanced; no prices, quotas or billing links) on Enhanced. Sections that extensions register through `zerospam_setting_sections` / `zerospam_settings` without an area appear under Integrations. The page preloads everything it reads: no request of its own on load.
- **feat(security):** two new switches in the Security module, "Disable XML-RPC" and "Hide the WordPress Version" (`zero-spam-security[disable_xmlrpc|hide_wp_version]`), on by default. Zero Spam always did both; they can now be turned off (for example for the WordPress mobile app or Jetpack, which need XML-RPC). A switch that is turned off is stored as `disabled`. The `v6_security_switches` migration records both as on for single sites; network sites follow the plugin and network defaults.
- **feat(settings):** a switch that is on unless turned off (its registry `default` is its own "on" choice, such as "Zero Spam News" and the new Security switches) is stored as `disabled` when turned off, through the settings form and `PATCH /settings` (which used to store `false`), so "never set" and "turned off" stay apart. `Settings_Schema::is_default_on()`.
- **feat(davidwalsh):** Custom Form Selectors (`davidwalsh_form_selectors`) is a text setting instead of a field inside an html block, so a network can lock it; stored values are unchanged, and the selectors now follow a locked or default network value. Its "How to find your form's selector" help is the html entry `davidwalsh_form_selectors_help`.
- **dev(rest):** `settings/schema` entries gain `placeholder` and `html` (the help markup of html settings, limited to paragraphs, lists, formatting and links); settings registered without a section (Security, ipbase, extensions) belong to their module's section instead of General; Regenerate Honeypot ID belongs to Protection › Detection; `settings/actions/regenerate-honeypot` answers with the new `honeypot` ID; Security's switches in `protection/modules` include the new ones.
- **fix(security):** the "Disable WordPress Emojis" setting title no longer reads "Emoj's".
- **dev(google):** the Google module loads on every request (its `init` only registers hooks; the API key is read when a map is printed), so `google_api` can be saved through `PATCH /settings` (a secret: write-only, masked when read).
- **dev(tests):** the Vitest unit tests compile JSX (component tests render with `react-dom/server`); the e2e mu-plugin can register a fake third-party section (`POST /fake-section`), reset the self-test's rate limit, and answer `e2e-invalid` as an invalid license key.
- **feat(admin):** the 6.0 Settings area, with six tabs (General, Logging & data, API monitoring, Advanced, Debug, Import & errors, `&tab=`; `&section=` opens a card or setting): every Settings setting rendered by the shared field renderer (Protection's renderer, its tests and its styles now live once in `assets/src/admin/app/fields/` for both areas; it now shows a setting's unit and hides a row title that repeats its card's title), the unsaved-changes bar across tabs with per-setting errors (the Trusted proxies entries that were refused are listed under the field) and Undo, your theme (light, dark or match your device) and "Reduce animations" applied at once and saved for you, the "Zero Spam News" switch, the Rescue mode card ("Active", or "Rescue key not set — the emailed rescue link still works"), the no-lockout addresses (read-only, with a link to Rules), the system report with "Copy system report", import and export (download a JSON file; import a file with a result per setting: applied, skipped because the network locked it, keys and webhook addresses skipped unless you ask for them, and invalid values) and the error log with "Clear error log". On a network subsite, locked settings carry "Locked by network" and cannot be changed, and keys the network provides show as "•••• Set by your network administrator". The page preloads everything it reads: no request of its own on load.
- **feat(api-monitoring):** the five alert thresholds (Quota Warning, Quota Critical, Usage Spike, High Error Rate and Slow API Response) now decide when an alert is raised; before, fixed values were used and the settings were never read. The defaults are the old fixed values, so nothing changes until you change one. Each threshold has a range (quota and error rate 1–100%, usage spike 100–10,000% of the daily average, response time 100–60,000 ms) and a unit; the `v6_thresholds_sanitize` migration brings stored values into range. `API_Usage_Alerts::threshold()`.
- **feat(api-monitoring):** the Quota Reset Date now takes effect: it repeats every month, and quota alerts count the latest quota the API reported since the last reset instead of today's only. `License_Status::quota_period()`, `API_Usage_Tracker::quota_snapshot()`.
- **fix(api-monitoring):** a used-up quota (nothing remaining) now raises the Quota Critical alert; before, a remaining count of 0 was read as "no data" and no alert was sent.
- **fix(api-monitoring):** quota alerts are sent once per quota period (per day without a Quota Reset Date) instead of on every hourly check while the quota stays low; a new period sends them again.
- **feat(license):** the license status's quota reset date (`reset_date`, shown on the license panel) is the next reset: a Quota Reset Date in the past rolls forward a month at a time instead of showing a date that has gone by.
- **feat(uninstall):** "Delete Data on Uninstall" (now shown under Settings › Logging & data; still stored in `zero-spam-api-monitoring`) now decides whether deleting the plugin removes its data, and covers all of it (settings, tables, preferences and the error log), not only API usage data. It is on by default and the `v6_uninstall_flag` migration turns it on for every site (5.x always deleted everything). A value other than `enabled` only keeps the data once the migration has run on that site (or, for the network value, on the network): a subsite nobody visited after the update, holding a 5.x `false`, is still cleaned up, as 5.x did. Turned off, settings, tables, user preferences and the error log are kept for a reinstall; caches and scheduled events are removed either way. On a network each site follows its own value (then the network's), and the network's value decides for the network-wide tables and options.
- **feat(rest):** new `zero-spam/v1/settings/error-log` (GET, administrators): the last 64 KB of the site's error log from a whole line, its size and whether it was cut. `settings/schema` entries gain `suffix` (a number's unit) and `placeholder`.
- **perf(api-monitoring):** `API_Usage_Tracker::is_monitoring_enabled()` (called on every Zero Spam API request) and the daily cleanup read the settings registry built once per request instead of rebuilding it; the usage queries use prepared date ranges.
- **ui(settings):** approved copy: "Use Recommended Settings" ("This replaces all of your current settings."), "Dashboard Widget", "Debug IP" and the five thresholds have plain-language descriptions with a recommended value; the Quota Reset Date and Delete Data on Uninstall descriptions say what they now do.
- **feat(admin):** 6.0 Help screen: every guide from the Documentation tab, plus the network settings guide it never listed, shown as headed sections with their parts as disclosures; hooks, REST routes and WP-CLI commands with one-line descriptions and copy buttons; eight news articles and security notices from zerospam.org with category filters, "Get alerts in your inbox" and clear states when the news is unavailable or turned off; support links, "Rate Zero Spam", Follow links (no tracking scripts), and on Enhanced the member card with the early-access list. Guides come from the new internal `zero-spam/v1/ui/help/docs` route (administrators only), which renders the templates and sections added with `zerospam_documentation_sections` and always passes them through `wp_kses_post()`; the page makes no request of its own on load.
- **feat(admin):** first-run setup for fresh installs: three steps (protection level, Basic or Enhanced with a license key; what to protect, with the core entry points, the browser check and every form plugin found ticked; how to block) while the mark builds course by course, then a done screen. Each step saves its own settings and, on a site without settings of its own, the first applies the recommended settings underneath and "Skip setup" applies them; a site that already has settings keeps them (the setup says so, steps 2 and 3 start from its values, and Skip only ends the setup). Saving settings anywhere else (the Settings screens, REST, WP-CLI) ends a pending setup. It replaces the "Thanks for installing" notice. Activation flags it (`zerospam_onboarding`) only when the site has no Zero Spam settings and the plugin was activated on its own, never on network or bulk activation; each administrator's step is kept per site (`zerospam_onboarding_steps`); the new internal `zero-spam/v1/ui/onboarding` route saves the step and ends the setup. Uninstall removes `zerospam_onboarding`, `zerospam_onboarding_steps` and `zerospam_whats_new`.
- **feat(admin):** "What's new in 6.0" on the Overview of upgraded sites: a tile and a drawer with the new menu, where each 5.x screen moved and the new switches, shown to each administrator until they dismiss it (`whats_new_seen` preference, per user: on a network, dismissing it on one site dismisses it on every site, as intended); nothing outside Zero Spam's screens. The `v6_whats_new` migration flags upgraded sites (`zerospam_whats_new`); fresh installs get the setup instead.

## v5.7.14

- **fix(login):** logins are no longer refused with "Your IP has been flagged as spam/malicious" when the login page's David Walsh key has expired or been used up, for example with cached login pages, the back button, or two-step logins such as WPMU DEV Defender Pro's two-factor login (a 5.7.12 regression). Such keys now count as missing: the login falls back to the login intent token, or asks the visitor to try again. Once the password step succeeds, later steps of the same login (such as a two-factor code) go through. The key script always fetches a fresh, uncached key, waits for a key refresh in progress before submitting, and refreshes the key when a page is restored with the back button. The login intent token lasts 10 minutes instead of one use, and blocked attempts are logged with the specific reason. New `zerospam_login_skip_check` and `zerospam_login_intent_ttl` filters and `zerospam_login_checks_waived` action ([support topic](https://wordpress.org/support/topic/login-conflic-with-wpmu-dev-defender-pro/))
- **fix(ip):** behind a CDN, load balancer or reverse proxy (for example Hostinger CDN), every visitor was seen with the proxy's IP address, so when that address was flagged by a reputation list every visitor, administrators included, was blocked with "Your IP has been flagged as spam/malicious". Zero Spam now reads the real visitor address the proxy forwards (`CF-Connecting-IP`, then the rightmost untrusted `X-Forwarded-For` entry, then `X-Real-IP` / `True-Client-IP`), but only for requests that really come from a trusted proxy (Cloudflare automatically, or the new Trusted Proxy IPs setting), so visitors still can't fake their IP. The legacy `Client-IP`, `X-Forwarded`, `X-Cluster-Client-IP`, `Forwarded-For` and `Forwarded` headers are no longer read. Behind Cloudflare plus your own proxy, the visitor address comes from Cloudflare's `CF-Connecting-IP`, which your proxy must pass on. The `CF-IPCountry` / `X-Forwarded-Country` checks from 5.7.12 use the same trusted-proxy list, and the `zerospam_trusted_proxies` filter now works and accepts CIDR ranges.
- **fix(ip):** IPv4-mapped IPv6 addresses (`::ffff:…`) are treated as IPv4, and IPv6 addresses are compared in canonical form, so the IP Whitelist matches `2001:DB8::1` and `2001:db8:0:0::1` alike.
- **fix(blocked):** blocked IP addresses are now stored and matched in one canonical form (lowercase, compressed IPv6), so a block keeps working whichever way the server writes the visitor's address. Existing IPv6 blocks are rewritten once on update; duplicates are merged, keeping the longer-lasting block. Searching the Detection Log or Blocked IPs finds an IPv6 address in any form.
- **fix(multisite):** multi-line settings saved on the network settings screen, such as the IP Whitelist, now keep one entry per line. Before, the lines were run together, so a multi-line IP Whitelist set there never matched.
- **fix(settings):** the Rescue Mode card (whether a `ZEROSPAM_RESCUE_KEY` is defined, and how to get back in) now shows on Settings → Zero Spam → Settings; it was missing there. The setting is now registered before the `zerospam_settings` filter runs: before, the first `Settings::get_settings()` call in a request returned the registry without Rescue Mode and filters never saw it; only later calls included it. Without a key, the card now says "Rescue key not set — the emailed rescue link still works" in a readable dark red instead of "Inactive" in pure red (4.0:1).
- **feat(rescue):** locked out by Zero Spam? The blocked page now has a "Help for site owners" section: enter the email address of an administrator account and you'll receive a single-use link, valid for 15 minutes, that lets your browser in for one hour so you can log in. No `wp-config.php` edit needed. Opening the link shows a "Let me back in" button, so email security scanners can't use it up. Requests are rate limited, only an administrator's address ever receives an email, and every use is recorded in the Detection Log (rescue entries are not counted as detections). Developers can hide the form with `zerospam_rescue_form_enabled`.
- **feat(rescue):** when you activate or update Zero Spam, your current IP address (public addresses only, never through an untrusted proxy) is saved as one Zero Spam never locks out, in the PHP check and in .htaccess mode; visitors from it are still checked for spam, and the IP Whitelist is not changed. The 10 most recent addresses are listed, with a Remove button, under the IP Whitelist on the Settings page. Developers can turn this off with `zerospam_admin_safe_ip_enabled`.
- **feat(settings):** new "Trusted Proxy IPs" setting (Settings → Zero Spam → Settings) for the IP addresses or ranges of your CDN or proxy (one per line, IPv4 or IPv6, e.g. 203.0.113.0/24). List internal hops (such as a load balancer on 10.0.0.0/8) too. Invalid lines, and ranges so broad they would trust every visitor (wider than /8 for IPv4 or /32 for IPv6), are dropped with a notice; the network settings screen validates the list the same way. Administrators also see a warning on the Zero Spam screens when many visitors appear to share one IP address (based only on detections logged after the update). New filters: `zerospam_allow_private_forwarded_ip`, `zerospam_shared_ip_warning`.
- **ui(admin):** settings switches can now be reached and toggled with the keyboard, are announced as on/off switches and stay visible in Windows High Contrast mode; every other checkbox and radio (list tables, IP block options, modals) uses the standard WordPress control.
- **ui(admin):** the Log, Blocked IPs and Blocked Locations tables use the standard WordPress toolbar: a compact search box on the right ("Search locations" on Blocked Locations), bulk actions and filters on the left. The detection details and block modals now open over a dimmed backdrop that covers the whole screen, admin bar and menu included, so nothing behind an open modal can be clicked; clicking the backdrop closes it.
- **ui(admin):** clearer buttons: one red primary button for the main action on each screen (Save Settings, Add Blocked IP Address, Add Blocked Location) and neutral white secondary buttons for everything else (including the API monitoring notice's button on Zero Spam's screens), all readable (6.6:1 contrast) and the same height as WordPress's controls.
- **ui(admin):** the plugin's admin screens, network settings page and dashboard widget turn off animations when your device asks for reduced motion; loading spinners slow down instead of stopping.
- **ui(settings):** the Rescue Mode setting now explains both ways back in: the emailed rescue link and the `ZEROSPAM_RESCUE_KEY` constant.
- **docs(admin):** new Developer Hooks section on the Documentation tab.
- **chore(admin):** admin assets reload automatically on development sites (SCRIPT_DEBUG).
- **dev(db):** `DB::query( 'log' )` now returns detections only (no `rescue` entries); pass `'include_non_detections' => true` to include them. Detection totals, charts, top lists, the dashboard widget and network statistics leave rescue entries out.
- **dev(htaccess):** new `Utilities::htaccess_rules()` and `zerospam_htaccess_file` filter (the path of the .htaccess file Zero Spam writes to).

## v5.7.13

- **fix(uninstall):** deleting the plugin now removes all of its data: every module's settings, the blocked email domains list, API notices, the settings audit log, network settings, the network templates and audit tables, scheduled tasks (including the network weekly summary and events left by older versions), cached data, dismissed-notice user meta and the error log file. Previously most of it was left behind.
- **fix(uninstall):** on multisite, deleting the plugin now cleans every site and returns to the original site, so the network-wide clean-up runs on the right site.
- **fix(log):** the Detection Log now shows 50 entries per page with no repeated or missing rows. Page 2 used to repeat and overflow rows and later pages were empty.
- **fix(log):** searching or filtering the Detection Log now reports the matching number of entries instead of the total, moving between pages keeps the type filter, and sorting by Region sorts by region instead of country.
- **fix(log):** removed the "wpdb::prepare was called incorrectly" debug notice on the Detection Log screen.
- **fix(log):** the Detection Log now keeps at most "Maximum Log Entries" rows (it used to keep one extra), deleting the oldest entries first.
- **fix(dashboard):** editing a permanent block from the Detection Log or Blocked IPs screens no longer pre-fills an end date of January 1, 1970.
- **security(dashboard):** refreshing the .htaccess block rules now requires an administrator and a valid security token, and the "Refresh .htaccess" button shows whether the refresh worked. Previously any admin request carrying the refresh flag rewrote .htaccess. Adding a blocked IP or location now also requires the manage_options capability, and dashboard notices are escaped.
- **fix(security):** the "Remove Resource Query Parameters" and "Disable WordPress Emoji's" settings each now do what their label says. Before, enabling one applied the other's behaviour, so sites that had either setting enabled will notice the change after updating.
- **fix(stopforumspam):** Stop Forum Spam results are now reused from the object cache instead of calling the API on every check; different IPs and emails no longer share a cached result, and error or rate-limit answers are no longer cached. The "Cache Expiration" field now shows a days placeholder.
- **fix(login):** the login intent cookie is no longer set once headers have been sent, which stops "Cannot modify header information" warnings under WP-CLI and when output has started.
- **fix(elementor):** the Elementor Pro forms integration is now actually loaded when Elementor Pro is active (it was never loaded before). Missing or invalid David Walsh tokens now block the submission, blocked email domains are logged, and spam messages are escaped.
- **fix(multisite):** on a network site's Zero Spam settings page, settings locked by the network administrator now show a "Locked by Network Admin" badge, cannot be edited, and are announced as locked to screen readers, with a summary notice of network-managed settings at the top of the page.
- **fix(multisite):** saving a network site's Zero Spam settings no longer turns every setting into a site override. Only settings changed from the network value are kept as the site's own, so later network default changes still reach the site, and a save can no longer store a value for a locked setting. The network's "Apply to All Sites" action no longer creates overrides on the target sites either.
- **fix(multisite):** on a network site, the REST settings endpoint now refuses changes to locked settings with a clear 403 that lists them and accepts a value equal to the network default instead of returning an error; `wp zerospam set` warns, instead of reporting success, when a setting is locked.
- **chore(dev):** development tooling only: GitHub Actions replaced by a committed local quality gate (WPCS, PHP compatibility, PHPStan, version guard, pre-push hook), a PHPUnit integration suite (single site and multisite, PHP 8.2 and 8.4, WordPress 6.9 and 7.1) and Playwright end-to-end, accessibility and visual-regression suites; `AGENTS.md` documents the conventions.

## v5.7.12

- **security(davidwalsh):** the David Walsh check no longer relies on one site-wide key. Before, the same key was handed to every visitor (in the page and from the public `zero-spam/v5/davidwalsh-key` endpoint) and accepted for up to 48 hours, so a bot could fetch it once and pass the check on every protected form. Each visitor now gets their own signed key that expires after 12 hours and is accepted for at most 3 submissions. The endpoint stays public (cached pages need it) but only issues these short-lived keys, and an admin-ajax fallback is used when the REST API is blocked. Keys from before the update keep working for 24 hours so cached pages don't break. Reported by Peter Tang via Patchstack.
- **security(login):** the login check could be skipped on `wp-login.php` by adding a `woocommerce-login-nonce` or `pp_current_url` field to the request, even when WooCommerce or ProfilePress weren't installed. Those forms are now only skipped outside `wp-login.php`, when the plugin is active (and, for WooCommerce, with a valid login nonce).
- **security(login):** the "login intent" fallback (for login forms whose fields are stripped by another plugin) could be triggered by any client that requested `wp-login.php` first. With David Walsh enabled it now also needs a valid key set by the login page's script, and it's never used when a submission filled in the honeypot or sent an invalid key.
- **security(geolocation):** the `CF-IPCountry` and `X-Forwarded-Country` headers were trusted from any visitor, so country blocks could be avoided (or a country cached for an IP for a week) by sending a different country. `CF-IPCountry` is now only used for requests that come from Cloudflare's IP ranges or a trusted proxy (`zerospam_trusted_proxies` filter), and `X-Forwarded-Country` only from a trusted proxy. Sites whose server restores the visitor IP and only accept proxied traffic can opt in with the new `zerospam_trust_country_headers` filter. Header countries are no longer cached, and existing cached locations are cleared on update.

## v5.7.11

- **security(log):** fixed an unauthenticated stored cross-site scripting vulnerability in the detection log (CVE-2026-96752). A form submission with a nested field name containing HTML (e.g. `field[<img …>]`) was stored verbatim, because array keys were never sanitized, and the log details modal output nested data unescaped. Keys are now sanitized on storage and the modal escapes all submission data on output, including entries logged before this update. Reported by Adrien Brunner via Wordfence.

## v5.7.10

- **fix(sharing):** "Usage Data Sharing" no longer creates a cron event for every detection — reports are now queued (capped at 100, duplicates skipped, not autoloaded) and sent in batches by a single cron event. Busy sites could build up thousands of `zerospam_async_share_detection` events, bloating the autoloaded `cron` option and slowing every page load. Existing piled-up events are removed automatically on update ([support topic](https://wordpress.org/support/topic/usage-data-sharing-creates-thousands-of-duplicate-cron-events/))
- **fix(sharing):** shared detection reports now include the visitor's IP captured at detection time — previously the IP was read when the cron job ran, so reports could carry the site's own server IP instead of the spammer's
- **security(sharing):** queued detection reports only store the details the report needs (type, reason, IP, email, names) — previously the full detection data was stored in the `cron` option, which could include submitted form fields and, for blocked logins, the user object
- **fix(rescue-mode):** rescue mode now works for logging in — a valid `?zerospam_rescue={KEY}` bypasses checks in that browser for one hour (HttpOnly cookie), so the redirect to `wp-login.php` and the login form submission are no longer blocked. Previously the key only applied to the one request that carried it, so the login form still blocked locked-out administrators ([support topic](https://wordpress.org/support/topic/your-ip-has-been-flagged-as-spam-malicious-2/))
- **fix(rescue-mode):** an array value for `zerospam_rescue` no longer causes a PHP TypeError
- **fix(license):** a valid license key is no longer reported as "invalid" when the Zero Spam API can't be reached — saving the key while the API is unavailable now keeps the key, leaves Enhanced Protection enabled, and shows a "not verified yet" notice instead of replacing the key with "Invalid license entered."
- **fix(api):** the circuit breaker now only counts real outages (connection errors, 5xx, 429) — "query limit exceeded" and "invalid license" responses no longer pause all API requests, which previously caused false "invalid license" errors after a free key used up its queries
- **fix(license):** a rejected license is only cached when the API explicitly reports it invalid, and for 1 hour instead of 24; saving a key always re-checks it with the API
- **fix(license):** license status is refreshed hourly instead of monthly, so remaining query counts stay current
- **ui(settings):** the settings header now distinguishes "invalid license", "couldn't verify license (API unreachable)" and "query limit reached" (with an upgrade link)
- **chore(compat):** tested up to WordPress 7.1

## v5.7.9

- **fix(admin):** the Enhanced Protection promo notice and other plugin admin notices are now only shown to users who can manage options — previously they appeared for every role with dashboard access ([#405](https://github.com/Highfivery/zero-spam-for-wordpress/issues/405))
- **fix(admin):** dismissing the Enhanced Protection promo notice is now permanent — it no longer reappears every 30 days ([#405](https://github.com/Highfivery/zero-spam-for-wordpress/issues/405))
- **security(dashboard-widget):** on multisite, the dashboard widget refresh request no longer returns network-wide stats to site administrators — the client-sent `is_network` flag is now only honored for users with the `manage_network_options` capability; everyone else gets their own site's data
- **security(admin):** settings page actions (auto-configure, clear logs, delete IP/location blocks, etc.) now require the `manage_options` capability in addition to a valid nonce — previously the auto-configure link, with a valid nonce, was shown to non-admin users
- **fix(admin):** promo notice dismiss and click-tracking requests now check the `manage_options` capability instead of the `administrator` role name
- **fix(admin):** the promo notice now respects the 3-day waiting period after activation on new installs — a leftover workaround was resetting the activation time so it showed immediately
- **feat(admin):** added `zerospam_display_promo_notice` filter to turn off the promo notice programmatically
- **fix(uninstall):** uninstalling now removes the promo notice dismissal user meta, activation time, and API monitoring notice options
- **fix(release):** corrected the plugin version — the previous release was mislabeled 5.5.8, so sites running 5.7.7 were never offered it. This release includes everything from that release, listed below
- **fix(settings):** resolved multiple PHP 8.x "Undefined array key" warnings for `type` and `module` in settings registration and rendering ([#394](https://github.com/Highfivery/zero-spam-for-wordpress/issues/394))
- **fix(settings):** added centralized `Settings::is_valid_setting()` validation method to enforce required-key contract on `zerospam_settings` filter — invalid settings are logged in debug mode
- **fix(settings):** `settings_field()` now applies `wp_parse_args()` defaults, preventing undefined key warnings for optional field attributes
- **fix(settings):** settings missing the `section` key now default to `general` instead of triggering warnings
- **fix(settings):** settings such as "Log Blocked IPs" no longer reset after plugin updates — the legacy settings migration now runs once and only fills in missing values ([#392](https://github.com/Highfivery/zero-spam-for-wordpress/issues/392))
- **fix(woocommerce):** custom spam message for WooCommerce registrations could never be saved due to an option key mismatch — messages now persist correctly ([#393](https://github.com/Highfivery/zero-spam-for-wordpress/issues/393))
- **feat(woocommerce):** added independent "Protect Checkout" toggle — checkout and registration protection can now be enabled/disabled separately ([#393](https://github.com/Highfivery/zero-spam-for-wordpress/issues/393))
- **feat(woocommerce):** added dedicated "Checkout Flagged Message" setting with context-appropriate default for checkout blocks ([#393](https://github.com/Highfivery/zero-spam-for-wordpress/issues/393))
- **feat(woocommerce):** added dedicated "Log Blocked Checkouts" toggle for independent checkout logging ([#393](https://github.com/Highfivery/zero-spam-for-wordpress/issues/393))
- **feat(woocommerce):** checkout now validates billing email against blocked email domains, matching registration behavior ([#393](https://github.com/Highfivery/zero-spam-for-wordpress/issues/393))
- **refactor(woocommerce):** normalized David Walsh filter hooks to `zerospam_preprocess_*` naming convention for consistency with all other modules
- **fix(woocommerce):** one-time migration ensures existing sites retain checkout protection and logging preferences after update
- **fix(dashboard-widget):** widget now properly hides when disabled — previously displayed for administrators even when all roles were deselected in visibility settings ([#391](https://github.com/Highfivery/zero-spam-for-wordpress/issues/391))
- **fix(dashboard-widget):** resolved database errors (`Table 'prefix_zerospam_log' doesn't exist`) by adding table existence checks before querying — shows a clean notice with remediation steps when the log table is missing ([#391](https://github.com/Highfivery/zero-spam-for-wordpress/issues/391))
- **fix(settings):** multi-select fields (e.g. widget visibility) now correctly store an empty array when no options are selected, preventing fallback to default values
- **fix(dashboard-widget):** AJAX refresh now correctly returns network-level data on multisite network admin dashboards
- **fix(dashboard-widget):** widget transient cache is now cleared immediately when settings are saved, so visibility changes take effect without waiting for the 5-minute cache expiry
- **feat(settings):** added "Dashboard Widget" enable/disable toggle — provides an unambiguous on/off control separate from role-based visibility
- **feat(dashboard-widget):** added `zerospam_dashboard_widget_visible` filter — developers can programmatically override widget visibility
- **feat(dashboard-widget):** refresh button now updates stats and charts in-place via AJAX without requiring a page reload
- **refactor(dashboard-widget):** extracted duplicated role-check logic into reusable `has_widget_access()` method, eliminating ~60 lines of duplication
- **perf(dashboard-widget):** Chart.js is now bundled locally instead of loaded from CDN — works in locked-down environments and eliminates external dependency
- **fix(contactform7):** disallowed word checks no longer scan security token fields like Cloudflare Turnstile (`cf-turnstile-response`), reCAPTCHA, and hCaptcha responses — these long random strings almost always triggered false positives against short blocklist entries
- **fix(gravityforms):** disallowed word and blocked email domain checks now use the centralized field validation with excluded fields support
- **fix(formidable):** disallowed word and blocked email domain checks now use the centralized field validation with excluded fields support
- **fix(fluentforms):** disallowed word checks now use the centralized field validation with excluded fields support
- **fix(wpforms):** disallowed word and blocked email domain checks now use the centralized field validation with excluded fields support
- **feat(settings):** added "Allowed Words" setting — lets you whitelist specific words so they are never flagged as spam, even if they appear in the disallowed words list (e.g. if your email or domain contains a blocked string like "ugg")
- **feat(settings):** added "Minimum Disallowed Word Length" setting — skip very short blocklist entries (3-4 characters) that cause the most false positives
- **feat(utilities):** added `zerospam_excluded_fields` filter — developers can add custom POST field keys (e.g. third-party CAPTCHA tokens) to exclude from disallowed word scanning
- **feat(utilities):** added `Utilities::check_fields_for_spam()` centralized method — all form modules now share the same field validation logic with automatic system field exclusion
- **feat(comments):** allowed words and minimum word length settings now also apply to WordPress comment validation via `wp_check_comment_disallowed_list()`
- **refactor(modules):** deduplicated field validation loops across CF7, Gravity Forms, Formidable, Fluent Forms, and WPForms modules into shared `check_fields_for_spam()` utility
- **perf(utilities):** allowed words list and minimum length setting are cached per-request to avoid repeated database lookups when checking multiple form fields

## v5.7.7

- **fix(davidwalsh):** fixed 403 responses on `/wp-json/zero-spam/v5/davidwalsh-key` for non-logged-in visitors on cached pages — stale `wp_rest` nonce in the AJAX key-refresh request triggered WordPress cookie authentication rejection before the public `permission_callback` was evaluated; removed unnecessary nonce header since the endpoint is intentionally public
- **ui(project honeypot):** added direct link to Project Honeypot website in the settings section description
- **ui(project honeypot):** renamed "Access Key" field to "HTTP:BL Access Key" with links to sign up and find the key on the HTTP:BL configuration page

## v5.7.6

- **fix(cli):** removed `## OPTIONS` docblock from `set` command that caused WP-CLI to reject valid flags like `--stop_forum_spam`

## v5.7.5

- **security(database):** fixed SQL injection vulnerabilities in `blocked()` method — all queries now use `$wpdb->prepare()`
- **security(database):** refactored `query()` method to use prepared statements, column whitelisting, and sanitized LIMIT/OFFSET
- **security(database):** secured DELETE query in `log()` method with `$wpdb->prepare()` and `absint()`
- **security(utilities):** added `esc_attr()` to honeypot field output to prevent potential XSS
- **security(utilities):** hardened `log()` method with `sanitize_file_name()`, mode allowlist, and `fopen` failure handling
- **fix(gravityforms):** blocked email domains are now checked during Gravity Forms submissions — previously these features were disconnected
- **fix(contactform7):** blocked email domains and disallowed words are now checked during CF7 submissions
- **fix(formidable):** blocked email domains and disallowed words are now checked during Formidable Forms submissions
- **fix(fluentforms):** fixed inverted logic in `validate_email()` that prevented blocked email domain checks from working correctly
- **fix(cli):** `wp zerospam set --blocked_email_domains` now writes to the correct option (`zerospam_blocked_email_domains`)
- **fix(cli):** `wp zerospam set --regenerate_honeypot` now properly regenerates the honeypot ID instead of storing a meaningless value
- **fix(settings):** `auto_configure()` now correctly handles `blocked_email_domains` via standalone option and skips HTML action settings
- **feat(cli):** added `wp zerospam regenerate-honeypot` standalone command for honeypot ID regeneration
- **feat(cli):** added `wp zerospam update-blocked-domains` command with `--recommended`, `--file`, `--domains`, and `--append` options
- **feat(cli):** `wp zerospam set` now supports `--update_blocked_email_domains` and `--update_disallowed_words` action flags
- **feat(gravityforms):** added per-module toggle settings for blocked email domain and disallowed word checking
- **feat(contactform7):** added per-module toggle settings for blocked email domain and disallowed word checking
- **feat(formidable):** added per-module toggle settings for blocked email domain and disallowed word checking
- **feat(fluentforms):** added per-module toggle setting for disallowed word checking

## v5.7.4

- fix(database): corrected table name reference in dashboard widget from `zerospam_log` to `wpzerospam_log`
- fix(database): added `blog_id` column to log table schema for single-site compatibility
- fix(dashboard): resolved SQL errors on single-site installations caused by missing `blog_id` column
- perf(database): added indexes for `blog_id` and composite `blog_date` for improved query performance
- feat(database): automatic migration adds `blog_id` column to existing installations
- fix(dashboard): corrected widget styling to use light theme (removed dark mode support)

## v5.7.3

- feat(multisite): added independent control for network settings change email notifications
- fix(multisite): resolved issue where changing network settings sent exponential emails in large networks
- feat(multisite): network administrators can now separately control weekly summaries and settings change notifications
- perf(multisite): prevents thousands of emails from being sent when network settings are modified

## v5.7.2

- fix(ipinfo): migrated to Lite API (unlimited free tier) to resolve 429 quota exceeded errors
- perf(ipinfo): added persistent transient caching to reduce API calls
- refactor(ipinfo): removed ipinfo/ipinfo vendor dependency in favor of native WordPress HTTP API
- feat(multisite): added Notifications tab to Network Settings with toggle for weekly summary emails
- feat(multisite): network administrators can now enable/disable weekly email notifications from the UI

## v5.7.1

- fix(settings): resolved undefined array key warnings for rescue mode setting

## v5.7.0

- feat(safety): implemented rescue mode (ZEROSPAM_RESCUE_KEY) to bypass blocks (emergency access)
- feat(security): extended protection to wp-login.php and xmlrpc.php endpoints
- fix(login): implemented intent token mechanism to prevent false positives with multi-step login flows (e.g. 2FA, Math Captcha)
- fix(login): refined error messaging for missing verification fields to avoid incorrect "malicious" labeling
- feat(performance): implemented transient caching for geolocation lookups (1 week) to reduce API calls
- feat(logging): added granular failure reasons to detection logs (e.g. "High Confidence Score: 95%")
- fast(core): removed incorrect main query check that could bypass blocks
- feat(multisite): comprehensive network-wide settings management for agencies managing multiple sites
- feat(multisite): network admin dashboard with overview statistics, site comparison, and application status
- feat(multisite): settings hierarchy system - network defaults with site-level override capability and lock enforcement
- feat(multisite): settings templates system for quick configuration deployment across sites
- feat(multisite): audit trail tracking all network setting changes with user attribution
- feat(multisite): import/export functionality for network settings backup and migration
- feat(multisite): WP-CLI commands for programmatic network settings management
- feat(multisite): REST API endpoints for remote network configuration
- feat(dashboard): unified dashboard widget that intelligently adapts to multisite/single-site context
- feat(dashboard): modern, responsive design using WordPress core components with dark mode support
- feat(dashboard): real-time API usage monitoring with visual progress bars and warning levels
- feat(dashboard): 30-day spam trend visualization using Chart.js 4.x
- feat(dashboard): top 10 sites by spam volume (network admin) and spam types breakdown (single site)
- fix(dashboard): improved permission handling for multisite super admins
- fix(dashboard): added proper hooks for both network and regular admin dashboards
- fix(comparison): corrected override count calculation to show actual differences, not just stored values
- fix(comparison): resolved undefined value errors and improved data validation
- fix(comparison): auto-load comparison data when viewing tab for better UX
- fix(import-export): added 3-second delay before page reload so success messages are visible
- fix(import-export): enhanced validation with file type checking, size limits, and JSON parsing
- fix(import-export): improved error messages and inline status feedback
- fix(ui): polished settings interface with better grouping, descriptions, and visual hierarchy
- fix(ui): inline save feedback that doesn't scroll users away from their work
- fix(ui): simplified setting descriptions to be non-technical and user-friendly
- fix(php8.1): resolved deprecation warnings for number_format() with null values

## v5.6.2

- fix(admin): resolved issue where "Advanced Protection is enabled but not licensed" notice displayed incorrectly when Enhanced Protection was disabled
- fix(admin): corrected Settings API usage in admin notices for consistency with dashboard widget
- fix(admin): added support for ZEROSPAM_LICENSE_KEY constant check in admin notice logic
- fix(debug): removed testing debug statements

## v5.6.1

- fix(api): corrected email report submission to use GET method with query parameters (was incorrectly using POST with body)
- fix(api): email reports now properly include report_ip parameter
- fix(api): fixed variable reuse bug by using separate $email_endpoint variable for email reports

## v5.6.0

- feat(api): API version increment - v2/query to v3/query, v5.4/report to v6/report, v1/get-license to v2/get-license
- feat(api): migrated all protected endpoints from POST to GET method with query parameters
- feat(api): master API key can bypass localhost blocking for testing purposes
- feat(david walsh): rewritten in vanilla JavaScript, removing jQuery dependency
- feat(david walsh): added MutationObserver for dynamically loaded forms (AJAX, React)
- feat(david walsh): implemented daily key rotation with dual-key caching for cached pages
- feat(david walsh): increased key length from 5 to 16 characters for enhanced security
- feat(david walsh): added REST API endpoint for AJAX-based key refresh
- feat(gravity forms): added David Walsh technique support
- feat(formidable): added David Walsh technique support
- feat(elementor): added David Walsh technique support
- feat(woocommerce): added David Walsh validation for checkout (in addition to registration)
- feat(admin): added conversion-optimized promotional notice for Enhanced Protection with lifetime discount offer
- refactor(givewp): removed David Walsh support (incompatible with v3 block-based forms)
- refactor(david walsh): centralized form selector management via filter
- fix(david walsh): removed dead MemberPress selectors from JavaScript
- perf(api): Apache-level validation requires license_key parameter (zero PHP overhead for invalid requests)
- perf(api): v3/query requires ip or email parameter at Apache level
- fix(api): corrected hardcoded api url to use ZEROSPAM_URL constant in query function
- fix(api): wrapped report data in 'data' array for proper API format
- fix(code): corrected remote_request return type docblock
- fix(code): corrected Object→WP_REST_Request param types and increment_license_queries parameter
- ui(david walsh): redesigned settings page with comprehensive how-it-works documentation
- ui(david walsh): added security key status display with rotation countdown
- ui(david walsh): added step-by-step testing instructions for non-technical users
- ui(david walsh): enhanced custom form selectors field with detailed usage examples
- ui(david walsh): added list of currently protected form selectors
- ui(admin): promotional notice displays on dashboard and Zero Spam pages for unlicensed users
- ui(admin): notice is dismissible and reappears after 30 days if no license is added
- ui(admin): notice waits 3 days after plugin activation before displaying

## v5.5.9

- fix(api): corrected app_type case mismatch and app_details/email_details encoding

## v5.5.8

- fix(caching): prevented caching of 403 forbidden pages to resolve compatibility with litespeed cache (closes #383)
- fix(david walsh): improved js reliability for comment forms to prevent false positives (closes #378)
- fix(david walsh): resolved conflict where wpforms submissions were blocked when david walsh protection was enabled (closes #364)
- fix(ipinfo): corrected issue where location data was reported as "unknown" in the dashboard widget (closes #360)
- fix(install): resolved database errors on fresh installations due to strict dbdelta requirements (closes #332)
- chore(requirements): updated php and wp version requirements
- chore(standards): fixed issues with strict types
- docs(project): updated project documentation files
- ci(github): updated github workflows and templates
- perf(core): optimized disallowed words option to prevent autoloading large data
- perf(api): implemented async detection reporting to reduce server load
- perf(api): implemented persistent response caching (transients)
- perf(api): implemented circuit breaker pattern for api fault tolerance
- perf(core): optimized disposable email domains storage to prevent autoloading large data

## v5.5.7

- fix(bypass vulnerability): see https://patchstack.com/database/database/vulnerability/zero-spam/wordpress-zero-spam-for-wordpress-plugin-5-5-5-bypass-spam-protection-vulnerability

## v5.5.6

- fix(missing tables): fix for missing tables error on multisites, #377

## v5.5.5

- fix(jquery): fix for jquery not found error when jquery is loaded with defer
- chore(splorp): updated the slorp blacklist

## v5.5.4

- fix(zero spam): fix for error in the zero spam api

## v5.5.3

- feat(patchstack): integrating patchstack faqs
- fix(coding standards): updates to better comply with wp coding standards

## v5.5.2

- fix(vulnerability): fix for bypass using .ico in url or adjusting the x-forwarded-for header

## v5.5.1

- fix(david walsh): fix for jquery not defined error, related to the zerospamdavidwalsh method, resolves #359

## v5.5.0

- feat(profilepress): added support for profilepress registrations

## v5.4.7

- fix(david walsh): fix for missing david walsh dependency, resolves #345

## v5.4.6

- fix(admin): fix for php notice about missing database_query_arguments
- fix(whitelist): fix for whitelisted ips not getting triggered on comments, resolves #350

## v5.4.5

- fix(security): fixed sql injection vulnerability in the zero spam admin log table query

## v5.4.4

- refactor(project honeypot): resolves #344, added additional check & debug info for ip type support
- fix(wpforms): resolves #343, fix for jquery dependency
- fix(registration): resolves #342, fix for failed registration output
- fix(php8): resolves #341, fix for php8+ compatibility issue

## v5.4.3

- fix(emojis): fix for fatal error when emojis are disabled

## v5.4.2

- feat(ipbase): added support for ipbase.com
- feat(security): added additional advanced security protections

## v5.4.1

- feat(dashboard): dashboard ui enhancements
- perf(sharing): performance improvements when sharing data
- fix(memberpress): removed memberpress support, they made fundamental changes to their plugin that's ganna require a rework
- fix(uninstall): fix issue where the plugin couldn't be deleted
- fix(cli): resolves #33
- chore(charts): updated chart.js to 3.9.1

## v5.4.0

- chore(admin): updated the after-activation message
- chore(spam): updated splorp's wordpress comment blacklist
- feat(givewp): enhanced security using the david walsh method on legacy forms
- feat(admin): major ui enhancements
- feat(gravityforms): adds support for gravity forms
- feat(reports): improved error logs
- feat(wpdiscuz): resolves #327, added support for wpdiscuz
- feat(wpforms): now supports checking blocked email addresses
- feat(email): enhanced email security checks
- fix(double requests): issue with double checks being performed per page visit
- fix(blocks): fix for blocked ips not getting properly blocked
- fix(locations): fix for blocked locations not getting added/updated
- fix(comments): fix for valid comment submissions being flagged
- fix(admin): missing country flag in ip details modal
- fix(woocommerce): fix for login woocommerce registrations fixed
- fix(david walsh): fix for flagged submissions when using the david walsh technique
- perf(misc): misc performance improvements related to 3rd-party api queries

## v5.3.9

- fix(admin): fix issue with admin notice not dismissing properly, resolves #319

## v5.3.8

- chore(zero spam api): updated the zero spam api to v2

## v5.3.7

- chore(readme): documentation updates

## v5.3.6

- fix(admin): fix for admin notice not getting dismissed when clicked, resolves #318

## v5.3.5

- chore(readme): added 3rd-party service integration documentation to the readme
- chore(admin): revised the admin message that's displayed with zero spam enhanced protection is enabled, but a valid api key is not provided

## v5.3.4

- fix(notice): removed dismiss button on initial install to ensure plugin settings are configured before use

## v5.3.3

- feat(zero spam settings): displays dismissible notices for enhanced protection and invalid license keys
- feat(dates): updated the admin tables to display dates based on the site settings, resolves #305
- fix(ukraine): removed the ukraine banner

## v5.3.2

- feat(zero spam api): now reports spam and malicious email addresses

## v5.3.1

- fix(zero spam api): update to limit number of requests when sharing data

## v5.3.0

- fix(woocommerce): fix for spam getting triggered during woo checkout with create account checked, resolves #313
- refactor(zero spam api): performance improvements when sharing detections

## v5.2.15

- feat(ukraine): we'll no longer provide protection for .ru, .su, and .by domains & will display a banner of support for the ukrainian people on those sites - united with ukraine

## v5.2.14

- fix(woocommerce): fixes issues with woocommerce login not working, resolves #310

## v5.2.13

- feat(woocommerce): added support for woocommerce registrations, resolves #306
- fix(admin): fix for displaying & adding blocked ip addresses, resolves #308

## v5.2.12

- refactor(wordpress coding standards): misc updates to conform to wordpress coding standards

## v5.2.11

- fix(security): fixes the missing orderby parameter sanitization in the admin dashboard
- fix(admin settings): fixed whitespace issue in textarea setting fields, resolves #303
- fix(admin log): updated date column to use the local setting date & time format, resolves #305

## v5.2.10

- fix(security): fixes the missing parameter sanitization in the admin dashboard, resolves #301

## v5.2.9

- feat(zero spam): you can now define your zero spam license key in wp-config.php using the constant ZEROSPAM_LICENSE_KEY, resolves #298
- fix(admin): fix for setting action buttons not doing anything, resolves #295
- fix(admin): fixes php notice for in_array in class-utilities, resolves #299

## v5.2.8

- feat(memberpress): resolves #286, added support for the memberpress login page
- fix(memberpress): updated memberpress sign-up hook priority to ensure it runs
- refactor(admin): now using nonces to process zero spam admin actions

## v5.2.7

- perf(settings): performance improvement to settings being loaded
- style(admin): added check for zero spam license key when enabled
- style(admin): misc. admin interface improvements

## v5.2.6

- fix(undefined method): fix for undefined types method

## v5.2.5

- feat(givewp): now checks submitted emails against the blocked email domains list
- perf(everything): refactoring of code for a boost in performance
- docs(readme): misc. readme file updates
- fix(admin): fix for error log not clearing

## v5.2.4

- feat(memberpress): resolves #283, now supports memberpress registration forms
- feat(mailchimp4wp): resolves #121, now supports mailchimp4wp forms
- refactor(misc): misc. updates to comply with wordpress coding standards.
- style(admin): misc. admin interface improvements

## v5.2.3

- feat(givewp): now support givewp donation forms
- style(notices): minor update to default detection notice

## v5.2.2

- fix(db): resolves #281, fixes db update error for multisite installations
- fix(db): fix for unsanitized db log entries
- style(admin): new cf7 icon added for blocked log

## v5.2.1

- fix(woocommerce): resolves #280, fixes login integration breaking woocommerce login form

## v5.2.0

- feat(login): now protects user login attempts
- feat(project honeypot): resolves #201, project honeypot ip checks now integrated
- perf(sharing): blocked ips are no longer shared with zerospam.org
- perf(database): doesn't log .ico requests anymore that normally resulted in 2 entries per detection
- style(admin): misc admin interface improvements
- refactor(misc): cleaning up code & wordpress coding standards updates
- refactor(zero spam api): updated version on the zero spam api endpoint

## v5.1.7

- fix(php notice): fix for some hosts firing a php notice when unable to retrieve the list of recommended blocked email domains

## v5.1.6

- feat(fluent forms): resolves #276, fluent forms is now supported
- fix(php notice): resolves #277, fix for array_intersect(): Argument #2 must be of type array, bool

## v5.1.5

- feat(dashboard widget): resolves #275, added the ability to control the dashboard widget visibility
- feat(settings): button to quickly override and update settings to zero spam's recommended
- feat(email domains): resolves #246, ability to block disposable and malicious email domains
- perf(sharing): sharing detections optimized
- perf(disallowed list): removed the unused cron to sync disallowed words
- chore(disallowed list): updated to the latest splorp's disallowed list
- docs(htaccess): added a notice & recommended max number of blocked ips when using .htaccess
- fix(ipinfo): fix for uncaught ipinfo exception

## v5.1.4

- fix(htaccess): resolves #274, fix for newer apache versions and option to select the method ips are blocked

## v5.1.3

- perf(blocked ips): moved blocked ips to .htacess for improved performance
- refactor(woocommerce): woocommerce registration forms support dropped in place of 3rd-party IP checks
- docs(admin): misc updates to admin interface

## v5.1.2

- perf(geolocation): improved performance for geolocation and data sharing
- docs(readme): updated readme file
- refactor(misc): added some functionality to make debugging easier
- fix(ipinfo): resolves #273, loads the ipinfo library only if enabled

## v5.1.1

- feat(geolocation): resolves #270, added support for ipinfo geolocation
- feat(cli): resolves #271, added WP CLI support
- feat(admin): resolves #237, new admin dashboard widget
- refactor(admin): wordpress coding standards fixes
- refactor(settings): minor update to settings section title
- docs(readme): updated readme file

## v5.1.0

- feat(ipstack): ipstack errors are logged to the zerospam.log file in the uploads directory
- feat(cloudflare): resolves #267, checks http_cf_ipcountry against blocked countries
- feat(admin): resolves #264, adds ability to export & import settings
- perf(davidwalsh): resolves #266, only loads the david walsh script on pages that are needed
- fix(caching): resolves #258, added no-cache header to the blocked page output
- refactor(stopforumspam): increased the default confidence score for stop forum spam to help prevent false positives
- docs(faq): added common question about how to boost performance of the plugin

## v5.0.13

- fix(updates): resolves #262, sanitized & escaped variables
- fix(standards): resolved #261, sanitized & escaped variables
- fix(cron jobs): resolves #260, removed the remote call to splorp's blacklist on Github

## v5.0.12

- Fixed issue with WPForms AJAX forms not getting validated by Zero Spam for WordPress [#238](https://github.com/bmarshall511/wordpress-zero-spam/issues/238)
- David Walsh detection technique applied to WPForms & CF7
- Miscellaneous admin UI improvements
- Added ability to disable syncing WP's Disallowed Comment Keys

## v5.0.11

- Improved protection for comments, CF7, Formidbale, registrations, WooCommerce and WPForms submissions.
- David Walsh detection technique applied to core WP registration forms.

## v5.0.10

- PHP notice fix

## v5.0.9

- Performance enhancements
- Various admin UI improvements
- Strengthened comment & registration spam detections

## v5.0.8

- Fix for admin first-time config notice

## v5.0.7

- Added first-time configuration notice & auto-configure recommended settings functionality
- Added the ability to regenerate the honeypot ID
- Various admin UI improvements
- WP Disallowed Comment Keys are automatically updated weekly using https://github.com/splorp/wordpress-comment-blacklist
- Strengthened comment spam detections using WP core disallowed list
- [David Walsh's spam technique](https://davidwalsh.name/wordpress-comment-spam#utm_source=wordpresszerospam&utm_medium=admin_link&utm_campaign=wordpresszerospam) is back! https://github.com/bmarshall511/wordpress-zero-spam/issues/247

## v5.0.6

- Various admin UI improvements
- Strengthened comment spam detections

## v5.0.5

- Fix autoloader compatibility with Windows paths (https://github.com/bmarshall511/wordpress-zero-spam/pull/236)
- Various admin UI improvements

## v5.0.4

- Fix for when checks should be preformed

## v5.0.3

- Added support for Formidable Form Builder
- Fixed PHP error related to a blacklist call

## v5.0.2

- Admin UI enhancements
- Added support for WooCommerce
- Added Cloudflare IP address support (https://github.com/bmarshall511/wordpress-zero-spam/issues/220)
- Update to data sharing option
- Added ability to block individual locations (country, region, zip & city)
- Added support for WPForms

## v5.0.1

- Updated readme file & documentation
- Can now be installed via composer
- Updated the required PHP version

## v5.0.0

- Initial v5.0.0 release
- Huge performance enhancements
- More control over settings to fine-tune functionality
- Lots of bug fixes & improvements
