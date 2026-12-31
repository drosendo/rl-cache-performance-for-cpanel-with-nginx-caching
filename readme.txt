=== RL Cache Performance for cPanel with NGINX Caching ===
Contributors: drosendo
Tags: cache, nginx, cpanel, purge, performance
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Purge the cPanel NGINX cache or use the free Disk Cache, with cache headers, script defer, delay scripts and async CSS.

== Description ==

RL Cache Performance manages the NGINX cache that cPanel serves for an account directly from WordPress. It also includes optional front-end performance features that work independently of the cache purge controls.

**Cache purges and NGINX controls**

* **Clear cache now** on the plugin screen, an **RL Cache** admin bar menu (Status, Page Cache, Clear NGINX/Disk Cache, Settings) and a token-protected action URL.
* While Disk Cache is active, Overview shows the disk space it occupies against the configured limit.
* **Automatic purges** queued by WP-Cron when posts, pages, products, custom post types, terms, comments, menus, widgets, settings, plugins or the theme change.
* **Background queue** with a configurable delay so several edits become one cPanel UAPI request.
* **WP-CLI** commands: `wp rlcp status`, `test`, `purge`, `enable`, `disable`, `queue`, `reset_queue` and `reset_config`.
* **Import / Export** tab downloads a JSON backup of the non-sensitive settings and imports validated settings on another site. Passwords and API tokens are never exported or imported, and existing stored credentials are kept unchanged.
* **Production guard** refuses purges outside the production environment so a staging site on the same cPanel account cannot flush the live cache.

**Page cache modes (automatic detection)**

* **NGINX server cache (cPanel)** — when the site has cPanel NGINX caching enabled and connected, the plugin purges that server cache and Disk Cache stays off because the server cache is the fastest option. RL Cache clears it automatically when content changes.
* **Disk cache (RL Cache, free)** — on any single WordPress site without a server page cache (Apache, LiteSpeed, shared hosting), the plugin can save a ready-made static HTML copy of each page under `wp-content/cache/rl-cache/` (plus an optional gzip copy). It uses a small `wp-content/advanced-cache.php` drop-in and adds `define( 'WP_CACHE', true );` to `wp-config.php` only after the administrator clicks **Enable Disk Cache** and consents, with a backup and automatic rollback if anything fails. Cache lifetime defaults to 10 hours; a separate mobile cache is optional and off by default; cache size and file count are limited (defaults 500 MB and 20,000 files).
* **What is never cached by Disk Cache** — logged-in or recently-commented users, WooCommerce cart, checkout, my-account and cart/session cookies, `POST` requests, query strings (except ignored tracking parameters such as `utm_*`), REST, AJAX, feeds, XML-RPC, `wp-admin`, `wp-login.php`, password-protected posts, 404 responses and pages that send no-cache headers or `DONOTCACHEPAGE`. Existing path, page ID, cookie and user-agent exclusion lists are respected. Responses include an `X-RL-Cache: HIT|MISS|BYPASS` header.
* **Optional Apache/LiteSpeed “Serve without PHP”** — off by default. When enabled from **Cache → Page Cache** it adds a managed `# BEGIN RL Cache` / `# END RL Cache` block to `.htaccess`, backs up the file, runs a self-test (`X-RL-Cache-Mode: static`) and rolls back automatically if the test fails. It uses the same exclusions and is not available on NGINX.
* **Another page cache active** — if WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, LiteSpeed Cache, Cache Enabler, SiteGround Optimizer, a hosting page cache, Cloudflare APO or another `advanced-cache.php` drop-in is detected, Disk Cache is disabled with a plain explanation and the existing drop-in is never overwritten. Two page caches never run together.
* **Purge integration and WP-CLI** — existing purge triggers (posts, products, comments, menus, widgets, theme customizer, WooCommerce stock and price changes, admin bar and WP-CLI) clear the Disk Cache in Disk mode. Commands: `wp rlcp cache status`, `wp rlcp cache purge [url]`, `wp rlcp cache enable` and `wp rlcp cache disable`.
* **Deactivation and uninstall** remove the plugin's drop-in, generated config, `WP_CACHE` line it added, managed `.htaccess` block and cache files. Disk Cache is not supported on multisite in this version and shows a notice instead.

**Security defaults**

* SSL certificate verification is enabled by default.
* API token authentication is the default authentication method.
* The cPanel endpoint must use HTTPS unless the administrator explicitly allows insecure HTTP.
* Credentials are encrypted before storage. If encryption is unavailable the credential is not saved and an error explains what to configure.
* Options can be overridden with `RLCP_API_TOKEN` and `RLCP_KEY` in `wp-config.php`.

**Optional front-end features**

* **Cache headers policy** (off by default) lets a shared cache store anonymous public pages. Logged-in users, WooCommerce cart, checkout, account and endpoint requests, `woocommerce_*` and `wp_woocommerce_session_*` cookies, nonces, previews, REST and AJAX requests, feeds, `DONOTCACHEPAGE`, and configured excluded paths/page IDs always receive `no-store`.
* **Script defer** adds `defer` to selected scripts by handle or URL fragment.
* **Delay scripts** loads selected scripts on first user interaction or after 2.5 seconds. Optional **Delay Inline Snippets** handles the Google Tag Manager inline loader and Google Sign-In client tag.
* **Async CSS** loads selected non-critical stylesheets without blocking the first paint.

Script defer, Delay scripts and Async CSS are WordPress output filters and work on any WordPress host, with or without cPanel or NGINX. Cache purges and NGINX controls require a cPanel account with the `NginxCaching` UAPI module (ea-nginx) and API access. Cache headers are only useful when a shared cache reads them.

**Premium (optional add-on)**

The free plugin includes all purge, cache header, defer, delay and async CSS features without limits. A separate Premium edition adds:

* **Recommended Settings** — accessible Overview, Optimise, Backups, PageSpeed and AI assistant tabs, a performance overview, a tracked pages list with per-page handles, opportunities, protected counts, re-test and PageSpeed links, a local scan of the CSS and JS handles enqueued on the homepage and up to five public URLs you choose, a conservative classification of each handle (protected, async CSS, defer, delay or no change; theme, builder, slider and WooCommerce runtime scripts are protected so inline code never breaks), a preview diff with the reason for every decision, editable exclusions, one-click apply with an automatic snapshot, automatic rollback on failure, up to ten restorable backups and optional PageSpeed before/after comparison. Manual entry and direct PageSpeed Insights links work without any API key. Optionally add a Google PageSpeed Insights API key (stored encrypted or defined as `RLCP_PAGESPEED_API_KEY` in `wp-config.php`) to run a test from the PageSpeed tab and save Performance, LCP, CLS and TBT automatically; the API is called only when you click **Run PageSpeed test**. Actions run live with AJAX and progress feedback, without reloading the page; the same forms remain usable without JavaScript.
* **AI assistant** — optional, click-only actions (explain scan, analyse a pasted PageSpeed report, suggest exclusions from pasted browser console errors and **Let AI optimise**) that use the AI provider the site owner configured in WordPress under Settings → Connectors. The plugin does not store AI API keys, shows exactly what will be sent before every request, and never writes settings directly: AI-reviewed changes go through the preview, confirmation and snapshot flow.
* **Smart Cache Preload** — keeps the NGINX page cache warm on your own site. Builds a same-host queue from the WordPress core sitemap plus Yoast, Rank Math or SEOPress sitemaps when present, the homepage and selected post types and taxonomies. Re-warms after a full purge, after post or product updates and approved comments, and on an optional schedule (off, every 6 hours, every 12 hours or daily; default every 12 hours). Requests are sent in small batches with a configurable delay, a lock, a 10-second timeout, no cookies, no redirects and a stop after repeated server errors. Results record the HTTP response and cache status (MISS, HIT or BYPASS) per URL. Use the **Preload** tab in **RL Cache** and run a warm-up from the admin screen or with `wp rlcp preload run` and `wp rlcp preload status`.
* **LCP & Lazy Load Optimization** — improves Largest Contentful Paint using first-party browser signals only. A tiny inline beacon measures the LCP element on public cacheable pages (separately for mobile and desktop), storing only the element type, image source/srcset, selector, viewport and page URL. It preloads the stored LCP image or background image, adds `fetchpriority="high"` and removes `loading="lazy"` from that image only; text LCP is never changed. Native `loading="lazy"` is added to images and iframes below the fold while protecting LCP images, product galleries and sliders. An optional click-to-load **Video facade** replaces YouTube and Vimeo iframes with a thumbnail/play button. Use the **LCP & Lazy Load** tab in **RL Cache**.

Nothing in Recommended Settings or these optimisation modules changes without an administrator click. No performance score is promised: results depend on your theme, plugins and hosting, and previous settings can be restored at any time. The applied profile is tied to an active Premium licence: if the licence expires, is cancelled or is refunded, the plugin reverts to the snapshot from before the first Premium apply (manual edits are preserved by removing only the handles added by the profile). The free plugin features remain unlimited; you can still configure script defer, delay and async CSS manually.

In the free version the **Recommended Settings**, **Preload** and **LCP & Lazy Load** menu items in the **Premium** group show a short explanation, a static preview of the Premium screen and an upgrade link. There are no fake form fields, banners, global notices or nag screens.

**Migrating from cPanel NGINX Cache Manager**

If the old `cpanel-nginx-cache` plugin is active, this plugin copies its settings, state and queued events on activation and first admin load, re-encrypts stored credentials for the new key format, moves scheduled purges to the new `rlcp_background_purge` hook and records a flag in `rlcp_migrated_from_legacy`. Administrators see a notice asking them to deactivate the old plugin; this plugin does not register purge hooks while the old plugin is active. Legacy options are kept untouched.

== External services ==

This plugin does not contact RosendoLabs, GitHub or WordPress.org for updates, telemetry, tracking, promotions or upsells. It never loads external fonts, scripts, stylesheets or CDNs for its own interface or features; Archivo and JetBrains Mono are bundled under the SIL Open Font License with their licence files in `assets/fonts/`. When the optional Premium Video facade replaces a YouTube iframe that the page already embeds, the facade thumbnail is loaded from the video's own YouTube image URL; the player itself is loaded only after the visitor clicks play. Vimeo uses the iframe's `data-thumbnail` when provided and otherwise shows a local play placeholder.

**Disk Cache (free, local only)**

Disk Cache stores page copies in the site's own `wp-content/cache/rl-cache/` directory and reads them through a local `advanced-cache.php` drop-in. It makes no external network requests, sends no data to RosendoLabs or any third party, sets no cookies, stores no IP addresses and does not query a database in the drop-in. The optional Apache/LiteSpeed **Serve without PHP** mode writes only to the site's own `.htaccess` and cache directory, and the built-in self-test requests only the site's own homepage twice as a guest. If another page cache is active, Disk Cache stays off and never overwrites its drop-in.

**Smart Cache Preload (Premium only)**

Smart Cache Preload only requests public URLs on the site's own host. It does not call an external service and does not send data to RosendoLabs or any third party.

* **What is requested:** the homepage, URLs discovered from this site's own WordPress core sitemap (or a locally detected Yoast, Rank Math or SEOPress sitemap), and selected post types and taxonomies. Only same-host URLs are queued; external URLs, query strings, redirects and excluded pages are skipped.
* **When it runs:** when an administrator clicks **Warm now** or runs `wp rlcp preload run`, after a full cache purge, after relevant post/product updates and approved comments, and on the configured schedule when enabled.
* **What is sent:** an HTTP GET request to the site's own public URL with the `RL Cache Preload` (or `RL Cache Preload Mobile`) user agent and no cookies.
* **What is stored locally:** the HTTP status, cache status header when present, result error and duration, plus run totals in `rlcp_preload_*` options and the Activity log.

**LCP beacon (Premium only)**

LCP detection uses a tiny inline script on the site's own public cacheable pages and sends the result to the site's own REST route `/wp-json/rlcp/v1/lcp`. It does not call an external service.

* **What is collected:** page URL without query strings or fragments, viewport (mobile or desktop), LCP element type (img, background, video poster or text), image URL/srcset/sizes and a short CSS selector.
* **What is never collected:** cookies, IP addresses, user identifiers, emails, orders, cPanel credentials or private page HTML. The beacon does not run for logged-in visitors, WooCommerce cart/checkout/account pages or other requests excluded by the cache header rules.
* **Sampling and storage:** at most three reports per URL and viewport are accepted in a 15-minute window and at most three per URL/viewport are stored until the data is refreshed; stored LCP data is capped and kept only on this site. Once fresh data exists for a URL, the beacon is removed from that URL's HTML on the next cache purge and warm-up.
* **Opt out:** disable LCP optimization in the **LCP & Lazy Load** tab or exclude paths/page IDs with the per-page disable list. Resetting LCP data removes stored entries immediately.

**cPanel UAPI endpoint (all editions)**

The plugin contacts the cPanel UAPI endpoint configured by the administrator (for example `https://server.example.com:2083`). The request is sent to the server that hosts the site's own cPanel account, never to a RosendoLabs server.

* **What is sent:** an HTTPS request to `/execute/NginxCaching/<function>` on the configured cPanel host with an `Authorization` header containing the configured cPanel account username and API token (or password if the legacy password method is selected) plus `Accept: application/json`.
* **When it is sent:** when an administrator clicks **Clear cache now** or **Test connection**, when a WP-CLI command runs, when an enabled automatic trigger queues a purge and WP-Cron runs it, and when the configured connection is verified after saving connection settings.
* **What is received:** only the cPanel UAPI JSON response, stored locally as the last result and recent history.
* **Consent:** no request is sent until the administrator configures the cPanel URL and credentials or explicitly runs a connection test. The "Open cPanel API Tokens" link is a normal link opened in the browser; it makes no request from the plugin.

**Freemius (licensing and opt-in)**

The plugin bundles the Freemius WordPress SDK (version 2.13.5) for licensing, optional opt-in and premium updates. Freemius is an external service.

* **Opt-in is optional.** Skipping it does not block the plugin and all free features keep working without limits. The plugin does not send account data to Freemius before the administrator opts in or activates a licence.
* **What is sent after opt-in or licence activation:** the site URL and name, WordPress and PHP versions, plugin version, and the Freemius account email. No cPanel credentials, post content, customer data or orders are sent.
* **When it is sent:** during opt-in, licence activation or validation, and update checks after opt-in.
* **Privacy:** see https://freemius.com/privacy/ .

**Google PageSpeed Insights (Premium only, optional)**

The PageSpeed tab includes plain links to Google PageSpeed Insights (`https://pagespeed.web.dev/`) that open in a new browser tab, including a link pre-filled with this site's homepage URL. If the administrator opens a link, Google receives the tested URL directly from the browser under Google's terms and privacy policy.

The plugin can also call the Google PageSpeed Insights API, but only when the administrator saves a Google Cloud API key and clicks **Run PageSpeed test**. No request is made automatically, and manual entry works without any key.

* **API key storage:** a key entered in the plugin is stored encrypted with the plugin encryption key (libsodium secretbox or AES-256-GCM). Alternatively, define `RLCP_PAGESPEED_API_KEY` in `wp-config.php` to keep it out of the database. The key is never rendered, logged, exported or included in activity entries. The AI provider key configured in **Settings → Connectors** is separate and is not used for PageSpeed.
* **What is sent:** an HTTPS request to `https://www.googleapis.com/pagespeedonline/v5/runPagespeed` containing a public URL on this site (query strings and fragments removed), the selected strategy (`mobile` or `desktop`), `category=performance` and the configured API key.
* **When it is sent:** only when an administrator clicks **Run PageSpeed test**. There are no automatic requests and no automatic retries.
* **What is received:** Google's JSON report. Only Performance, LCP, CLS and TBT are extracted and stored locally in `rlcp_recommended_metrics` for comparison. Response bodies and API keys are never stored in the activity log.
* **Costs and terms:** API quota and any charges belong to the administrator's own Google Cloud account. Use of Google PageSpeed Insights is subject to Google's terms and privacy policy.

**AI assistant (Premium only, WordPress 7.0+)**

The AI assistant uses the AI provider that the site owner already configured in WordPress under **Settings → Connectors**. The plugin never asks for, stores or transports AI provider API keys; it calls the WordPress AI Client, which sends the prompt to the configured provider. Provider usage costs are paid by the site owner directly to their AI provider.

* **When it is sent:** only after the administrator clicks one of the assistant actions, reviews the exact payload shown in the plugin screen, and clicks **Send to AI provider**. There are no automatic requests and no automatic retries.
* **What is sent:** scanned CSS/JS handles and their recommendations, public URLs on this site with query strings removed, manually entered PageSpeed metrics or pasted report text, and pasted browser console errors with token-like query values redacted.
* **What is never sent:** cPanel credentials, cookies, user data, orders, emails or private page HTML.
* **Availability:** the assistant is disabled when WordPress is older than 7.0 or when no AI provider is configured; the rest of the Premium features keep working.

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
8. RL Cache in the WordPress admin bar opens a menu with Status, Page Cache, Clear NGINX Cache / Clear Disk Cache and Settings from any front-end page.

== Changelog ==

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
