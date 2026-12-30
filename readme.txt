=== RL Cache Performance for cPanel with NGINX Caching ===
Contributors: drosendo
Tags: cache, nginx, cpanel, purge, performance
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Purge the cPanel NGINX cache from WordPress, WP-CLI and automatic triggers, with optional cache headers, script defer, delay scripts and async CSS.

== Description ==

RL Cache Performance manages the NGINX cache that cPanel serves for an account directly from WordPress. It also includes optional front-end performance features that work independently of the cache purge controls.

**Cache purges and NGINX controls**

* **Clear cache now** on the plugin screen, an admin bar link, and a token-protected action URL.
* **Automatic purges** queued by WP-Cron when posts, pages, products, custom post types, terms, comments, menus, widgets, settings, plugins or the theme change.
* **Background queue** with a configurable delay so several edits become one cPanel UAPI request.
* **WP-CLI** commands: `wp rlcp status`, `test`, `purge`, `enable`, `disable`, `queue`, `reset_queue` and `reset_config`.
* **Import / Export** tab downloads a JSON backup of the non-sensitive settings and imports validated settings on another site. Passwords and API tokens are never exported or imported, and existing stored credentials are kept unchanged.
* **Production guard** refuses purges outside the production environment so a staging site on the same cPanel account cannot flush the live cache.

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

**Migrating from cPanel NGINX Cache Manager**

If the old `cpanel-nginx-cache` plugin is active, this plugin copies its settings, state and queued events on activation and first admin load, re-encrypts stored credentials for the new key format, moves scheduled purges to the new `rlcp_background_purge` hook and records a flag in `rlcp_migrated_from_legacy`. Administrators see a notice asking them to deactivate the old plugin; this plugin does not register purge hooks while the old plugin is active. Legacy options are kept untouched.

== External services ==

This plugin does not contact RosendoLabs, GitHub, WordPress.org or any other third-party service for updates, telemetry, tracking, promotions or upsells.

It contacts only the cPanel UAPI endpoint configured by the administrator (for example `https://server.example.com:2083`). The request is sent to the server that hosts the site's own cPanel account, never to a RosendoLabs server.

* **What is sent:** an HTTPS request to `/execute/NginxCaching/<function>` on the configured cPanel host with an `Authorization` header containing the configured cPanel account username and API token (or password if the legacy password method is selected) plus `Accept: application/json`.
* **When it is sent:** when an administrator clicks **Clear cache now** or **Test connection**, when a WP-CLI command runs, when an enabled automatic trigger queues a purge and WP-Cron runs it, and when the configured connection is verified after saving connection settings.
* **What is received:** only the cPanel UAPI JSON response, stored locally as the last result and recent history.
* **Consent:** no request is sent until the administrator configures the cPanel URL and credentials or explicitly runs a connection test. The "Open cPanel API Tokens" link is a normal link opened in the browser; it makes no request from the plugin.

No external fonts, scripts, stylesheets, images or CDNs are loaded. Archivo and JetBrains Mono are bundled under the SIL Open Font License; their licence files are included in `assets/fonts/`.

== Installation ==

1. Upload the `rl-cache-performance-for-cpanel-with-nginx-caching` folder to `wp-content/plugins/` or upload the release ZIP in **Plugins → Add New → Upload Plugin**.
2. Activate the plugin. The **RL Cache** menu appears in the admin sidebar.
3. Open **RL Cache → Settings → API & Credentials**. Enter the cPanel URL (for example `https://server.example.com:2083`), the cPanel account username and an API token created in cPanel under **Security → Manage API Tokens**.
4. Save the settings, open **RL Cache → Connection** and run **Test connection**.
5. Optional: enable automatic purges and choose trigger events in **Settings → Automatic Purge**.
6. Optional: configure **Settings → Cache Headers**, **Scripts** and **Async CSS**.

Cache without the cPanel connection: the Scripts and Async CSS features work on any host without cPanel or NGINX. The cache headers policy only matters when a shared cache reads its headers.

== Frequently Asked Questions ==

= Does this plugin work without NGINX or cPanel? =

The cache purge controls and NGINX enable/disable controls need a cPanel account with NGINX caching enabled (the `NginxCaching` UAPI module supplied by ea-nginx). Script defer, Delay scripts, Delay Inline Snippets and Async CSS are WordPress output filters and work on any WordPress host without cPanel or NGINX. Cache headers are only useful when cPanel NGINX, a CDN or another reverse proxy reads them.

= Why does the plugin refuse to purge or change caching? =

The plugin only purges on a production environment. A site counts as production when `wp_get_environment_type()` is `production`, `WP_ENV` is unset or `production`, and the hostname does not look like staging, dev, test, local or sandbox. This prevents a staging site from flushing the live cache when both share one cPanel account. Developers can override the check with the `rlcp_is_production_environment` or `rlcp_allow_non_production` filters.

= Where are credentials stored? =

Credentials are stored in the `rlcp_settings` option. The password/token field is encrypted with libsodium secretbox or AES-256-GCM using `RLCP_KEY`, an auto-generated `.rlcp-cache-key` file outside the document root, or a key derived from the WordPress salts. The plugin refuses to save a credential it cannot encrypt. To keep the token out of the database entirely, define `RLCP_API_TOKEN` in `wp-config.php`.

= Does the plugin connect to any external service? =

Only the cPanel UAPI endpoint configured by the administrator. See the **External services** section above for what is sent, when and why. There is no telemetry, tracking, promotional content or updater service.

= What happens to the old cPanel NGINX Cache Manager plugin? =

Activating this plugin copies the old settings, state, queued events and scheduled purges to the new `rlcp_*` options and re-encrypts stored credentials. Legacy options are never deleted. If the old plugin is still active, administrators see a notice asking them to deactivate it and duplicate purge hooks are not registered. Use the old plugin's own uninstall to remove its options after migrating.

= Is multisite supported? =

The plugin can be activated on a multisite network and stores settings per site. Uninstalling removes only `rlcp_*` options, transients and scheduled events for each site.

= What about "Unknown" NGINX cache state? =

The `NginxCaching` UAPI has no status endpoint. The plugin makes a best-effort read of the local ea-nginx configuration (`/etc/nginx/ea-nginx/cache.json`, the per-account nginx-cache.json or the standalone flag). When those files cannot be read, the screen shows **Unknown** with an explanation instead of claiming the cache is on or off.

== Screenshots ==

1. Overview tab: independent feature sets, setup checklist, last purge status, diagnostics and cache state.
2. Settings: API and credentials, with HTTPS verification and API token defaults.
3. Settings: Scripts tab with defer and delay options; the Async CSS options live in their own tab alongside.
4. Connection tab: connection test result and the token-protected purge action URL.

== Changelog ==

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

= 1.0.3 =
Feature release: Import / Export tab for settings backups. Credentials are never included.

= 1.0.2 =
Bug fix release: Automatic Purge controls, mobile Activity table and admin notice contrast.

= 1.0.1 =
Security hardening release. Update as soon as possible.

= 1.0.0 =
Initial WordPress.org release. No upgrade notice needed.
