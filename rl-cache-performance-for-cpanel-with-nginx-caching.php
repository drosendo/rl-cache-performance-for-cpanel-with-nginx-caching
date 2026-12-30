<?php
/**
 * Plugin Name:       RL Cache Performance for cPanel with NGINX Caching
 * Plugin URI:        https://rosendolabs.com
 * Description:       Purge the cPanel NGINX cache from WordPress, WP-CLI and automatic triggers, manage front-end cache headers, and opt in to script defer, delay scripts and async CSS.
 * Version:           1.0.2
 * Requires at least: 5.7
 * Requires PHP:      7.4
 * Author:            David Rosendo
 * Author URI:        https://www.rosendo.pt
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rl-cache-performance-for-cpanel-with-nginx-caching
 * Domain Path:       /languages
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RLCP_VERSION', '1.0.2' );
define( 'RLCP_FILE', __FILE__ );
define( 'RLCP_DIR', plugin_dir_path( __FILE__ ) );
define( 'RLCP_URL', plugin_dir_url( __FILE__ ) );
define( 'RLCP_BASENAME', plugin_basename( __FILE__ ) );

require_once RLCP_DIR . 'includes/functions.php';

/**
 * Load bundled translations.
 *
 * Runs on init priority 1 rather than plugins_loaded so WordPress 6.7+ does not
 * flag an early textdomain load. The admin UI is built later on admin_menu.
 */
add_action(
	'init',
	function () {
	// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Loads the bundled translations in /languages for non-WordPress.org installs too.
		load_plugin_textdomain(
			'rl-cache-performance-for-cpanel-with-nginx-caching',
			false,
			dirname( RLCP_BASENAME ) . '/languages'
		);
	},
	1
);

/**
 * Migrate settings from the legacy cPanel NGINX Cache Manager plugin.
 *
 * The migration is non-destructive: legacy options stay in place so the old
 * plugin keeps working while it is active. The new plugin's runtime hooks are
 * not registered until the old plugin is deactivated.
 *
 * @return void
 */
function rlcp_activate() {
	require_once RLCP_DIR . 'includes/cache/class-rlcp-crypto.php';
	require_once RLCP_DIR . 'includes/cache/class-rlcp-settings.php';
	require_once RLCP_DIR . 'includes/cache/class-rlcp-triggers.php';
	require_once RLCP_DIR . 'includes/cache/class-rlcp-migrator.php';

	$migrator = new RLCP_Migrator();
	$migrator->maybe_migrate( true );
}
register_activation_hook( __FILE__, 'rlcp_activate' );

/**
 * Remove scheduled work when the plugin is deactivated.
 *
 * Saved settings are kept so re-activating restores the previous state.
 *
 * @return void
 */
function rlcp_deactivate() {
	wp_clear_scheduled_hook( 'rlcp_background_purge' );
	delete_transient( 'rlcp_purge_lock' );
	delete_transient( 'rlcp_pending_contexts' );
}
register_deactivation_hook( __FILE__, 'rlcp_deactivate' );

/**
 * Boot the manager once, on plugins_loaded so every plugin and theme is known.
 *
 * The manager itself is safe to run in any environment: the purger checks
 * rlcp_is_production_environment() before it touches the cache, so staging
 * and local sites can hold settings without flushing live pages.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'RLCP_Manager' ) ) {
			require_once RLCP_DIR . 'includes/class-rlcp-manager.php';
		}

		if ( class_exists( 'RLCP_Manager' ) ) {
			new RLCP_Manager();
		}
	},
	5
);
