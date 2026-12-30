<?php
/**
 * One-time migration from the legacy cPanel NGINX Cache Manager plugin.
 *
 * Legacy options are copied, never deleted, so the old plugin keeps working
 * while it is active. Encrypted credentials are decrypted with the legacy key
 * format and re-encrypted with the new format; plaintext credentials are never
 * written to the new option.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Migrator' ) ) {

	/**
	 * Copies legacy plugin settings, state and queued purges to the new options.
	 */
	final class RLCP_Migrator {

		const DB_VERSION_OPTION = 'rlcp_db_version';
		const DB_VERSION        = '1';
		const MIGRATED_OPTION   = 'rlcp_migrated_from_legacy';
		const PENDING_OPTION    = 'rlcp_legacy_migration_pending';
		const SECRET_WARNING    = 'rlcp_legacy_secret_warning';

		/** Old settings option names, newest first. */
		const LEGACY_SETTINGS = array(
			'cpanel_nginx_cache_settings',
			'cpan_nginx_settings',
			'wc_cache_settings',
			'cpanel_cache_settings',
		);

		/** Old prefixes used for status options and transients. */
		const LEGACY_PREFIXES = array(
			'cpanel_nginx_cache_',
			'wc_cache_',
			'cpanel_cache_',
		);

		/**
		 * Run pending migration work.
		 *
		 * Called from the activation hook, on plugins_loaded for a normal boot
		 * and on admin_init while the old plugin is still active.
		 *
		 * @return void
		 */
		public function maybe_migrate() {
			$legacy_active = function_exists( 'rlcp_is_legacy_plugin_active' ) && rlcp_is_legacy_plugin_active();
			$migrated      = (int) get_option( self::MIGRATED_OPTION, 0 );
			$pending       = (bool) get_option( self::PENDING_OPTION, false );

			if ( $migrated && ( ! $pending || $legacy_active ) ) {
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
				return;
			}

			if ( ! $this->has_legacy_data() ) {
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
				return;
			}

			$this->copy_legacy_settings();
			$this->copy_legacy_state();
			$this->copy_legacy_transients();

			if ( $legacy_active ) {
				// Keep the old plugin's cron untouched while it is active so
				// no purge runs twice. Finish after it has been deactivated.
				update_option( self::PENDING_OPTION, 1, false );
				update_option( self::MIGRATED_OPTION, time(), false );
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
				return;
			}

			$this->migrate_crons();
			delete_option( self::PENDING_OPTION );
			update_option( self::MIGRATED_OPTION, time(), false );
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		}

		/**
		 * Whether any legacy option, state or transient exists.
		 *
		 * @return bool
		 */
		private function has_legacy_data() {
			if ( null !== $this->legacy_settings() ) {
				return true;
			}

			foreach ( $this->legacy_state_map() as $old_name => $new_name ) {
				$value = get_option( $old_name, null );
				if ( null !== $value && false !== $value ) {
					return true;
				}
			}

			foreach ( $this->legacy_transient_names() as $old => $new ) {
				if ( false !== get_transient( $old ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * First non-empty legacy settings array.
		 *
		 * @return array|null
		 */
		private function legacy_settings() {
			foreach ( self::LEGACY_SETTINGS as $name ) {
				$value = get_option( $name, null );
				if ( is_array( $value ) && ! empty( $value ) ) {
					return $value;
				}
			}

			return null;
		}

		/**
		 * Map legacy settings keys to the new prefixed keys.
		 *
		 * @return array
		 */
		private function settings_key_map() {
			return array(
				'cpanel_url'                     => 'rlcp_cpanel_url',
				'cpanel_username'                => 'rlcp_cpanel_username',
				'cpanel_password'                => 'rlcp_cpanel_password',
				'cpanel_auth_method'             => 'rlcp_cpanel_auth_method',
				'cpanel_verify_ssl'              => 'rlcp_cpanel_verify_ssl',
				'cpanel_allow_http'              => 'rlcp_cpanel_allow_http',
				'cpanel_auto_clear'              => 'rlcp_cpanel_auto_clear',
				'purge_events'                   => 'rlcp_purge_events',
				'queue_delay'                    => 'rlcp_queue_delay',
				'cache_headers_enabled'          => 'rlcp_cache_headers_enabled',
				'cache_excluded_paths'           => 'rlcp_excluded_paths',
				'cache_excluded_page_ids'        => 'rlcp_excluded_page_ids',
				'cache_max_age'                  => 'rlcp_cache_max_age',
				'defer_scripts_enabled'          => 'rlcp_defer_scripts_enabled',
				'defer_script_handles'           => 'rlcp_defer_script_handles',
				'defer_script_urls'              => 'rlcp_defer_script_urls',
				'delay_scripts_enabled'          => 'rlcp_delay_scripts_enabled',
				'delay_script_handles'           => 'rlcp_delay_script_handles',
				'delay_script_urls'              => 'rlcp_delay_script_urls',
				'delay_scripts_interaction_only' => 'rlcp_delay_scripts_interaction_only',
				'delay_inline_snippets_enabled'  => 'rlcp_delay_inline_snippets_enabled',
				'async_css_enabled'              => 'rlcp_async_css_enabled',
				'async_style_handles'            => 'rlcp_async_style_handles',
				'async_style_urls'               => 'rlcp_async_style_urls',
			);
		}

		/**
		 * Copy legacy settings into rlcp_settings.
		 *
		 * @return void
		 */
		private function copy_legacy_settings() {
			$legacy = $this->legacy_settings();

			if ( null === $legacy ) {
				return;
			}

			$mapped = array();

			foreach ( $this->settings_key_map() as $old_key => $new_key ) {
				if ( array_key_exists( $old_key, $legacy ) ) {
					$mapped[ $new_key ] = $legacy[ $old_key ];
				}
			}

			if ( ! array_key_exists( 'rlcp_excluded_paths', $mapped ) && array_key_exists( 'cache_never_urls', $legacy ) ) {
				$mapped['rlcp_excluded_paths'] = $legacy['cache_never_urls'];
			}

			if ( ! array_key_exists( 'rlcp_excluded_page_ids', $mapped ) && array_key_exists( 'cache_never_page_ids', $legacy ) ) {
				$mapped['rlcp_excluded_page_ids'] = $legacy['cache_never_page_ids'];
			}

			$mapped['rlcp_cpanel_password'] = $this->migrate_secret(
				isset( $legacy['cpanel_password'] ) ? (string) $legacy['cpanel_password'] : ''
			);

			$current = get_option( RLCP_Settings::OPTION_NAME, array() );
			$current = is_array( $current ) ? $current : array();
			$pending = (bool) get_option( self::PENDING_OPTION, false );

			// New values normally win; when finishing a deferred migration the
			// old plugin was authoritative until it was deactivated.
			$merged = $pending ? array_merge( $current, $mapped ) : array_merge( $mapped, $current );

			if ( array_key_exists( 'rlcp_cpanel_password', $current ) && '' !== (string) $current['rlcp_cpanel_password'] && '' === (string) $merged['rlcp_cpanel_password'] ) {
				$merged['rlcp_cpanel_password'] = $current['rlcp_cpanel_password'];
			}

			update_option( RLCP_Settings::OPTION_NAME, $merged, false );
		}

		/**
		 * Decrypt a legacy credential and re-encrypt it with the new format.
		 *
		 * Never returns plaintext: when encryption is unavailable the value is
		 * left empty and a warning flag is stored for the admin notice.
		 *
		 * @param string $stored Stored legacy secret.
		 * @return string New ciphertext, legacy ciphertext if still unreadable, or ''.
		 */
		private function migrate_secret( $stored ) {
			$stored = trim( (string) $stored );

			if ( '' === $stored ) {
				$legacy_token = $this->legacy_token_constant();

				if ( '' === $legacy_token ) {
					return '';
				}

				$stored = $legacy_token;
			}

			$crypto = new RLCP_Crypto();
			$plain  = $crypto->decrypt( $stored );

			if ( false === $plain ) {
				// Keep an unreadable ciphertext for a key that may be restored later,
				// but make sure it is never plaintext.
				if ( $crypto->is_encrypted( $stored ) ) {
					update_option( self::SECRET_WARNING, 1, false );
					return $stored;
				}

				update_option( self::SECRET_WARNING, 1, false );
				return '';
			}

			if ( '' === $plain ) {
				return '';
			}

			if ( ! $crypto->can_encrypt() ) {
				update_option( self::SECRET_WARNING, 1, false );

				return $crypto->is_encrypted( $stored ) ? $stored : '';
			}

			$encrypted = $crypto->encrypt( $plain );

			if ( false === $encrypted ) {
				update_option( self::SECRET_WARNING, 1, false );

				return $crypto->is_encrypted( $stored ) ? $stored : '';
			}

			return $encrypted;
		}

		/**
		 * Token defined through a legacy wp-config.php constant.
		 *
		 * @return string
		 */
		private function legacy_token_constant() {
			foreach ( array( 'CPANEL_NGINX_CACHE_API_TOKEN', 'WC_CPANEL_API_TOKEN' ) as $name ) {
				if ( defined( $name ) ) {
					$value = trim( (string) constant( $name ) );
					if ( '' !== $value ) {
						return $value;
					}
				}
			}

			return '';
		}

		/**
		 * Legacy status/state option names mapped to the new names.
		 *
		 * @return array
		 */
		private function legacy_state_map() {
			$map = array();

			foreach ( self::LEGACY_PREFIXES as $prefix ) {
				$map[ $prefix . 'last_status' ] = 'rlcp_last_status';
				$map[ $prefix . 'history' ]     = 'rlcp_history';
				$map[ $prefix . 'last_test' ]   = 'rlcp_last_test';
				$map[ $prefix . 'state' ]       = 'rlcp_state';
			}

			return $map;
		}

		/**
		 * Copy legacy status options.
		 *
		 * @return void
		 */
		private function copy_legacy_state() {
			$copied = array();

			foreach ( $this->legacy_state_map() as $old_name => $new_name ) {
				if ( isset( $copied[ $new_name ] ) ) {
					continue;
				}

				$value = get_option( $old_name, null );

				if ( null === $value || false === $value ) {
					continue;
				}

				update_option( $new_name, $value, false );
				$copied[ $new_name ] = true;
			}
		}

		/**
		 * Legacy transient names mapped to new transient names.
		 *
		 * @return array
		 */
		private function legacy_transient_names() {
			$map = array();

			foreach ( self::LEGACY_PREFIXES as $prefix ) {
				$map[ $prefix . 'purge_lock' ]           = 'rlcp_purge_lock';
				$map[ $prefix . 'pending_contexts' ]     = 'rlcp_pending_contexts';
				$map[ $prefix . 'missing_creds_notice' ] = 'rlcp_missing_creds_notice';
			}

			return $map;
		}

		/**
		 * Copy legacy queue, lock and notice transients.
		 *
		 * @return void
		 */
		private function copy_legacy_transients() {
			$copied = array();

			foreach ( $this->legacy_transient_names() as $old_name => $new_name ) {
				if ( isset( $copied[ $new_name ] ) ) {
					continue;
				}

				$value = get_transient( $old_name );

				if ( false === $value ) {
					continue;
				}

				$timeout = (int) get_option( '_transient_timeout_' . $old_name, 0 );
				$ttl     = $timeout > time() ? ( $timeout - time() ) : 5 * MINUTE_IN_SECONDS;

				set_transient( $new_name, $value, max( 60, $ttl ) );
				$copied[ $new_name ] = true;
			}
		}

		/**
		 * Move scheduled background purges to the new cron hook.
		 *
		 * @return void
		 */
		private function migrate_crons() {
			$old_hooks = array(
				'cpanel_nginx_cache_background_purge',
				'wc_cache_background_purge',
				'cpanel_cache_background_purge',
			);

			$crons = _get_cron_array();
			$moved = false;

			if ( is_array( $crons ) ) {
				foreach ( $old_hooks as $old_hook ) {
					foreach ( $crons as $timestamp => $hooks ) {
						if ( empty( $hooks[ $old_hook ] ) ) {
							continue;
						}

						foreach ( $hooks[ $old_hook ] as $event ) {
							$args = ( isset( $event['args'] ) && is_array( $event['args'] ) ) ? $event['args'] : array();

							if ( false === wp_next_scheduled( 'rlcp_background_purge', $args ) ) {
								wp_schedule_single_event( (int) $timestamp, 'rlcp_background_purge', $args );
							}

							$moved = true;
						}
					}

					wp_clear_scheduled_hook( $old_hook );
				}
			}

			if ( ! $moved && false !== get_transient( 'rlcp_pending_contexts' ) ) {
				$settings = get_option( RLCP_Settings::OPTION_NAME, array() );
				$delay    = is_array( $settings ) && isset( $settings['rlcp_queue_delay'] ) ? absint( $settings['rlcp_queue_delay'] ) : 15;
				$delay    = max( 5, min( 300, $delay ) );

				wp_schedule_single_event( time() + $delay, 'rlcp_background_purge' );
			}
		}
	}
}
