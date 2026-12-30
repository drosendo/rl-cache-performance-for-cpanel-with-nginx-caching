<?php
/**
 * Uninstall: remove only options, transients and scheduled events created by
 * this plugin (rlcp_*). Legacy plugin options are left for the old plugin's
 * own uninstaller.
 *
 * @package RLCP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'rlcp_uninstall_site' ) ) {
	/**
	 * Remove this plugin's data from the current site.
	 *
	 * @return void
	 */
	function rlcp_uninstall_site() {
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
		);

		foreach ( $options as $option ) {
			delete_option( $option );
		}

		delete_transient( 'rlcp_purge_lock' );
		delete_transient( 'rlcp_pending_contexts' );
		delete_transient( 'rlcp_missing_creds_notice' );

		wp_clear_scheduled_hook( 'rlcp_background_purge' );
	}
}

rlcp_uninstall_site();

if ( is_multisite() ) {
	$rlcp_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( (array) $rlcp_sites as $rlcp_site_id ) {
		switch_to_blog( (int) $rlcp_site_id );
		rlcp_uninstall_site();
		restore_current_blog();
	}
}
