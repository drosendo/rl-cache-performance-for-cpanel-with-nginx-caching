# Installation — RL Cache Performance

This plugin adds a **RL Cache** menu item to the WordPress admin sidebar.

## Requirements

- WordPress 5.7 or later and PHP 7.4 or later.
- **Cache purges and NGINX controls:** a cPanel account with NGINX caching enabled (the `NginxCaching` UAPI module / ea-nginx) and API access.
- **Script defer, Delay scripts and Async CSS:** no extra requirements — these are WordPress output filters and work on any WordPress host, with or without cPanel or NGINX.
- **Front-end cache headers:** a shared cache (cPanel NGINX, a CDN or another reverse proxy) that reads the headers. Leave this feature off when there is no shared cache.

## Install

1. Download `rl-cache-performance-for-cpanel-with-nginx-caching-<version>.zip`.
2. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip file, click **Install Now**, then **Activate**.
3. The plugin appears in the admin sidebar as **RL Cache**.

The zip unpacks to a single `rl-cache-performance-for-cpanel-with-nginx-caching/` folder. If you upload files manually, keep the plugin file at `wp-content/plugins/rl-cache-performance-for-cpanel-with-nginx-caching/rl-cache-performance-for-cpanel-with-nginx-caching.php`.

## Configure cache purges

1. In cPanel, open **Security → Manage API Tokens** and create a token with the **Nginx Caching** feature. Copy the token.
2. In WordPress, open **RL Cache → Settings → API & Credentials**.
3. Enter the cPanel URL (for example `https://server.example.com:2083`), the cPanel account username, and the API token. Save the settings.
4. Open **RL Cache → Connection** and click **Test connection**. The test checks reachability, credentials and the `NginxCaching` module without purging anything.
5. In **Settings → Automatic Purge**, choose the events that should queue a purge automatically.
6. Use **Clear cache now** in the header, or run `wp rlcp purge`, to flush the cache immediately.

## Optional front-end features

These settings are independent of the cache-purge setup and work on any host:

- **Script defer** — adds `defer` to selected front-end scripts.
- **Delay scripts** — loads selected scripts after the first user interaction (or after 2.5 s if the interaction-only option is off). Optional **Delay Inline Snippets** handles known third-party inline snippets.
- **Async CSS** — loads selected non-critical stylesheets without blocking the first paint.
- **Cache headers** — only useful when a shared cache reads the cache headers. Leave it off otherwise.

Configure them in **RL Cache → Settings → Scripts**, **Async CSS** and **Cache Headers**.

## Security notes

- SSL certificate verification is enabled by default. Plain HTTP is refused unless you explicitly allow it in the settings.
- API token authentication is the default. To keep the token out of the database, define `RLCP_API_TOKEN` in `wp-config.php`.
- Saved credentials are encrypted when a key is available (a generated key file outside the document root, or `RLCP_KEY` in `wp-config.php`). A credential is never saved in plain text. The generated key file is only used when its path is outside the document root and is not a symlink.
- Automatic purges and manual purges are refused outside the production environment, so a staging site on the same cPanel account cannot flush the live cache.
- Deactivating the plugin keeps your settings; deleting it removes its options and scheduled events.

## More information

- WordPress admin: **RL Cache → Overview** summarises the current environment, credentials, cache state and recent purge attempts.
- WP-CLI: `wp rlcp status`, `test`, `purge`, `enable`, `disable`, `queue`, `reset_queue`, `reset_config`.

License: GPL-2.0-or-later. See `LICENSE`.
