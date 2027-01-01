<?php

/**
 * Plugin Name:       RL Cache Performance for cPanel with NGINX Caching
 * Plugin URI:        https://rosendolabs.com
 * Description:       Purge the cPanel NGINX cache from WordPress, WP-CLI and automatic triggers, manage front-end cache headers, and opt in to script defer, delay scripts and async CSS.
 * Version:           1.1.2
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
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
if ( function_exists( 'rcpfcwnc_fs' ) ) {
    rcpfcwnc_fs()->set_basename( false, __FILE__ );
    return;
}
if ( !function_exists( 'rcpfcwnc_fs' ) ) {
    /**
     * Freemius SDK bootstrap.
     *
     * @return Freemius
     */
    function rcpfcwnc_fs() {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Freemius requires this exact bootstrap function name.
        global $rcpfcwnc_fs;
        if ( !isset( $rcpfcwnc_fs ) ) {
            require_once __DIR__ . '/vendor/freemius/start.php';
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Freemius stores its instance in this global.
            $rcpfcwnc_fs = fs_dynamic_init( array(
                'id'               => 21527,
                'slug'             => 'rl-cache-performance-for-cpanel-with-nginx-caching',
                'premium_slug'     => 'rl-cache-performance-for-cpanel-with-nginx-caching-premium',
                'type'             => 'plugin',
                'public_key'       => 'pk_474be5e1b74801c8f0ac6992dbf1e',
                'is_premium'       => false,
                'premium_suffix'   => 'Premium',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'menu'             => array(
                    'slug'    => 'rl-cache-performance-for-cpanel-with-nginx-caching',
                    'support' => false,
                    'network' => true,
                ),
                'is_live'          => true,
            ) );
        }
        return $rcpfcwnc_fs;
    }

    // Init Freemius.
    rcpfcwnc_fs();
    /**
     * Hide promotional and opt-in reminder notices from Freemius.
     *
     * The opt-in screen is still offered once after activation and can be
     * skipped; the plugin does not add global nag notices.
     *
     * @param bool  $show Whether to show the notice.
     * @param array $msg  Notice data.
     * @return bool
     */
    function rlcp_fs_filter_admin_notices(  $show, $msg  ) {
        if ( !is_array( $msg ) ) {
            return $show;
        }
        $id = ( isset( $msg['id'] ) ? sanitize_key( (string) $msg['id'] ) : '' );
        $type = ( isset( $msg['type'] ) ? sanitize_key( (string) $msg['type'] ) : '' );
        if ( in_array( $id, array(
            'connect_account',
            'trial_promotion',
            'promotion',
            'affiliate_program'
        ), true ) || 'promotion' === $type ) {
            return false;
        }
        return $show;
    }

    rcpfcwnc_fs()->add_filter(
        'show_admin_notice',
        'rlcp_fs_filter_admin_notices',
        10,
        2
    );
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Freemius requires this exact action name.
    do_action( 'rcpfcwnc_fs_loaded' );
}
define( 'RLCP_VERSION', '1.1.2' );
define( 'RLCP_FILE', __FILE__ );
define( 'RLCP_DIR', plugin_dir_path( __FILE__ ) );
define( 'RLCP_URL', plugin_dir_url( __FILE__ ) );
define( 'RLCP_BASENAME', plugin_basename( __FILE__ ) );
require_once RLCP_DIR . 'includes/functions.php';
require_once RLCP_DIR . 'includes/class-rlcp-uninstaller.php';
// Uninstall cleanup runs through Freemius so the uninstall event is tracked; the package must not ship uninstall.php.
rcpfcwnc_fs()->add_action( 'after_uninstall', array('RLCP_Uninstaller', 'run') );
/**
 * Load bundled translations.
 *
 * Runs on init priority 1 rather than plugins_loaded so WordPress 6.7+ does not
 * flag an early textdomain load. The admin UI is built later on admin_menu.
 */
add_action( 'init', function () {
    // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Loads the bundled translations in /languages for non-WordPress.org installs too.
    load_plugin_textdomain( 'rl-cache-performance-for-cpanel-with-nginx-caching', false, dirname( RLCP_BASENAME ) . '/languages' );
}, 1 );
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
    if ( !class_exists( 'RLCP_Cache_Mode' ) ) {
        require_once RLCP_DIR . 'includes/cache/class-rlcp-cache-mode.php';
    }
    if ( !class_exists( 'RLCP_Disk_Cache' ) ) {
        require_once RLCP_DIR . 'includes/cache/class-rlcp-disk-cache.php';
    }
    if ( class_exists( 'RLCP_Disk_Cache' ) ) {
        RLCP_Disk_Cache::cleanup_on_deactivate();
    }
    wp_clear_scheduled_hook( 'rlcp_background_purge' );
    wp_clear_scheduled_hook( 'rlcp_preload_schedule' );
    wp_clear_scheduled_hook( 'rlcp_preload_process' );
    wp_clear_scheduled_hook( 'rlcp_lcp_refresh' );
    delete_transient( 'rlcp_purge_lock' );
    delete_transient( 'rlcp_pending_contexts' );
    delete_transient( 'rlcp_preload_lock' );
    delete_option( 'rlcp_preload_queue' );
    if ( function_exists( 'as_unschedule_all_actions' ) ) {
        as_unschedule_all_actions( 'rlcp_preload_process' );
        as_unschedule_all_actions( 'rlcp_lcp_refresh' );
    }
}

register_deactivation_hook( __FILE__, 'rlcp_deactivate' );
/**
 * Boot the manager once, on plugins_loaded so every plugin and theme is known.
 *
 * The manager itself is safe to run in any environment: the purger checks
 * rlcp_is_production_environment() before it touches the cache, so staging
 * and local sites can hold settings without flushing live pages.
 */
add_action( 'plugins_loaded', function () {
    if ( !class_exists( 'RLCP_Manager' ) ) {
        require_once RLCP_DIR . 'includes/class-rlcp-manager.php';
    }
    if ( class_exists( 'RLCP_Manager' ) ) {
        new RLCP_Manager();
    }
}, 5 );