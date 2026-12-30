# RL Cache Performance for cPanel with NGINX Caching

**Purge the cPanel NGINX cache from WordPress — on demand, on a schedule, or the moment content changes.**

WordPress 5.7+ · PHP 7.4+ · GPL-2.0-or-later

---

If your host serves pages through cPanel's NGINX cache, editing a post does not update the page a visitor sees until that cache is flushed. This plugin flushes it from inside WordPress, through WP-CLI, and automatically when content, menus, widgets or settings change.

It talks to the cPanel UAPI, so it needs no shell access, no cron job and no server configuration — just a cPanel account and an API token.

> **Use what you need — the two layers are independent.** Cache purges and NGINX controls (**Clear cache now**, automatic purges, admin bar link, WP-CLI purge) need a cPanel account with the `NginxCaching` UAPI module (ea-nginx) enabled and API credentials. **Script defer**, **Delay scripts** (including inline snippets) and **Async CSS** are WordPress output filters and work on any host, with or without cPanel or NGINX. **Front-end cache headers** are only useful when a shared cache (cPanel NGINX, a CDN or another reverse proxy) reads them; leave them off otherwise.

> **Safety first:** the plugin **refuses to purge outside production**. On a host where staging and production share one cPanel account, a staging purge would flush the live site. Detection is based on `wp_get_environment_type()`, `WP_ENV`, and the site hostname, and it can be overridden with a filter when you know what you are doing.

## Features

| | |
|---|---|
| **One-click purge** | A **Clear cache now** button on the settings screen, with live status. |
| **Automatic triggers** | Queue a purge when content, terms, comments, menus, widgets, settings, plugins or the active theme change. |
| **Background queue** | Triggers are coalesced and flushed by cron after a short delay, so ten edits do not mean ten API calls. |
| **WP-CLI** | `wp rlcp purge`, `status`, `test`, `enable`, `disable`, `queue`, `reset_config`, `reset_queue`. |
| **Proof before purge** | **Test connection** validates the URL, credentials and UAPI access without touching the cache. |
| **Credentials kept safe** | Prefer an API token from `wp-config.php` so it never enters the database. Passwords can be stored encrypted (libsodium secretbox or AES-256-GCM). |
| **Honest diagnostics** | The settings screen reports the environment, cipher, key source, cron health and the result of the last purge. |
| **Cache headers policy** | Anonymous public pages are made cacheable for cPanel NGINX; login, account, checkout, search, preview and form pages always receive `no-store`. |
| **Script defer** | Opt-in `defer` attribute for selected front-end scripts, by handle or URL fragment; jQuery core handles are protected. |
| **Delay scripts** | Opt-in loading of selected scripts on first user interaction or 2.5 s after load; optional interaction-only mode (no timer) and inline snippet delaying (Google Tag Manager loader, Google Sign-In tag). |
| **Async CSS** | Opt-in non-blocking preload of selected stylesheets with an `onload` swap and a `noscript` fallback. |
| **No lock-in** | One folder, no Composer, no build step, no external service. Deactivate and it is gone. |
| **Import / Export** | Download a JSON backup of the non-sensitive settings and import validated settings on another site. Credentials are never exported or imported; existing stored credentials stay untouched. |
| **Tabbed settings screen** | Overview, Settings, Connection, Activity and Import / Export tabs; progressive enhancement (all fields work and show without JS). |

## How it works

```mermaid
flowchart LR
    A[Editor saves a post] --> B[Trigger fires]
    B --> C{Settings valid?<br/>Production?}
    C -- no --> X[Ignored, logged]
    C -- yes --> D[Event appended to queue]
    D --> E[Cron after delay]
    E --> F[cPanel UAPI<br/>cache purge]
    F --> G[Result stored]
    G --> H[Settings screen<br/>+ WP-CLI status]
```

The queue exists because editing one page often touches several objects (post, terms, menu). A short delay coalesces them into a single UAPI call instead of a burst.

## Install

1. In WordPress: **Plugins → Add New → Upload Plugin**, choose `rl-cache-performance-for-cpanel-with-nginx-caching-<version>.zip`, **Install Now**, then **Activate**.
2. After activation a new menu appears at **RL Cache** in the admin sidebar.

Updates are delivered by WordPress.org through the normal **Plugins → Updates** screen. The plugin does not contact GitHub, RosendoLabs or any other update server.

## Configure

Steps 1–5 configure cache purges and need cPanel. If you only want the front-end performance features, skip to step 7.

1. In cPanel, open **Manage API Tokens** and create a token with the *Cache Manager* / file-management scope your host exposes.
2. In WordPress, open **RL Cache**.
3. Enter the cPanel URL (`https://server.example.com:2083`), the cPanel account username, and paste the token.
4. Click **Test connection**. A green result means the credentials and UAPI access are correct.
5. Turn on automatic purging and tick the events you want to react to (**Settings → Automatic Purge**).
6. If the site has a shared cache, review **Manage Cache Headers**, **Excluded Paths** and **Excluded Page IDs** (**Settings → Cache Headers**); without a shared cache, leave cache headers off.
7. Optionally tune **Settings → Scripts** (defer, delay, inline snippets) and **Settings → Async CSS** — every front-end optimisation is opt-in and off by default.

Step-by-step detail, including keeping the token out of the database, is in **[docs/INSTRUCTIONS.md](docs/INSTRUCTIONS.md)**.

## Cache headers

**Only useful with a shared cache.** Without cPanel NGINX, a CDN or another reverse proxy reading these headers, leave **Manage Cache Headers** off. When a shared cache is present, on production the plugin:

- removes restrictive `Cache-Control`, `Pragma` and `Expires` headers for anonymous public pages so cPanel can cache them;
- sends `private, no-store` for logged-in users, authentication/session cookies, query-string/search/filter requests, previews, 404s, feeds, password-protected content, WooCommerce cart, checkout and account pages, nonce-bearing pages and pages matching the configured exclusions;
- lets you add extra path patterns in **RL Cache → Settings → Cache Headers → Excluded Paths** and page IDs in **Excluded Page IDs**.

Legacy `.htaccess` rules that send `Cache-Control: no-store` for `.php`/`.html` (or `ExpiresByType text/html "access plus 0 seconds"`) must be removed; otherwise they override the plugin and cPanel has nothing to cache.

## Script defer

Under **RL Cache → Settings → Scripts → Defer Scripts** you can enable `defer` for selected front-end scripts:

- **Script Handles** — one WordPress handle per line (e.g. `ecs-ajax-pagination`).
- **Script URL Fragments** — one fragment per line; any script whose URL contains it is deferred (e.g. `tweenjs.min.js`).

Off by default. `jquery`, `jquery-core` and `jquery-migrate` are protected (see the `rlcp_defer_protected_handles` filter). Use the `rlcp_should_defer_script` filter for custom rules. Scripts that already carry `async` or `defer` are left untouched, and the filter never runs in admin, AJAX, cron or REST requests. Only use it for scripts that do not need to run before the HTML is parsed.

## Delay scripts

**RL Cache → Settings → Scripts → Delay Scripts** turns matching scripts into inert placeholders (`<script type="text/plain" data-rlcp-delay="1">`) and loads them on the first user interaction (`keydown`, `mousedown`, `mousemove`, `pointerdown`, `touchstart`, `scroll`, `wheel`) or 2.5 s after page load. Use the handle list (`google_gtagjs`) or URL fragments (`googletagmanager.com/gtag/js`). Only list analytics/tracking scripts that are not needed for rendering.

A small footer loader (`#rlcp-delay-loader`) restores the placeholders: it recreates external delayed scripts with their original `id`, and re-executes inline placeholders as real `<script>` elements.

- **Delay Until Interaction Only** (`rlcp_delay_scripts_interaction_only`) — drop the 2.5 s fallback timer: delayed scripts load on the first real user interaction only. Pages without interaction never load the delayed scripts.
- **Delay Inline Snippets** (`rlcp_delay_inline_snippets_enabled`) — buffers front-end HTML (`template_redirect`, GET/HEAD only; skipped for admin, AJAX, REST, cron, feeds, robots, trackback, embeds and the Customizer) and rewrites snippets printed outside the WordPress script queue — the Google Tag Manager inline loader (`googletagmanager.com/gtm.js`) and the Google Sign-In tag (`accounts.google.com/gsi/client`) — into the same placeholders. Inline `<script type="application/ld+json">` and ordinary scripts are left untouched. The rewrite is idempotent, and the loader is injected before `</body>` if `wp_footer` did not print it. Extend or replace the fragment list with the `rlcp_delay_inline_fragments` filter.

## Async CSS

**RL Cache → Settings → Async CSS** rewrites selected stylesheets into `rel="preload" as="style"` with `onload="this.onload=null;this.rel='stylesheet'"` and a `<noscript>` fallback, so non-critical CSS stops blocking the first paint. List handles (`sbistyles-css`) or URL fragments (`/instagram-feed-pro/css/`); a handle may be given with or without the `-css` suffix. Styles with `media="print"` or an existing `onload` are skipped, and handles listed in `rlcp_async_protected_style_handles` stay render-blocking. Never list the theme/Elementor frontend or the above-the-fold page CSS.

## Settings reference

All values live in the single `rlcp_settings` option. Legacy plugin options are copied once by the migrator on activation/first admin load.

| Option key | Field | Default | Purpose |
|---|---|---|---|
| `rlcp_cpanel_url` / `rlcp_cpanel_username` / `rlcp_cpanel_password` | API & Credentials | empty | cPanel endpoint and credentials (`rlcp_cpanel_password` holds the encrypted token when not defined in `wp-config.php`). |
| `rlcp_cpanel_auth_method` | Authentication Method | `api_token` | `api_token` or `password`. |
| `rlcp_cpanel_verify_ssl` | SSL Verification | `1` | Verify the cPanel certificate. |
| `rlcp_cpanel_auto_clear` / `rlcp_purge_events` / `rlcp_queue_delay` | Automatic Purge | off / all triggers / `15` | Trigger set and background queue delay (5–300 s). |
| `rlcp_cache_headers_enabled` | Manage Cache Headers | `0` | Front-end cache header policy (production only). |
| `rlcp_excluded_paths` | Excluded Paths | empty | One path/URL per line; `(.*)` wildcard; `#` comments. Filter: `rlcp_excluded_paths`. |
| `rlcp_excluded_page_ids` | Excluded Page IDs | empty | Page IDs never cached (one per line or commas). Filter: `rlcp_excluded_page_ids`. |
| `rlcp_cache_max_age` | Public Max-Age | `0` | Optional `Cache-Control: public, max-age` (0 = cPanel TTL). |
| `rlcp_defer_scripts_enabled` / `rlcp_defer_script_handles` / `rlcp_defer_script_urls` | Defer Scripts | off / empty | Handles or URL fragments that receive `defer`. |
| `rlcp_delay_scripts_enabled` / `rlcp_delay_script_handles` / `rlcp_delay_script_urls` | Delay Scripts | off / empty | Handles or URL fragments converted to delayed placeholders. |
| `rlcp_delay_scripts_interaction_only` | Delay Until Interaction Only | `0` | Load delayed scripts only on real user interaction (no 2.5 s timer). |
| `rlcp_delay_inline_snippets_enabled` | Delay Inline Snippets | `0` | Also delay the GTM inline loader and Google Sign-In tag via output buffering. |
| `rlcp_async_css_enabled` / `rlcp_async_style_handles` / `rlcp_async_style_urls` | Async CSS | off / empty | Handles or URL fragments loaded as non-blocking stylesheets. |

Lists accept one entry per line; lines starting with `#` are ignored. Handle lists are sanitized with `sanitize_key()`.

## WP-CLI

```bash
wp rlcp status          # configuration, queue, feature flags and last purge
wp rlcp test            # validate credentials, do not purge
wp rlcp purge           # purge now
wp rlcp enable          # turn NGINX caching on for the account
wp rlcp disable         # turn NGINX caching off for the account
wp rlcp queue           # show queued events
wp rlcp reset_queue     # drop scheduled events and the queue
wp rlcp reset_config    # reset the account's NGINX caching configuration
```

## Filters

| Filter | Default | Purpose |
|---|---|---|
| `rlcp_is_production_environment` | auto-detected | Override the production check. |
| `rlcp_allow_non_production` | `false` | Permit purging outside production. |
| `rlcp_key_file` | `dirname(ABSPATH)/.rlcp-cache-key` | Where the auto-generated encryption key lives. Ignored if the path is inside the document root or is a symlink. |
| `rlcp_spawn_cron` | `true` | Return `false` to stop the plugin spawning its own cron run. |
| `rlcp_debug_log` | `WP_DEBUG` | Write diagnostics to the error log when WP_DEBUG is off (`true`), or silence them (`false`). |
| `rlcp_manage_headers` | production bool | Force or disable front-end cache header management. |
| `rlcp_allow_insecure_http` | `false` | Allow a plain `http://` cPanel URL (not recommended). |
| `rlcp_excluded_paths` | `string[]` | Paths that must never be cached (default empty). |
| `rlcp_excluded_page_ids` | `int[]` | Page IDs that must never be cached (default empty). |
| `rlcp_should_never_cache` | `bool` | Force a request to receive `no-store`. |
| `rlcp_allowed_query_args` | `string[]` | Query arguments allowed to stay cacheable. |
| `rlcp_defer_protected_handles` | `string[]` | Handles that are never deferred. |
| `rlcp_should_defer_script` | `bool` | Override whether a script is deferred. |
| `rlcp_delay_protected_handles` | `string[]` | Handles that are never delayed. |
| `rlcp_should_delay_script` | `bool` | Override whether a script is delayed. |
| `rlcp_delay_inline_fragments` | `string[]` | URL fragments of inline/external snippets rewritten in the buffered HTML. |
| `rlcp_async_protected_style_handles` | `string[]` | Style handles that must stay render-blocking. |
| `rlcp_should_async_style` | `bool` | Override whether a stylesheet loads asynchronously. |

```php
// Allow purging on a staging site that has its own NGINX cache.
add_filter( 'rlcp_allow_non_production', '__return_true' );
```

## Requirements

- WordPress 5.7 or later (tested up to 7.2)
- PHP 7.4 or later (tested on 7.4 and 8.3)
- **For cache purges and NGINX controls:** a cPanel account with NGINX caching enabled (the `NginxCaching` UAPI module / ea-nginx) and API access
- **For Script defer, Delay scripts and Async CSS:** no extra requirements — works on any WordPress host, with or without cPanel or NGINX
- **For Front-end cache headers:** a shared cache that reads `Cache-Control` (cPanel NGINX, CDN or reverse proxy); not useful without one
- PHP `sodium` or `openssl` for encrypted credential storage (both are standard)

## Documentation

- **[docs/INSTRUCTIONS.md](docs/INSTRUCTIONS.md)** — complete setup, settings reference, cache header and front-end optimisation reference, trigger reference, troubleshooting
- **[readme.txt](readme.txt)** — WordPress.org-style summary, filters and changelog

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
