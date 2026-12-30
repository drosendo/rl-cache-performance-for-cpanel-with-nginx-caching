<?php
/**
 * Environment and compatibility helpers shared by the plugin.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'rlcp_is_production_environment' ) ) {
	/**
	 * Whether the current install is the live production site.
	 *
	 * Guards the one destructive operation this plugin performs: purging the
	 * cPanel NGINX cache. Staging and production usually share a cPanel account,
	 * so an unguarded purge from staging would flush live pages.
	 *
	 * A site counts as production only when all of these hold:
	 *  - wp_get_environment_type() is 'production' (when available)
	 *  - WP_ENV is unset or 'production'
	 *  - the home host does not look like staging/dev/test/local
	 *
	 * @return bool
	 */
	function rlcp_is_production_environment() {
		$is_production = true;

		if ( function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type() ) {
			$is_production = false;
		}

		if ( defined( 'WP_ENV' ) && 'production' !== WP_ENV ) {
			$is_production = false;
		}

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $host || preg_match( '/(^|\.)(staging|stage|dev|test|local|localhost|sandbox)(\.|$)/', $host ) ) {
			$is_production = false;
		}

		/**
		 * Filter whether this install is treated as production.
		 *
		 * @param bool $is_production Detected value.
		 */
		return (bool) apply_filters( 'rlcp_is_production_environment', $is_production );
	}
}

if ( ! function_exists( 'rlcp_log' ) ) {
	/**
	 * Write a diagnostic line to the PHP error log, but only when debugging.
	 *
	 * Every attempt is already stored in the plugin's status history and shown on
	 * the settings screen, so this is a developer channel. Writing unconditionally
	 * floods wp-content/debug.log on any install that leaves WP_DEBUG_LOG enabled.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	function rlcp_log( $message ) {
		$enabled = defined( 'WP_DEBUG' ) && WP_DEBUG;

		/**
		 * Filter whether a diagnostic line is written to the PHP error log.
		 *
		 * @param bool   $enabled Whether to log. Defaults to WP_DEBUG being on.
		 * @param string $message Message to log.
		 */
		$enabled = (bool) apply_filters( 'rlcp_debug_log', $enabled, $message );

		if ( $enabled ) {
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}

if ( ! function_exists( 'rlcp_is_legacy_plugin_active' ) ) {
	/**
	 * Whether the old cPanel NGINX Cache Manager plugin is active.
	 *
	 * @return bool
	 */
	function rlcp_is_legacy_plugin_active() {
		$legacy = 'cpanel-nginx-cache/cpanel-nginx-cache.php';
		$active = in_array( $legacy, (array) get_option( 'active_plugins', array() ), true );

		if ( ! $active && is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			$active  = is_array( $network ) && isset( $network[ $legacy ] );
		}

		if ( $active ) {
			return true;
		}

		return defined( 'CPANEL_NGINX_CACHE_VERSION' ) || class_exists( 'Cpanel_Nginx_Cache_Manager' );
	}
}

if ( ! function_exists( 'rlcp_render_legacy_plugin_notice' ) ) {
	/**
	 * Ask administrators to deactivate the old plugin before using this one.
	 *
	 * @return void
	 */
	function rlcp_render_legacy_plugin_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! rlcp_is_legacy_plugin_active() ) {
			return;
		}

		$plugins_url = admin_url( 'plugins.php' );

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'RL Cache Performance:', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
			esc_html__( 'the old cPanel NGINX Cache Manager plugin is still active. Deactivate it so the two plugins do not queue duplicate cache purges. Your settings have been copied; nothing is removed from the old plugin.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
			esc_url( $plugins_url ),
			esc_html__( 'Open Plugins', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
		);
	}
}
add_action( 'admin_notices', 'rlcp_render_legacy_plugin_notice' );
