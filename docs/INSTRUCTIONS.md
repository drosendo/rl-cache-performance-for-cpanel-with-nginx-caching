# RL Cache Performance — Instructions

Everything you need to install, configure and operate the plugin. Written for someone who has never used it before.

- [1. Requirements](#1-requirements)
- [2. Install](#2-install)
- [3. Create a cPanel API token](#3-create-a-cpanel-api-token)
- [4. Enter the settings](#4-enter-the-settings)
- [5. Test the connection](#5-test-the-connection)
- [6. Turn on automatic purging](#6-turn-on-automatic-purging)
- [7. Trigger reference](#7-trigger-reference)
- [8. Purging by hand](#8-purging-by-hand)
- [9. Front-end cache headers](#9-front-end-cache-headers)
- [10. Front-end scripts and styles](#10-front-end-scripts-and-styles)
  - [10.1 Script defer](#101-script-defer)
  - [10.2 Delay scripts](#102-delay-scripts)
  - [10.3 Async CSS](#103-async-css)
- [11. WP-CLI reference](#11-wp-cli-reference)
- [12. Keeping credentials safe](#12-keeping-credentials-safe)
- [13. Environments and staging](#13-environments-and-staging)
- [14. Health checks](#14-health-checks)
- [15. Troubleshooting](#15-troubleshooting)
- [16. Filters](#16-filters)
- [17. Uninstall](#17-uninstall)

---

## 1. Requirements

| | |
|---|---|
| WordPress | 5.7 or later (tested to 7.1) |
| PHP | 7.4 – 8.4 |
| Host | **Cache purges/NGINX controls:** cPanel with NGINX caching enabled. **Script defer, Delay scripts and Async CSS:** any WordPress host, with or without cPanel/NGINX |
| Network | The site must be able to reach your cPanel host on its HTTPS port (usually **2083**), only for cache purges |
| Optional | PHP `sodium` (preferred) or `openssl` for encrypted credential storage |

### What needs cPanel or NGINX?

The plugin has two independent layers. You can use one without the other.

| Feature | What it needs |
|---|---|
| **Cache purges and NGINX controls** — Clear cache now, automatic triggers, admin bar link, action URL, `wp rlcp purge/enable/disable/reset_config` | cPanel account with the `NginxCaching` UAPI module (ea-nginx) enabled and API credentials |
| **Front-end cache headers** — Manage Cache Headers, Excluded Paths, Excluded Page IDs | A shared cache that reads `Cache-Control` (cPanel NGINX, a CDN or another reverse proxy). Without one it is not useful — leave it off |
| **Script defer, Delay scripts, Delay Inline Snippets, Async CSS** | Nothing extra: these are WordPress output filters and work on any WordPress host, with or without cPanel or NGINX |

If you only want the front-end performance features, skip the cPanel and API
credential setup in §3–§5 and configure **Settings → Scripts** and
**Settings → Async CSS** directly. The cache purge controls will simply report
that the `NginxCaching` module is unavailable.

Check that NGINX caching is actually on for your account before configuring cache purges. In cPanel look for **NGINX Cache Manager**, or ask your host. The plugin can switch it on for you once configured (`wp rlcp enable`).

## 2. Install

### Upload a release

1. Upload `rl-cache-performance-for-cpanel-with-nginx-caching-<version>.zip` in **Plugins → Add New → Upload Plugin**.
2. Choose the zip → **Install Now** → **Activate**.

After activation a new menu appears at **RL Cache**. Updates are delivered by WordPress.org through **Plugins → Updates**; the plugin does not use GitHub or any custom update server.

> The zip unpacks to a single `rl-cache-performance-for-cpanel-with-nginx-caching/` folder. If you unzip manually, make sure the plugin file sits at `wp-content/plugins/rl-cache-performance-for-cpanel-with-nginx-caching/rl-cache-performance-for-cpanel-with-nginx-caching.php`.

## 3. Create a cPanel API token

A token is better than a password: it can be revoked on its own, and it never has to be stored in WordPress.

1. Log in to cPanel.
2. Open **Security → Manage API Tokens**.
3. **Create** a token. Give it a name such as `wordpress-cache`.
4. Leave the expiry blank, or set a date you will remember.
5. Copy the token now — cPanel shows it once.

If your host hides API tokens, you can use the cPanel password instead; see [§12](#12-keeping-credentials-safe).

## 4. Enter the settings

Go to **RL Cache**. The screen is organised into four tabs:

| Tab | Contents |
|---|---|
| **Overview** | Setup checklist, last purge status, cache state and the diagnostics table. |
| **Settings** | The configuration form, split into sub-tabs: **API & Credentials**, **Automatic Purge**, **Cache Headers**, **Scripts**, **Async CSS**. One **Save settings** button saves the whole form. |
| **Connection** | **Test connection** result and the token-protected action URL. |
| **Activity** | Purge history. |

Tabs are progressive enhancement: without JavaScript all panels are visible and every field still works.

### 4.1 Connection and purge fields

| Field | Example | Notes |
|---|---|---|
| **cPanel URL** | `https://server.example.com:2083` | Must include the scheme and the cPanel port. `https://` is strongly preferred — a password sent over plain HTTP is readable on the network. |
| **cPanel account username** | `myaccount` | The account name, not the email address. |
| **Authentication** | *API token* | Choose *API token* unless your host has tokens disabled. |
| **API token** | `ABCDEF…` | Paste the token from §3. |
| **SSL Verification** | on | Leave on unless the cPanel hostname does not match its certificate. |
| **Automatic purge** | on | Enables the trigger system. |
| **Queue delay** | `15s` | How long to wait before flushing, so a burst of edits becomes one API call (5–300 s). |

**Clear cache now** flushes immediately. **Test connection** checks the settings without purging.

### 4.2 Front-end options

All front-end options are in the **Settings** tab and are opt-in (all off by default).

| Sub-tab | Setting | Option key | Default |
|---|---|---|---|
| Cache Headers | Manage Cache Headers | `rlcp_cache_headers_enabled` | `0` (off) |
| Cache Headers | Excluded Paths | `rlcp_excluded_paths` | empty |
| Cache Headers | Excluded Page IDs | `rlcp_excluded_page_ids` | empty |
| Cache Headers | Public Max-Age | `rlcp_cache_max_age` | `0` (use cPanel TTL) |
| Scripts | Defer Scripts | `rlcp_defer_scripts_enabled` | off |
| Scripts | Script Handles / Script URL Fragments | `rlcp_defer_script_handles` / `rlcp_defer_script_urls` | empty |
| Scripts | Delay Scripts | `rlcp_delay_scripts_enabled` | off |
| Scripts | Delay Script Handles / Delay Script URL Fragments | `rlcp_delay_script_handles` / `rlcp_delay_script_urls` | empty |
| Scripts | Delay Until Interaction Only | `rlcp_delay_scripts_interaction_only` | off |
| Scripts | Delay Inline Snippets | `rlcp_delay_inline_snippets_enabled` | off |
| Async CSS | Async CSS | `rlcp_async_css_enabled` | off |
| Async CSS | Style Handles / Style URL Fragments | `rlcp_async_style_handles` / `rlcp_async_style_urls` | empty |

All values are stored in the single `rlcp_settings` option. Legacy plugin options are copied once by the migration on activation/first admin load. Handle and URL lists take one entry per line; lines starting with `#` are ignored; handles are sanitized with `sanitize_key()`.

## 5. Test the connection

Click **Test connection** (Connection tab). The result distinguishes between the failures you will actually hit:

| Result | Meaning |
|---|---|
| Success | Credentials and UAPI access are correct. Proceed. |
| `401` / *authentication failed* | Wrong username, wrong token, or the token was revoked. |
| `403` | The account lacks permission for the cache endpoint. |
| *cURL error 60 / certificate* | The cPanel hostname does not match its certificate. Use the exact hostname from cPanel, with `https://`. |
| *cURL error 28 / timed out* | The server cannot reach the cPanel port. Ask the host to allow outbound `2083`. |
| *Could not resolve host* | Typo in the URL. |

## 6. Turn on automatic purging

1. Tick **Automatic purge**.
2. Tick the events you want to react to (see the next section).
3. **Save changes**.
4. Confirm cron is running — the settings screen shows the next scheduled run. If it says *"no scheduled event"* while events are queued, see [§15](#15-troubleshooting).

## 7. Trigger reference

Triggers are grouped. Enabling a group does not enable its members — tick each event you need.

| Trigger | Group | Fires when |
|---|---|---|
| Post, page, product, and custom post type saves | content | Content is created or updated (`save_post`) |
| Post trash, delete, and restore actions | content | Content is trashed, deleted or restored |
| Publish, unpublish, and status transitions | content | Status moves between draft, pending, private and published |
| Categories, tags, and custom taxonomy changes | taxonomy | Terms are created, edited, deleted or assigned |
| Comment creates, edits, deletes, and moderation | taxonomy | Comments appear or their moderation state changes |
| Navigation menu updates | site | A menu is edited |
| Widget changes | site | `sidebars_widgets` changes |
| Settings changes | site | An option is added, updated or deleted |
| Plugin activation and deactivation | site | A plugin is activated or deactivated |
| Theme switch and Customizer saves | site | The theme changes or Customizer settings are saved |

**Recommended starting point:** *content*, *status transitions*, *menu updates* and *settings changes*. Add the rest only if your cached pages display comments, widgets or taxonomy listings.

Every trigger is additive — more triggers mean more purges, never stale pages.

## 8. Purging by hand

- **RL Cache → Clear cache now** — purges immediately and records the result.
- **Admin bar** — a purge link appears for administrators when the plugin is configured.
- **Action URL** — a token-protected URL on the Connection tab (expires after 12–24 hours).
- **WP-CLI** — see [§11](#11-wp-cli-reference).

## 9. Front-end cache headers

**Only useful with a shared cache.** If the site does not sit behind cPanel NGINX, a CDN or another reverse proxy that reads `Cache-Control`, leave **Manage Cache Headers** off: the policy changes response headers but there is no shared cache to benefit.

On production, when a shared cache is present, the plugin manages the response headers cPanel's NGINX cache reads. The class is `RLCP_Headers`; the policy runs on `template_redirect` at priority 99 and only when the request is a public, anonymous, cacheable document.

**Cacheable responses** — the plugin removes `Cache-Control`, `Pragma` and `Expires`, so cPanel NGINX can store the HTML. The default cPanel TTL (60 minutes) applies unless **Public Max-Age** (`rlcp_cache_max_age`, 0–86400 s) is set, in which case `Cache-Control: public, max-age=<value>` is added.

**Never cached** — these receive `Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0` and `Pragma: no-cache`:

- non-GET/HEAD requests, admin, AJAX, cron, REST and logged-in users;
- previews, search results, 404s, feeds, embeds, robots and password-protected content;
- authentication/session cookies (`wordpress_logged_in_`, `wordpress_sec_`, `wp-postpass_`, `comment_author_`, `PHPSESSID`, and `woocommerce_*` — filter `rlcp_bypass_cookie_prefixes`);
- any query string except the analytics parameters allowed by `rlcp_allowed_query_args`;
- pages that render a WordPress nonce, WooCommerce cart, checkout or account pages (`is_cart()`, `is_checkout()`, `is_account_page()`), and requests with `DONOTCACHEPAGE` defined;
- paths matching **Excluded Paths** (`rlcp_excluded_paths`, one path or URL per line, `(.*)` wildcard, `#` comments) and page IDs in **Excluded Page IDs** (`rlcp_excluded_page_ids`) — both empty by default and extendable with the `rlcp_excluded_paths` and `rlcp_excluded_page_ids` filters.

Remove any legacy `.htaccess` block that sets `Cache-Control: no-cache, no-store, must-revalidate` for `\.(php|html?)$`, and avoid `ExpiresByType text/html "access plus 0 seconds"`; either header overrides the plugin and prevents cPanel NGINX from caching HTML. Static files (CSS, JS, images) are not touched.

## 10. Front-end scripts and styles

Three independent, opt-in features — **Script defer**, **Delay scripts** and **Async CSS**. They live in the **Scripts** and **Async CSS** sub-tabs of **RL Cache**. These features run entirely inside WordPress and do **not** need cPanel credentials or NGINX: they work on any host, with or without a cPanel cache. None of them runs in admin, AJAX, cron or REST requests, and none changes what is stored in the database.

### 10.1 Script defer

Adds the `defer` attribute to selected front-end scripts via WordPress's `script_loader_tag` filter:

- **Script Handles** — one handle per line (e.g. `ecs-ajax-pagination`); the `-js` suffix is optional.
- **Script URL Fragments** — one fragment per line; any script URL containing the fragment is deferred (e.g. `tweenjs.min.js`).

`jquery`, `jquery-core` and `jquery-migrate` are protected and never deferred unless removed with `rlcp_defer_protected_handles`. Scripts that already carry `async` or `defer` are left untouched. When a handle has inline data (for example `-js-before`), only the external `<script src>` tag receives `defer`; the inline data script is left alone. Use `rlcp_should_defer_script` for custom rules. Only defer scripts that inline code does not expect to have run before it.

### 10.2 Delay scripts

Converts matching scripts into inert placeholders and loads them later:

```html
<script type="text/plain" data-rlcp-delay="1" data-rlcp-src="…" id="original-id"></script>
```

- **Delay Script Handles** — handles such as `google_gtagjs` (the `-js` suffix is optional).
- **Delay Script URL Fragments** — URL fragments such as `googletagmanager.com/gtag/js`.
- Protected handles default to `jquery`, `jquery-core`, `jquery-migrate` (`rlcp_delay_protected_handles`).
- Only external `<script src>` tags are rewritten, even when the handle also prints inline data; the inline configuration script still runs and pushes its commands to `dataLayer`.

A small footer loader (`<script id="rlcp-delay-loader">`) restores the placeholders: it recreates each external script with its original `id` and `async`, and re-executes inline placeholders as real scripts. It runs on the first **`keydown`, `mousedown`, `mousemove`, `pointerdown`, `touchstart`, `scroll` or `wheel`** event.

Options:

- **Delay Until Interaction Only** (`rlcp_delay_scripts_interaction_only`) — removes the fallback timer, so delayed scripts load on the first real user interaction only. Visitors who never interact never download the tags. Best for PageSpeed-style lab audits, but analytics will not see non-interacting sessions.
- **Delay Inline Snippets** (`rlcp_delay_inline_snippets_enabled`) — requires *Delay Scripts* to be enabled. WordPress's `script_loader_tag` filter never sees snippets printed as raw HTML, so this option starts an output buffer on `template_redirect` (GET/HEAD requests only; skipped for admin, AJAX, cron, REST, feeds, robots, trackback, embeds and the Customizer) and rewrites matching snippets in the final HTML into the same placeholders. Default fragments:
  - `googletagmanager.com/gtm.js` — the Google Tag Manager inline loader (its `<noscript>` iframe is left untouched);
  - `accounts.google.com/gsi/client` — the Google Sign-In client tag.

  Inline `<script type="application/ld+json">` blocks, ordinary inline scripts and any script that already has `data-rlcp-delay` are left untouched. The rewrite is idempotent, and if `wp_footer` did not print the loader (no delayed enqueued script on the page) the loader is injected before `</body>`. Change the fragment list with the `rlcp_delay_inline_fragments` filter.

Only list analytics, tag-manager, chat or sign-in scripts that are not needed for rendering. Verify after enabling: load a page, open DevTools → Network, confirm the scripts are absent, then click/scroll and confirm they load without console errors.

### 10.3 Async CSS

Rewrites selected stylesheet links to a non-blocking pattern:

```html
<link rel="preload" as="style" href="…" onload="this.onload=null;this.rel='stylesheet'" />
<noscript><link rel="stylesheet" href="…" /></noscript>
```

- **Style Handles** — handles such as `sbistyles-css`; the `-css` suffix is optional.
- **Style URL Fragments** — fragments such as `/instagram-feed-pro/css/`.
- Styles with `media="print"` or an existing `onload` are skipped; handles listed in `rlcp_async_protected_style_handles` stay render-blocking.

Never list the theme/Elementor frontend or above-the-fold page CSS; keep only below-the-fold widget, cookie-banner, popup, animation and feed styles here. Loading above-the-fold CSS asynchronously causes a flash of unstyled content and can shift the Largest Contentful Paint element.

## 11. WP-CLI reference

```bash
wp rlcp status            # configuration, queue depth, feature flags, last purge result
wp rlcp test              # validate credentials without purging
wp rlcp purge             # purge now, print the UAPI response
wp rlcp enable            # switch NGINX caching on for the account
wp rlcp disable           # switch NGINX caching off for the account
wp rlcp queue             # list queued events (trigger, reason, user, request URI)
wp rlcp reset_queue       # unschedule cron and drop the pending queue
wp rlcp reset_config      # reset the account's NGINX caching configuration
```

`status` prints the state of each front-end feature:

```
Cache headers: enabled (production only)
Script defer: enabled
Script delay: enabled
Delay interaction only: yes
Delay inline snippets: enabled
Async CSS: enabled
```

Useful for deploys:

```bash
# After a release, flush and confirm.
wp rlcp purge && wp rlcp status
```

`purge` exits non-zero when the request fails, so it is safe in a CI script with `set -e`.

## 12. Keeping credentials safe

The plugin supports three levels, best first.

**1 — Token in `wp-config.php` (recommended).** The token never touches the database, so dumps, backups and staging clones cannot leak it:

```php
define( 'RLCP_API_TOKEN', 'your-token-here' );
```

The settings screen then shows the token as *provided by wp-config.php* and hides the field.

**2 — Encrypted in the database.** Set a dedicated key:

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

```php
define( 'RLCP_KEY', 'the-base64-value' );
```

Without that constant the plugin generates `.rlcp-cache-key` **next to** the document root (not inside it), so a web-root file read or a database export never includes it. If that location is inside the document root (for example a WordPress install in a subdirectory of the public root), the plugin refuses to create or read the key file and falls back to `RLCP_KEY` or the key derived from the WordPress salts. New key files are created owner-only (`0600`) and symlinks are rejected. Encryption uses libsodium secretbox, falling back to AES-256-GCM.

**3 — No key available.** The plugin refuses to save a new credential in plain text: it keeps the previous value and shows an error asking you to define `RLCP_KEY` or make the account home directory writable. During migration, legacy `.cpanel-nginx-cache-key` / `.wc-cache-key` files and the legacy `CPANEL_NGINX_CACHE_*` / `WC_CPANEL_*` constant names are read only to decrypt old values; valid ciphertexts are re-encrypted in the new `rlcpenc` format.

Notes:

- WordPress runs the same PHP that would decrypt the secret, so encryption protects database dumps and clones — not a compromised server.
- Rotating the WordPress salts makes values encrypted with the derived key unreadable; the screen reports *"cannot decrypt"* and asks you to re-enter the credential.

### Import and export settings

**RL Cache → Import / Export** downloads a JSON backup of the plugin settings and restores it on the same or another site.

- **Export** includes the cPanel URL and username, authentication method, SSL and HTTP options, automatic purge settings, cache header options, exclusions, script/CSS lists and trigger selection. Passwords, API tokens and stored credentials are never included. Treat the exported file as private because it contains the cPanel URL and username.
- **Import** accepts only JSON files in the `rlcp-settings` format (maximum 256 KB). Values are type-checked, whitelisted to known non-sensitive settings and sanitized with the same rules as the Settings form before anything is saved.
- **Credentials are never imported.** Any password, token or secret-like fields in an uploaded file are ignored. Your existing stored credential is preserved byte for byte and never overwritten by an import.
- Status, history, cached state, locks and queued events are not part of the export or import.
- Export a backup before importing because a successful import replaces the current settings.

## 13. Environments and staging

**The plugin will not purge unless the site is production.** That is deliberate: cPanel accounts commonly serve both staging and live from one account, and therefore one NGINX cache. The front-end cache header policy is production-only for the same reason.

A site counts as production only when **all** of these hold:

1. `wp_get_environment_type()` is `production` (or the function is unavailable),
2. `WP_ENV` is undefined or `production`,
3. the hostname does not match `staging`, `stage`, `dev`, `test`, `local`, `localhost` or `sandbox`.

Typical results:

| Site | Purges? |
|---|---|
| `https://example.com` | yes |
| `https://staging.example.com` | no |
| `https://example.test` | no |
| `http://example.local` | no |

If a staging site genuinely has its own cache and you want it to purge, opt in explicitly:

```php
add_filter( 'rlcp_allow_non_production', '__return_true' );
```

or force the detection itself:

```php
add_filter( 'rlcp_is_production_environment', '__return_true' );
```

Script defer, Delay scripts and Async CSS are not production-gated: they can be tested on staging too. Because staging and production often share settings, only enable Delay Inline Snippets or Async CSS on a site whose HTML you control.

## 14. Health checks

**RL Cache → Overview** shows the diagnostics table:

- **Environment** — production or not (and therefore whether purging and cache headers are allowed)
- **NGINX caching** — on, off or unknown
- **Credentials** — configured or incomplete
- **Token storage** — constant, encrypted, plain text, or unreadable
- **Authentication** — API token or password
- **Automatic purge** — on/off
- **Cache headers** — Managed / Production only / Off
- **Script defer** — on/off
- **Script delay** — Off, `On (interaction or +2.5 s)` or `On (interaction only)`
- **Inline snippets** — Delayed / Untouched
- **Async CSS** — on/off
- **Queue delay**, **Queued events**, **Next run** — queue health
- **Last purge** — when, by whom, and the UAPI response

Treat these as alarms:

| Symptom | Meaning |
|---|---|
| Queue grows, *Next run: none* | WP-Cron is not running. See §15. |
| *Not production* but you expected purges | Hostname or `wp_get_environment_type()` looks like staging. |
| *Secret: cannot decrypt* | The encryption key changed. Re-enter the credential. |
| Cache headers shows *Production only* | The site is not treated as production; nothing is cached by the plugin. |

## 15. Troubleshooting

**The page still shows old content after a purge.**
The cPanel cache was flushed, but something else is caching: a CDN, a page cache plugin, or the browser. Purge those too. A hard reload (`Cmd/Ctrl + Shift + R`) rules out the browser.

**HTML is not being cached by NGINX.**
Check `.htaccess` for `Cache-Control: no-store` on `\.(php|html?)$` or `ExpiresByType text/html "access plus 0 seconds"` and remove it. Confirm the site counts as production and **Manage Cache Headers** is on. A cached HTML request typically answers in tens of milliseconds; a cache miss takes as long as PHP needs to render the page.

**Nothing is written to the queue at all.**
Automatic purge is off, no triggers are ticked, or the site is not considered production (§13). Check `wp rlcp status`.

**`DISABLE_WP_CRON` is set to `true`.**
The plugin's queue is drained by WP-Cron. If you disabled it, add a real cron job:

```bash
*/5 * * * * cd /path/to/wp && wp cron event run --due-now >/dev/null 2>&1
```

**Purges fire far too often.**
Untick broad triggers such as *Settings changes* — WordPress touches options constantly (transients, counters). Start with content-only triggers.

**`Test connection` fails but the credentials are obviously right.**
Port 2083 is often blocked outbound from shared hosting. Ask the host to allow it, or run the test from the server: `wp rlcp test`.

**A deferred script breaks the page.**
Remove its handle from the defer list. Scripts that inline code expects to run immediately must stay parser-blocking, even if no error is logged.

**Delayed scripts never load.**
Check that **Delay Scripts** is on and the handle or URL fragment matches. With **Delay Until Interaction Only** enabled the scripts load only after a key, mouse, touch or scroll event — that is expected. Delayed scripts are restored only once per page view; navigate to another page to retest.

**Google Tag Manager / Google Sign-In still load during a lab audit.**
Check **Delay Inline Snippets** is on (it requires Delay Scripts) and that the page is served through the WordPress template (admin, AJAX, REST and feeds are never buffered). Cached HTML already stored by NGINX keeps the old markup until the next purge. Chrome DevTools → Elements should show `<script type="text/plain" data-rlcp-delay="1" …>` placeholders.

**Analytics stops seeing visits.**
Delayed scripts load only after an interaction when *Delay Until Interaction Only* is on. Turn it off to restore the 2.5 s fallback, or remove the handle from the delay list.

**A page flashes unstyled after enabling Async CSS.**
The stylesheet is needed for the first paint. Remove it from the Async CSS list; only below-the-fold styles should be asynchronous.

**An update never appears in Plugins.**
Updates come from WordPress.org. Check **Dashboard → Updates → Check again**; if WordPress.org is unreachable, WordPress shows its normal update error. This plugin does not call GitHub or RosendoLabs for updates.

## 16. Filters

| Filter | Arguments | Default | Purpose |
|---|---|---|---|
| `rlcp_is_production_environment` | `bool` | auto-detected | Override the production check |
| `rlcp_allow_non_production` | `bool` | `false` | Permit purging outside production |
| `rlcp_key_file` | `string` | `dirname(ABSPATH)/.rlcp-cache-key` | Location of the auto-generated key. Paths inside a document root or symlinks are rejected. |
| `rlcp_spawn_cron` | `bool` | `true` | Stop the plugin spawning its own cron run |
| `rlcp_debug_log` | `bool` | `WP_DEBUG` | Log diagnostics when WP_DEBUG is off (`true`) or silence them (`false`) |
| `rlcp_manage_headers` | `bool, RLCP_Headers $headers` | production | Force or disable front-end cache headers |
| `rlcp_allow_insecure_http` | `bool, RLCP_Settings $settings` | `false` | Allow a plain `http://` cPanel URL |
| `rlcp_excluded_paths` | `string[], RLCP_Headers $headers` | empty | Paths that must never be cached |
| `rlcp_excluded_page_ids` | `int[], RLCP_Headers $headers` | empty | Page IDs that must never be cached |
| `rlcp_should_never_cache` | `bool, RLCP_Headers $headers` | `false` | Force a request to receive `no-store` |
| `rlcp_allowed_query_args` | `string[]` | analytics params | Query arguments allowed to stay cacheable |
| `rlcp_bypass_cookie_prefixes` | `string[]` | auth/session cookies | Cookie prefixes that bypass caching |
| `rlcp_defer_protected_handles` | `string[]` | `jquery`, `jquery-core`, `jquery-migrate` | Handles that are never deferred |
| `rlcp_should_defer_script` | `bool, string $handle, string $src, RLCP_Scripts $scripts` | computed | Override whether a script is deferred |
| `rlcp_delay_protected_handles` | `string[]` | `jquery`, `jquery-core`, `jquery-migrate` | Handles that are never delayed |
| `rlcp_should_delay_script` | `bool, string $handle, string $src, RLCP_Scripts $scripts` | computed | Override whether a script is delayed |
| `rlcp_delay_inline_fragments` | `string[], RLCP_Scripts $scripts` | GTM inline loader + Google Sign-In | URL fragments of inline/external snippets rewritten in the buffered HTML |
| `rlcp_async_protected_style_handles` | `string[]` | empty | Style handles that must stay render-blocking |
| `rlcp_should_async_style` | `bool, string $handle, string $href, string $media` | computed | Override whether a stylesheet loads asynchronously |

```php
// Keep the key outside the account home entirely.
add_filter( 'rlcp_key_file', function () {
    return '/etc/rlcp-cache/.key';
} );
```

## 17. Uninstall

- **Deactivate** — cancels scheduled events and clears the queue. **Settings are kept**, so reactivating restores your configuration.
- **Delete** — removes only this plugin's `rlcp_*` options, transients and scheduled events. Legacy plugin options are left for the old plugin's own uninstaller.

The generated key file (`.rlcp-cache-key`) sits outside the plugin folder and is not deleted automatically; remove it manually if you are decommissioning the site.
