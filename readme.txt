=== RL Cache Performance for cPanel with NGINX Caching ===
Contributors: drosendo
Tags: cache, nginx, cpanel, purge, performance
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Purge the cPanel NGINX cache or use the free Disk Cache, with cache headers, script defer, delay scripts and async CSS.

== Description ==

RL Cache Performance manages the NGINX cache that cPanel serves for an account directly from WordPress. It also includes optional front-end performance features that work independently of the cache purge controls.

**Cache purges and NGINX controls**

* **Clear cache now** on the plugin screen, the **RL Cache** admin bar menu (Status, Page Cache, Clear NGINX/Disk Cache, Settings) and a token-protected action URL.
* **Automatic purges** queued by WP-Cron for posts, pages, products, custom post types, terms, comments, menus, widgets, settings, plugin and theme changes, with a **background queue** delay that coalesces several edits into one cPanel UAPI request.
* **WP-CLI**: `wp rlcp status`, `test`, `purge`, `enable`, `disable`, `queue`, `reset_queue`, `reset_config`.
* **Import / Export** downloads a JSON backup of non-sensitive settings and imports validated settings on another site; passwords, API tokens and stored credentials are never exported or imported.
* **Production guard** refuses purges outside the production environment so a staging site on the same cPanel account cannot flush the live cache.
* While Disk Cache is active, Overview shows the disk space it occupies against the configured limit.

**Page cache modes (automatic detection)**

* **NGINX server cache (cPanel)** — when cPanel NGINX caching is enabled and connected, the plugin purges that server cache and keeps Disk Cache off because the server cache is fastest.
* **Disk cache (RL Cache, free)** — on any single WordPress site without a server page cache (Apache, LiteSpeed, shared hosting), the plugin saves static HTML copies in `wp-content/cache/rl-cache/` plus optional gzip, through a small `wp-content/advanced-cache.php` drop-in and a `WP_CACHE` line in `wp-config.php` added only after the administrator clicks **Enable Disk Cache** and consents, with a backup and automatic rollback. Defaults: 10-hour lifetime, optional mobile cache off, 500 MB and 20,000 files.
* **Never cached by Disk Cache** — logged-in or recently-commented users, WooCommerce cart, checkout, my-account and cart/session cookies, `POST` requests, query strings (except ignored tracking parameters such as `utm_*`), REST, AJAX, feeds, XML-RPC, `wp-admin`, `wp-login.php`, password-protected posts, 404 responses and pages sending no-cache headers or `DONOTCACHEPAGE`; exclusion lists by path, page ID, cookie and user agent apply too. Responses carry an `X-RL-Cache: HIT|MISS|BYPASS` header.
* **Optional Apache/LiteSpeed “Serve without PHP”** — off by default; adds a managed `# BEGIN RL Cache` / `# END RL Cache` block to `.htaccess`, backs up the file, runs a self-test (`X-RL-Cache-Mode: static`) and rolls back if the test fails. Not available on NGINX.
* **Another page cache active** — if WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, LiteSpeed Cache, Cache Enabler, SiteGround Optimizer, a hosting cache, Cloudflare APO or another `advanced-cache.php` drop-in is detected, Disk Cache is disabled with a clear explanation and the existing drop-in is never overwritten. Two page caches never run together.
* **Purge integration and WP-CLI** — all purge triggers clear the Disk Cache in Disk mode. Commands: `wp rlcp cache status`, `wp rlcp cache purge [url]`, `wp rlcp cache enable`, `wp rlcp cache disable`.
* **Deactivation and uninstall** remove the plugin's drop-in, generated config, `WP_CACHE` line, managed `.htaccess` block and cache files. Disk Cache is unsupported on multisite and shows a notice instead.

**Security defaults**

* SSL verification, API token authentication and HTTPS for the cPanel endpoint are the defaults; insecure HTTP must be allowed explicitly.
* Credentials are encrypted before storage; if encryption is unavailable the credential is not saved and an error explains what to configure.
* `RLCP_API_TOKEN` and `RLCP_KEY` in `wp-config.php` override the token and the encryption key.

**Optional front-end features**

* **Cache headers policy** (off by default) lets a shared cache store anonymous public pages. Logged-in users, WooCommerce cart, checkout, account and endpoint requests, `woocommerce_*` and `wp_woocommerce_session_*` cookies, nonces, previews, REST and AJAX, feeds, `DONOTCACHEPAGE`, and configured excluded paths/page IDs always receive `no-store`.
* **Script defer** adds `defer` to selected scripts by handle or URL fragment.
* **Delay scripts** loads selected scripts on first interaction or after 2.5 seconds; optional **Delay Inline Snippets** handles the Google Tag Manager inline loader and Google Sign-In client tag.
* **Async CSS** loads selected non-critical stylesheets without blocking the first paint.

Script defer, Delay scripts and Async CSS are output filters that work on any WordPress host. Cache purges and NGINX controls need a cPanel account with the `NginxCaching` UAPI module (ea-nginx); cache headers only matter when a shared cache reads them.

**Premium (optional add-on)**

The free plugin includes all purge, cache header, defer, delay and async CSS features without limits. A separate Premium edition adds:

* **Recommended Settings** — scans CSS and JS handles on the homepage and up to five chosen URLs, classifies each (protected, async CSS, defer, delay or no change; theme, builder and slider runtimes stay protected), previews every decision with its reason, allows exclusions and applies the profile with an automatic snapshot, rollback on failure and up to ten restorable backups. A PageSpeed Insights API key (encrypted, or `RLCP_PAGESPEED_API_KEY`) adds before/after Performance, LCP, CLS and TBT comparison; manual entry works without a key.
* **AI assistant** — optional click-only actions (explain scan, analyse a pasted PageSpeed report, suggest exclusions from pasted console errors, **Let AI optimise**) using the AI provider configured in WordPress under Settings → Connectors. No AI keys are stored, the exact payload is shown before each request, and AI changes go through the preview, confirmation and snapshot flow.
* **Smart Cache Preload** — keeps the page cache warm from a same-host queue built from the core, Yoast, Rank Math or SEOPress sitemaps, the homepage and selected post types and taxonomies. It re-warms after a full purge, content updates, approved comments and on an optional schedule, in small batches with a delay, lock, 10-second timeout, no cookies or redirects, stopping after repeated server errors; results record the HTTP response and cache status (MISS, HIT or BYPASS). Use the **Preload** tab or `wp rlcp preload run` and `wp rlcp preload status`.
* **LCP & Lazy Load Optimization** — improves Largest Contentful Paint with first-party browser signals only: an inline beacon measures the LCP element on public cacheable pages (mobile and desktop separately) and stores only its type, image, selector, viewport and page URL. The stored LCP image is preloaded, gets `fetchpriority="high"` and loses `loading="lazy"`; text LCP is never changed. Native `loading="lazy"` is added below the fold while protecting LCP images, galleries and sliders, and an optional **Video facade** replaces YouTube and Vimeo iframes with a thumbnail and play button.

Nothing in Recommended Settings or these modules changes without an administrator click. No performance score is promised: results depend on your theme, plugins and hosting. The applied profile is tied to an active Premium licence: if it expires, is cancelled or refunded, the plugin reverts to the pre-apply snapshot, keeping manual edits by removing only the handles the profile added. Free features remain unlimited.

Without an active Premium licence, the **Recommended Settings**, **Preload** and **LCP & Lazy Load** items show a short explanation, a static preview and an upgrade link; no fake form fields, banners, notices or nag screens.

The **Setup → Licence** screen always shows the licence state and the way to change it: **Enter licence key** or **Change licence key** opens the licence key dialog, **Manage account** opens your Freemius account, and **Connect account** connects a site whose opt-in was skipped. The free version shows the same screen with the upgrade and account links; licence keys are activated in the Premium version.

**Migrating from cPanel NGINX Cache Manager**

If the old `cpanel-nginx-cache` plugin is active, this plugin copies its settings, state and queued events, re-encrypts stored credentials, moves scheduled purges to `rlcp_background_purge` and records `rlcp_migrated_from_legacy`. Administrators are asked to deactivate the old plugin, whose options are kept untouched; no purge hooks are registered while it is active.

== External services ==

This plugin does not contact RosendoLabs, GitHub or WordPress.org for updates, telemetry, tracking, promotions or upsells, and never loads external fonts, scripts, stylesheets or CDNs for its own interface; Archivo and JetBrains Mono are bundled with their SIL OFL licences in `assets/fonts/`.

The optional Premium **Video facade** loads a YouTube thumbnail from the video's own image URL and the player only after a visitor clicks play; Vimeo uses the iframe's `data-thumbnail` or a local placeholder.

**Disk Cache (free, local only)**

Disk Cache stores page copies in its own `wp-content/cache/rl-cache/` directory and serves them through a local `advanced-cache.php` drop-in; its optional **Serve without PHP** mode writes only to the site's `.htaccess` and cache directory. It makes no external network requests, sends no data to RosendoLabs or any third party, sets no cookies, stores no IP addresses and does not query the database. Its guest self-test requests only the site's own homepage. With another page cache active, Disk Cache stays off.

**Smart Cache Preload (Premium only)**

Smart Cache Preload only requests public URLs on the site's own host; it does not call an external service or send data to RosendoLabs or any third party.

* **What is requested:** the homepage, URLs from this site's own WordPress core sitemap (or a locally detected Yoast, Rank Math or SEOPress sitemap) and selected post types and taxonomies; only same-host URLs without query strings, redirects or exclusions.
* **When it runs:** on **Warm now** or `wp rlcp preload run`, after a full cache purge, relevant post/product updates and approved comments, and on the configured schedule.
* **What is sent:** an HTTP GET to the site's own public URL with the `RL Cache Preload` user agent and no cookies.
* **What is stored locally:** HTTP status, cache status header, error and duration, plus run totals in `rlcp_preload_*` options and the Activity log.

**LCP beacon (Premium only)**

LCP detection runs a tiny inline script on the site's own public pages and posts to the site's own REST route `/wp-json/rlcp/v1/lcp`; no external service is called.

* **What is collected:** page URL without query strings or fragments, viewport (mobile or desktop), LCP element type (img, background, video poster or text), image URL/srcset/sizes and a short CSS selector.
* **What is never collected:** cookies, IP addresses, user identifiers, emails, orders, cPanel credentials or private page HTML; it does not run for logged-in visitors, WooCommerce cart, checkout or account pages.
* **Sampling and storage:** at most three reports per URL and viewport every 15 minutes and three kept per URL/viewport until refreshed, stored only on this site; once fresh data exists the beacon is removed from that URL's HTML at the next cache purge and warm-up.
* **Opt out:** disable LCP optimization in the **LCP & Lazy Load** tab or exclude the page; resetting LCP data deletes stored entries.

**cPanel UAPI endpoint (all editions)**

The plugin contacts only the cPanel UAPI endpoint configured by the administrator (for example `https://server.example.com:2083`), on the server hosting the site's own cPanel account, never a RosendoLabs server. No request is sent until the administrator configures the cPanel URL and credentials or runs a connection test.

* **What is sent:** an HTTPS request to `/execute/NginxCaching/<function>` on the configured cPanel host with an `Authorization` header containing the cPanel username and API token (or password if the legacy password method is selected) plus `Accept: application/json`.
* **When it is sent:** when an administrator clicks **Clear cache now** or **Test connection**, runs a WP-CLI command, when an enabled trigger queues a purge that WP-Cron runs, or when connection settings are verified after saving.
* **What is received:** only the cPanel UAPI JSON response, stored locally as the last result and recent history.

**Freemius (licensing and opt-in)**

The plugin bundles the Freemius WordPress SDK 2.13.5 for licensing, optional opt-in and premium updates. Freemius is an external service.

* **Opt-in is optional.** Skipping it does not block the plugin; all free features keep working without limits and no account data is sent before the administrator opts in or activates a licence.
* **What is sent after opt-in or licence activation:** site URL and name, WordPress and PHP versions, plugin version and the Freemius account email. No cPanel credentials, post content, customer data or orders.
* **When:** during opt-in, licence activation or validation, and update checks after opt-in.
* **Privacy:** https://freemius.com/privacy/ .

**Google PageSpeed Insights (Premium only, optional)**

The PageSpeed tab links to Google PageSpeed Insights (`https://pagespeed.web.dev/`), some pre-filled with this site's homepage URL; opening one sends the tested URL to Google under Google's terms and privacy policy.

The plugin can also call the Google PageSpeed Insights API, only when the administrator saves a Google Cloud API key and clicks **Run PageSpeed test**; manual entry needs no key.

* **API key storage:** a key entered in the plugin is stored encrypted (libsodium secretbox or AES-256-GCM), or define `RLCP_PAGESPEED_API_KEY` in `wp-config.php` to keep it out of the database; it is never rendered, logged, exported or written to activity entries.
* **What is sent:** an HTTPS request to `https://www.googleapis.com/pagespeedonline/v5/runPagespeed` with a public URL on this site (no query strings or fragments), the selected strategy (`mobile` or `desktop`), `category=performance` and the configured API key.
* **When:** only when an administrator clicks **Run PageSpeed test**; no automatic requests or retries.
* **What is received:** Google's JSON report; only Performance, LCP, CLS and TBT are stored locally in `rlcp_recommended_metrics`. Response bodies and keys are never stored.
* **Costs and terms:** API quota and charges belong to the administrator's own Google Cloud account; use is subject to Google's terms and privacy policy.

**AI assistant (Premium only, WordPress 7.0+)**

The AI assistant uses the AI provider the site owner configured in WordPress under **Settings → Connectors**. The plugin never asks for, stores or transports AI provider API keys; it calls the WordPress AI Client and provider costs are paid by the site owner directly.

* **When it is sent:** only after the administrator clicks an assistant action, reviews the exact payload shown and clicks **Send to AI provider**; no automatic requests or retries.
* **What is sent:** scanned CSS/JS handles and their recommendations, public URLs on this site without query strings, manually entered PageSpeed metrics or pasted report text, and pasted console errors with token-like query values redacted.
* **What is never sent:** cPanel credentials, cookies, user data, orders, emails or private page HTML.
* **Availability:** disabled on WordPress older than 7.0 or without a configured AI provider; the rest of Premium keeps working.

cPanel® and NGINX® are trademarks of their respective owners. This plugin is not affiliated with or endorsed by cPanel, L.L.C. or F5, Inc.

== Installation ==

1. Upload the `rl-cache-performance-for-cpanel-with-nginx-caching` folder to `wp-content/plugins/` or upload the release ZIP in **Plugins → Add New → Upload Plugin**.
2. Activate the plugin. The **RL Cache** menu appears in the admin sidebar.
3. Open **RL Cache → Setup → Connection**. Enter the cPanel URL (for example `https://server.example.com:2083`), the cPanel account username and an API token created in cPanel under **Security → Manage API Tokens**.
4. Save the settings and run **Test connection** on the same **Connection** screen.
5. Optional: enable automatic purges and choose trigger events in **Cache → Purge Rules**.
6. Optional: configure **Cache → Cache Headers**, **Optimize → Scripts** and **Optimize → CSS**.
7. No cPanel NGINX caching? Open **Cache → Page Cache**, review the detected mode and click **Enable Disk Cache**. The plugin adds its drop-in, updates `wp-config.php` with a backup and runs a guest MISS/HIT self-test. If `wp-config.php` is not writable the screen shows the exact line to add manually.

Cache without the cPanel connection: **Cache → Page Cache** (Disk Cache), Scripts and CSS work on any single-site WordPress host without cPanel or NGINX. The cache headers policy only matters when a shared cache reads its headers.

== Frequently Asked Questions ==

= Do I need cPanel/NGINX? =

No. Without cPanel NGINX caching, the free **Disk Cache** in **Cache → Page Cache** saves a ready-made copy of each page and serves it through the plugin's own drop-in, so you still get page caching on Apache, LiteSpeed or shared hosting. With cPanel NGINX caching, the plugin uses the faster server cache instead and keeps Disk Cache off so the two caches never run together. Script defer, Delay scripts, Delay Inline Snippets and Async CSS are WordPress output filters and work on any host in either mode. Cache headers are only useful when cPanel NGINX, a CDN or another reverse proxy reads them.

= How does Disk Cache work? =

When no server page cache or other cache plugin is active, open **Cache → Page Cache** and click **Enable Disk Cache**. The plugin writes a small `wp-content/advanced-cache.php` drop-in and a local config file, adds `WP_CACHE` to `wp-config.php` with a backup, and runs a guest self-test (MISS then HIT) before enabling. Cached HTML lives in `wp-content/cache/rl-cache/` with an optional gzip copy, a default 10-hour lifespan, optional mobile cache and size/file limits (default 500 MB and 20,000 files). Logged-in users, WooCommerce cart, checkout, account and cart/session cookies, POST requests, query strings, REST, AJAX, feeds, admin, password-protected posts, 404s, no-cache responses and excluded URLs always bypass the cache. Responses include `X-RL-Cache: HIT|MISS|BYPASS`. Existing purge triggers and `wp rlcp cache purge [url]` clear the Disk Cache, and `wp rlcp cache status|enable|disable` manage it. On Apache/LiteSpeed, optional **Serve without PHP** adds a managed `.htaccess` block with a self-test and automatic rollback; it is off by default. Deactivating or uninstalling removes the drop-in, config, `WP_CACHE` line, `.htaccess` block and cached files. Disk Cache is not supported on multisite in this version.

= Why does the plugin refuse to purge or change caching? =

The plugin only purges on a production environment. A site counts as production when `wp_get_environment_type()` is `production`, `WP_ENV` is unset or `production`, and the hostname does not look like staging, dev, test, local or sandbox. This prevents a staging site from flushing the live cache when both share one cPanel account. Developers can override the check with the `rlcp_is_production_environment` or `rlcp_allow_non_production` filters.

= Where are credentials stored? =

Credentials are stored in the `rlcp_settings` option. The password/token field is encrypted with libsodium secretbox or AES-256-GCM using `RLCP_KEY`, an auto-generated `.rlcp-cache-key` file outside the document root, or a key derived from the WordPress salts. The plugin refuses to save a credential it cannot encrypt. To keep the token out of the database entirely, define `RLCP_API_TOKEN` in `wp-config.php`.

= Does the plugin connect to any external service? =

The plugin contacts the cPanel UAPI endpoint configured by the administrator. Smart Cache Preload only requests public URLs on this site's own host. In Premium the plugin can also contact the Google PageSpeed Insights API only when you add a key and click **Run PageSpeed test**, use the AI provider configured in WordPress Connectors only after you approve a request, and contact Freemius only after optional opt-in. The optional Video facade loads a YouTube thumbnail from the video's own image URL and loads the YouTube or Vimeo player only after a visitor clicks play. See the **External services** section above for what is sent, when and why. There is no telemetry, tracking, promotional content or updater service.

= Does PageSpeed verification require an API key? =

No. Manual entry and the direct Google PageSpeed Insights links work without any key. A Google PageSpeed Insights API key is optional and only enables the **Run PageSpeed test** button in the PageSpeed tab. The key is separate from the AI provider key configured in Settings → Connectors.

= What happens to the old cPanel NGINX Cache Manager plugin? =

Activating this plugin copies the old settings, state, queued events and scheduled purges to the new `rlcp_*` options and re-encrypts stored credentials. Legacy options are never deleted. If the old plugin is still active, administrators see a notice asking them to deactivate it and duplicate purge hooks are not registered. Use the old plugin's own uninstall to remove its options after migrating.

= Is multisite supported? =

The plugin can be activated on a multisite network and stores settings per site; Disk Cache is disabled on multisite in this version with a notice. Uninstalling removes only `rlcp_*` options, transients and scheduled events for each site.

= What about "Unknown" NGINX cache state? =

The `NginxCaching` UAPI has no status endpoint. The plugin makes a best-effort read of the local ea-nginx configuration (`/etc/nginx/ea-nginx/cache.json`, the per-account nginx-cache.json or the standalone flag). When those files cannot be read, the screen shows **Unknown** with an explanation instead of claiming the cache is on or off.

= Does the free version have limits? =

No. Cache purges, automatic purges, cache headers, the Disk Cache page cache, script defer, delay scripts, delay inline snippets and async CSS are free and unlimited. The Premium edition adds the optional Recommended Settings module, Smart Cache Preload, LCP & Lazy Load Optimization and the AI assistant; the free version shows explanation panels with an upgrade link and no nag notices.

= Does the AI assistant need an API key in this plugin? =

No. The assistant uses the AI provider the site owner configured in WordPress under Settings → Connectors (WordPress 7.0 or newer). The plugin does not ask for or store AI API keys. You see and confirm the exact data sent before every request. Provider usage costs are paid to your AI provider.

= Where do I enter my Premium licence key? =

Install the Premium version of the plugin, open **RL Cache → Setup → Licence** and click **Enter licence key**. Paste the key from your purchase email and confirm; the Premium screens unlock immediately. On the Plugins screen the same dialog is available as **Activate License** / **Change License**. The free version cannot activate a key: connect your Freemius account from the Licence screen to download the Premium version you bought.

= Does Freemius collect data without consent? =

No. Freemius opt-in is optional and skipping it leaves the plugin fully functional. Account data is only sent after the administrator opts in or activates a licence. See the External services section for what is sent and when.

= Does Smart Cache Preload send requests to other sites? =

No. It only requests public URLs on your own site (the homepage, your own sitemaps and selected post types/taxonomies). It never follows redirects, sends no cookies and skips excluded URLs. You can turn it off at any time in the **Preload** tab.

= What data does the LCP beacon collect? =

Only the page URL without query strings, viewport (mobile or desktop), LCP element type, image URL/srcset/sizes when applicable and a short selector. It stores no IP addresses, cookies, user data or private page HTML. Data stays in your site's database and can be reset per URL or globally in the **LCP & Lazy Load** tab.

== Screenshots ==

1. Overview with the grouped sidebar (Cache, Optimize, Premium, Setup), setup status, last purge result and NGINX caching state.
2. Premium: Recommended Settings scans the scripts and styles on your pages and shows handles, protected handles and stored snapshots before anything is applied.
3. Premium: Smart Cache Preload warms public pages after purges and on a schedule, with the result of each warmed URL.
4. Cache: Purge Rules choose which content, taxonomy, menu, widget, settings and plugin events queue an automatic background purge.
5. Optimize: Scripts with defer and delay options, selected by script handle or URL fragment.
6. Optimize: CSS loads selected non-critical stylesheets asynchronously, by style handle or URL fragment.
7. Setup: Activity lists recent purge attempts with source and result, plus Recommended Settings, Preload and AI activity.
8. Purge Nginx Cache in the WordPress admin bar clears the cache from any front-end page.

== Changelog ==

= 1.1.2 =
* Added **Setup → Licence**: the screen is always visible and shows the licence state (Licence active, Trial active, No active licence or Free version), the plan and expiry date, **Enter licence key** / **Change licence key** (opens the Freemius licence key dialog), **Manage account** and **Connect account**.
* Fixed: a customer could not find where to enter a Premium licence key, and the Freemius **Account** menu item was missing until the site was connected. The Licence screen links to the account, or offers a nonce-protected connect link when the opt-in was skipped.
* The free version explains that licence keys are activated in the Premium version and links to the upgrade and account screens; no key field is shown there.
* The Overview Premium card and the Premium panels now link to the Licence screen and offer licence key entry.
* Compatibility: WordPress 7.2, PHP 7.4 and 8.3.

= 1.1.1 =
* Fixed: the Description and External services sections were condensed to stay within the WordPress.org 2,500-word readme limit, which was truncating the plugin description on import. Every external service and data disclosure is kept.
* Fixed: the admin bar screenshot caption matches the screenshot again.
* Compatibility: WordPress 7.2, PHP 7.4 and 8.3.

= 1.1.0 =
* Added the free **Disk Cache** page cache for sites without cPanel NGINX caching: automatic page cache mode detection (cPanel NGINX, RL Disk Cache, another cache active or multisite), `advanced-cache.php` drop-in with a local config file, gzip copies, optional mobile cache, 10-hour default lifespan, `X-RL-Cache: HIT|MISS|BYPASS`, size/file limits, guest MISS/HIT self-test with automatic rollback, exclusion lists and safe WooCommerce/query/admin/REST/AJAX/feed bypasses.
* Added optional Apache/LiteSpeed **Serve without PHP** `.htaccess` static serving with a managed block, self-test (`X-RL-Cache-Mode: static`), exact rollback and automatic backup; off by default and unavailable on NGINX.
* Disk Cache purge integration reuses all existing purge triggers and adds the **Cache → Page Cache** screen and WP-CLI `wp rlcp cache status`, `purge [url]`, `enable` and `disable`. Deactivation and uninstall remove all plugin artifacts.
* The **Cache → Page Cache** screen lists the cached pages (most recently cached first): page path, cached date and time, size, Mobile/Expired badges and a **Clear this page** button that removes only that page's HTML and gzip copy. The list supports pagination (25/50/100 per page), sorting by page, cached time or size, and search by host and path.
* Added a Premium edition: Recommended Settings module, optional AI assistant, Smart Cache Preload and LCP & Lazy Load Optimization.
* Recommended Settings: local scan of front-end CSS/JS handles, conservative classification with reasons, preview diff, editable exclusions, atomic apply with snapshot and automatic rollback, up to 10 restorable backups, and optional PageSpeed before/after comparison with manual entry, direct links and an optional encrypted Google PageSpeed Insights API key to run tests on click.
* AI assistant (Premium): explain scan, analyse a pasted PageSpeed report, suggest exclusions and one-click Let AI optimise using the AI provider configured in Settings → Connectors (WordPress 7.0+); reviewable payload before sending, JSON validation, recommendations shown for confirmation, snapshot before applying, and activity logging without content.
* Smart Cache Preload (Premium): same-host URL queue from the site's own sitemaps, homepage and selected post types/taxonomies; re-warm after full purges, content changes and approved comments; optional schedule; Action Scheduler or WP-Cron batches with delay, lock, timeout, no redirects and failure stop; cache status results (including `X-RL-Cache` for Disk Cache); Warm now admin action; WP-CLI `wp rlcp preload run` and `wp rlcp preload status`; Activity logging.
* LCP & Lazy Load Optimization (Premium): first-party inline LCP beacon and REST endpoint with strict validation and rate limiting; per-viewport LCP image/background preload links; `fetchpriority="high"` and lazy-load removal for the LCP image only; native below-the-fold lazy loading with gallery/slider protections; click-to-load YouTube/Vimeo video facade; exclusion lists; per-page disable; per-URL and global LCP data reset.
* Admin navigation reorganised into Overview and the **Cache** (Page Cache, Purge Rules, Cache Headers), **Optimize** (Scripts, CSS), **Premium** (Recommended Settings, Preload, LCP & Lazy Load) and **Setup** (Connection, Import / Export, Activity) groups; Automatic Purge renamed **Purge Rules**, Async CSS renamed **CSS**, and API & Credentials merged into **Connection**. Legacy tab links redirect; when neither the connection nor Disk Cache is configured, Overview shows a notice with a button to Connection.
* Free/unlicensed users see the **Premium** group with its accent heading and each Premium item opens a panel with the title, a one-line description, benefit bullets, a locked static preview of the real Premium screen and one upgrade button. No real form fields or premium code are shipped in the free build.
* Bundled Freemius WordPress SDK 2.13.5 for licensing and optional opt-in. All previously free features remain free and unlimited.
* Security: every premium and Disk Cache action requires manage_options, a dedicated nonce and confirmation; snapshots never include cPanel credentials; preload warm-up requests do not follow redirects; explicit confirmation for Let AI optimise; uninstall removes the generated `.rlcp-cache-key` file when safe and removes new options, transients, scheduled events and Disk Cache files; build and SVN scripts ignore `._*` and `.DS_Store` files.
* Compatibility: WordPress 7.2, PHP 7.4 and 8.3, tested with Elementor and WooCommerce.

= 1.0.3 =
* Added an Import / Export tab: download a JSON backup of non-sensitive settings and import validated settings.
* Credentials are never exported or imported; existing stored credentials are preserved unchanged.
* Import files are size-limited, format-checked and sanitized against the plugin setting whitelist.

= 1.0.2 =
* Fixed: the Select all and Clear controls on Settings → Automatic Purge render correctly again.
* Fixed: the Recent attempts table fits mobile screens without clipping.
* Fixed: settings errors and action notices display below the branded header with readable contrast.
* Accessibility: administrator notices are no longer injected into the dark header panel.

= 1.0.1 =
* Security: the generated encryption key file is only used when its path is outside the document root and is not a symlink; new key files are created owner-only from the start.
* Security: `wp rlcp reset-config` now uses the production-environment guard, purge lock and status history.
* Security: saving settings no longer double-encrypts a credential that was already encrypted during migration.
* Compatibility: WordPress 7.2, PHP 7.4+.

= 1.0.0 =
* First WordPress.org release of RL Cache Performance for cPanel with NGINX Caching.
* Cache purges through the cPanel `NginxCaching` UAPI, automatic triggers, background queue and WP-CLI commands.
* Optional cache headers policy, script defer, delay scripts, delay inline snippets and async CSS.
* Secure defaults: SSL verification on, API token authentication, HTTPS required, encrypted credentials only, cache headers off by default and empty exclusion defaults.
* One-time migration from cPanel NGINX Cache Manager settings, encrypted credentials, transients and scheduled purges.
* No external update server, telemetry or third-party calls; bundled fonts with OFL licences.

== Upgrade Notice ==

= 1.1.2 =
Adds the Licence screen with licence key entry, account link and connect link for sites that skipped the opt-in. No functional changes to caching.

= 1.1.1 =
Maintenance release: the plugin description is no longer truncated on WordPress.org and the admin bar screenshot caption is accurate. No functional changes.

= 1.1.0 =
Free Disk Cache for hosts without cPanel NGINX, Premium Recommended Settings, AI assistant, Smart Cache Preload and LCP & Lazy Load, grouped admin navigation and security fixes. Free features remain unlimited.

= 1.0.3 =
Feature release: Import / Export tab for settings backups. Credentials are never included.

= 1.0.2 =
Bug fix release: Automatic Purge controls, mobile Activity table and admin notice contrast.

= 1.0.1 =
Security hardening release. Update as soon as possible.

= 1.0.0 =
Initial WordPress.org release. No upgrade notice needed.
