<?php
/**
 * Uninstall cleanup for this plugin's own data.
 *
 * Runs from the Freemius "after_uninstall" action. Freemius tracks the
 * uninstall event and rejects a package that ships an uninstall.php file, so
 * the cleanup is hooked instead of living in a separate uninstaller script.
 * Legacy cPanel NGINX Cache Manager options are left for the old plugin's own
 * uninstaller.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Uninstaller' ) ) {

	/**
	 * Removes this plugin's options, transients, scheduled events and Disk Cache files.
	 */
	final class RLCP_Uninstaller {

		/**
		 * Run the cleanup for the current site and, on multisite, every site.
		 *
		 * @return void
		 */
		public static function run() {
			self::uninstall_site();

			if ( is_multisite() ) {
				$sites = get_sites(
					array(
						'fields' => 'ids',
						'number' => 0,
					)
				);

				foreach ( (array) $sites as $site_id ) {
					switch_to_blog( (int) $site_id );
					self::uninstall_site();
					restore_current_blog();
				}
			}
		}

		/**
		 * Remove this plugin's data from the current site.
		 *
		 * @return void
		 */
		private static function uninstall_site() {
			$plugin_dir = defined( 'RLCP_DIR' ) ? RLCP_DIR : dirname( __DIR__ ) . '/';

			if ( ! class_exists( 'RLCP_Cache_Mode' ) && is_readable( $plugin_dir . 'includes/cache/class-rlcp-cache-mode.php' ) ) {
				require_once $plugin_dir . 'includes/cache/class-rlcp-cache-mode.php';
			}

			if ( ! class_exists( 'RLCP_Disk_Cache' ) && is_readable( $plugin_dir . 'includes/cache/class-rlcp-disk-cache.php' ) ) {
				require_once $plugin_dir . 'includes/cache/class-rlcp-disk-cache.php';
			}

			if ( class_exists( 'RLCP_Disk_Cache' ) ) {
				RLCP_Disk_Cache::cleanup_on_uninstall();
			}

			$options = array(
				'rlcp_settings',
				'rlcp_last_status',
				'rlcp_history',
				'rlcp_last_test',
				'rlcp_state',
				'rlcp_db_version',
				'rlcp_migrated_from_legacy',
				'rlcp_legacy_migration_pending',
				'rlcp_legacy_secret_warning',
				'rlcp_recommended_scan',
				'rlcp_recommended_urls',
				'rlcp_recommended_exclusions',
				'rlcp_recommended_snapshots',
				'rlcp_recommended_activity',
				'rlcp_recommended_metrics',
				'rlcp_pagespeed_api_key',
				'rlcp_preload_settings',
				'rlcp_preload_queue',
				'rlcp_preload_last_run',
				'rlcp_preload_results',
				'rlcp_lcp_settings',
				'rlcp_lcp_data',
				'rlcp_disk_cache',
				'rlcp_disk_cache_runtime',
				'rlcp_disk_cache_last_test',
				'rlcp_disk_cache_last_purge',
				'rlcp_cache_mode',
				'rlcp_premium_profile',
				'rlcp_premium_profile_reverted',
			);

			foreach ( $options as $option ) {
				delete_option( $option );
			}

			delete_transient( 'rlcp_purge_lock' );
			delete_transient( 'rlcp_pending_contexts' );
			delete_transient( 'rlcp_missing_creds_notice' );
			delete_transient( 'rlcp_preload_lock' );

			global $wpdb;

			foreach ( array( '_transient_rlcp_lcp_rate_', '_transient_timeout_rlcp_lcp_rate_' ) as $rlcp_rate_prefix ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of the plugin's own uninstall data.
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
						$wpdb->esc_like( $rlcp_rate_prefix ) . '%'
					)
				);
			}

			// Remove the generated encryption key outside the document root, only
			// when its resolved path is exactly the expected hidden key file.
			$rlcp_abspath = realpath( ABSPATH );

			if ( false !== $rlcp_abspath ) {
				$rlcp_key_file = dirname( $rlcp_abspath ) . '/.rlcp-cache-key';
				$rlcp_key_real = realpath( $rlcp_key_file );

				if (
					false !== $rlcp_key_real
					&& $rlcp_key_real === $rlcp_key_file
					&& '.rlcp-cache-key' === basename( $rlcp_key_real )
					&& ! is_link( $rlcp_key_file )
					&& is_file( $rlcp_key_real )
				) {
					@unlink( $rlcp_key_real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the plugin's own generated key file after path validation.
				}
			}

			$users = get_users(
				array(
					'fields' => 'ID',
					'number' => -1,
				)
			);

			foreach ( (array) $users as $user_id ) {
				delete_transient( 'rlcp_flash_' . (int) $user_id );
				delete_transient( 'rlcp_ai_preview_' . (int) $user_id );
				delete_transient( 'rlcp_ai_result_' . (int) $user_id );
				delete_transient( 'rlcp_ai_suggestions_' . (int) $user_id );
				delete_transient( 'rlcp_ai_optimisations_' . (int) $user_id );
				delete_transient( 'rlcp_recommended_flash_' . (int) $user_id );
				delete_transient( 'rlcp_preload_notice_' . (int) $user_id );
				delete_transient( 'rlcp_lcp_notice_' . (int) $user_id );
			}

			wp_clear_scheduled_hook( 'rlcp_background_purge' );
			wp_clear_scheduled_hook( 'rlcp_preload_schedule' );
			wp_clear_scheduled_hook( 'rlcp_preload_process' );
			wp_clear_scheduled_hook( 'rlcp_lcp_refresh' );

			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( 'rlcp_preload_process', array(), 'rlcp' );
				as_unschedule_all_actions( 'rlcp_lcp_refresh' );
			}
		}
	}
}
