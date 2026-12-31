<?php
/**
 * Keeps the Recommended Settings profile tied to an active Premium licence.
 *
 * The free script/style features stay free and unlimited. When a Premium
 * licence is no longer active (expired, cancelled, refunded or the free
 * package is used), a profile applied by the Premium module is reverted to
 * the snapshot taken before the first apply, so the automated profile does
 * not remain active without a licence.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Premium_Guard' ) ) {

	/**
	 * Records and reverts Premium-applied Recommended Settings profiles.
	 */
	final class RLCP_Premium_Guard {

		const OPTION_NAME          = 'rlcp_premium_profile';
		const REVERTED_OPTION_NAME = 'rlcp_premium_profile_reverted';

		/**
		 * Optimisation option keys managed by the Recommended Settings profile.
		 *
		 * @return string[]
		 */
		public static function optimization_keys() {
			return array(
				'rlcp_defer_scripts_enabled',
				'rlcp_defer_script_handles',
				'rlcp_defer_script_urls',
				'rlcp_delay_scripts_enabled',
				'rlcp_delay_script_handles',
				'rlcp_delay_script_urls',
				'rlcp_delay_scripts_interaction_only',
				'rlcp_delay_inline_snippets_enabled',
				'rlcp_async_css_enabled',
				'rlcp_async_style_handles',
				'rlcp_async_style_urls',
			);
		}

		/**
		 * Whether a Premium licence is active.
		 *
		 * @return bool
		 */
		public static function license_active() {
			if ( ! function_exists( 'rcpfcwnc_fs' ) ) {
				return false;
			}

			$fs = rcpfcwnc_fs();

			if ( ! is_object( $fs ) || ! method_exists( $fs, 'is__premium_only' ) || ! $fs->is__premium_only() ) {
				return false;
			}

			return method_exists( $fs, 'can_use_premium_code' ) && (bool) $fs->can_use_premium_code();
		}

		/**
		 * Register licence lifecycle hooks.
		 *
		 * @return void
		 */
		public static function register() {
			if ( function_exists( 'rcpfcwnc_fs' ) && is_object( rcpfcwnc_fs() ) ) {
				rcpfcwnc_fs()->add_action( 'after_license_deactivation', array( __CLASS__, 'revert_if_inactive' ) );
				rcpfcwnc_fs()->add_action( 'after_license_change', array( __CLASS__, 'revert_if_inactive' ) );
			}

			if ( is_admin() ) {
				add_action( 'admin_notices', array( __CLASS__, 'render_reverted_notice' ) );
			}
		}

		/**
		 * Revert when a licence lifecycle action leaves no active licence.
		 *
		 * @return void
		 */
		public static function revert_if_inactive() {
			if ( self::license_active() || ! class_exists( 'RLCP_Settings' ) ) {
				return;
			}

			$settings = new RLCP_Settings();
			self::maybe_revert( $settings );
		}

		/**
		 * Remember that a Premium apply wrote the current optimisation values.
		 *
		 * The first baseline is kept across repeated applies so a later revert
		 * restores the pre-Premium values.
		 *
		 * @param array  $before      Optimisation values before the apply.
		 * @param array  $after       Optimisation values after the apply.
		 * @param string $snapshot_id Snapshot id.
		 * @return void
		 */
		public static function record_apply( array $before, array $after, $snapshot_id = '' ) {
			$before = self::only_optimisation_keys( $before );
			$after  = self::only_optimisation_keys( $after );

			$existing = self::get_marker();
			$baseline = $before;

			if ( is_array( $existing ) && ! empty( $existing['active'] ) && isset( $existing['baseline'] ) && is_array( $existing['baseline'] ) ) {
				$baseline = self::only_optimisation_keys( $existing['baseline'] );
			}

			update_option(
				self::OPTION_NAME,
				array(
					'active'      => true,
					'baseline'    => $baseline,
					'applied'     => $after,
					'snapshot_id' => sanitize_key( (string) $snapshot_id ),
					'applied_at'  => time(),
					'user_id'     => (int) get_current_user_id(),
				),
				false
			);
		}

		/**
		 * Keep the marker in sync after a manual snapshot restore.
		 *
		 * @param array $current Current optimisation values.
		 * @return void
		 */
		public static function sync_after_restore( array $current ) {
			$marker = self::get_marker();

			if ( ! is_array( $marker ) || empty( $marker['active'] ) ) {
				return;
			}

			$current  = self::only_optimisation_keys( $current );
			$baseline = isset( $marker['baseline'] ) && is_array( $marker['baseline'] ) ? self::only_optimisation_keys( $marker['baseline'] ) : array();

			if ( self::values_equal( $current, $baseline ) ) {
				delete_option( self::OPTION_NAME );
				return;
			}

			$marker['applied'] = $current;
			update_option( self::OPTION_NAME, $marker, false );
		}

		/**
		 * Revert the Premium-applied profile when no licence is active.
		 *
		 * When the current values are still exactly the profile that Premium
		 * wrote, the pre-Premium baseline is restored. If the administrator
		 * changed the settings after applying, only handles added by the
		 * Premium profile are removed and manual values are preserved.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 * @return bool Whether a revert was performed.
		 */
		public static function maybe_revert( $settings ) {
			$marker = self::get_marker();

			if ( ! is_array( $marker ) || empty( $marker['active'] ) ) {
				return false;
			}

			if ( self::license_active() ) {
				return false;
			}

			$applied  = isset( $marker['applied'] ) && is_array( $marker['applied'] ) ? self::only_optimisation_keys( $marker['applied'] ) : array();
			$baseline = isset( $marker['baseline'] ) && is_array( $marker['baseline'] ) ? self::only_optimisation_keys( $marker['baseline'] ) : array();

			if ( empty( $applied ) || empty( $baseline ) ) {
				delete_option( self::OPTION_NAME );
				return false;
			}

			$current = array();

			foreach ( self::optimization_keys() as $key ) {
				$current[ $key ] = $settings->get( $key, '' );
			}

			$all = $settings->all();

			if ( self::values_equal( $current, $applied ) ) {
				foreach ( $baseline as $key => $value ) {
					$all[ $key ] = $value;
				}
			} else {
				$list_keys = array(
					'rlcp_defer_script_handles',
					'rlcp_delay_script_handles',
					'rlcp_async_style_handles',
				);

				foreach ( $list_keys as $list_key ) {
					$current_list  = self::parse_handles( isset( $current[ $list_key ] ) ? $current[ $list_key ] : '' );
					$applied_list  = self::parse_handles( isset( $applied[ $list_key ] ) ? $applied[ $list_key ] : '' );
					$baseline_list = self::parse_handles( isset( $baseline[ $list_key ] ) ? $baseline[ $list_key ] : '' );
					$added         = array_values( array_diff( $applied_list, $baseline_list ) );

					if ( ! empty( $added ) ) {
						$all[ $list_key ]     = implode( "\n", array_values( array_diff( $current_list, $added ) ) );
						$current[ $list_key ] = $all[ $list_key ];
					}
				}

				$flags = array(
					'rlcp_defer_scripts_enabled' => 'rlcp_defer_script_handles',
					'rlcp_delay_scripts_enabled' => 'rlcp_delay_script_handles',
					'rlcp_async_css_enabled'     => 'rlcp_async_style_handles',
				);

				foreach ( $flags as $flag => $list_key ) {
					if (
						'' === trim( (string) $all[ $list_key ] )
						&& (string) ( isset( $applied[ $flag ] ) ? $applied[ $flag ] : '' ) === (string) $current[ $flag ]
					) {
						$all[ $flag ] = isset( $baseline[ $flag ] ) ? $baseline[ $flag ] : 0;
					}
				}

				if ( '' === trim( (string) $all['rlcp_delay_script_handles'] ) ) {
					foreach ( array( 'rlcp_delay_inline_snippets_enabled', 'rlcp_delay_scripts_interaction_only' ) as $flag ) {
						if ( (string) ( isset( $applied[ $flag ] ) ? $applied[ $flag ] : '' ) === (string) $current[ $flag ] ) {
							$all[ $flag ] = isset( $baseline[ $flag ] ) ? $baseline[ $flag ] : 0;
						}
					}
				}
			}

			$settings->update( $all );
			delete_option( self::OPTION_NAME );
			update_option( self::REVERTED_OPTION_NAME, time(), false );
			self::log_revert();

			return true;
		}

		/**
		 * Show a one-time notice on the plugin screens after a revert.
		 *
		 * @return void
		 */
		public static function render_reverted_notice() {
			if ( ! current_user_can( 'manage_options' ) || ! get_option( self::REVERTED_OPTION_NAME, 0 ) ) {
				return;
			}

			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$id     = $screen && ! empty( $screen->id ) ? (string) $screen->id : '';

			if ( false === strpos( $id, 'rl-cache-performance-for-cpanel-with-nginx-caching' ) && false === strpos( $id, 'rlcp-recommended-settings' ) ) {
				return;
			}

			delete_option( self::REVERTED_OPTION_NAME );

			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html__( 'The Recommended Settings profile was reverted because the Premium licence is no longer active. Manual script and style settings were preserved.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Add a revert entry to the Recommended Settings activity log.
		 *
		 * @return void
		 */
		private static function log_revert() {
			$entries = get_option( 'rlcp_recommended_activity', array() );
			$entries = is_array( $entries ) ? $entries : array();
			$user    = wp_get_current_user();

			array_unshift(
				$entries,
				array(
					'timestamp'  => time(),
					'user_id'    => (int) get_current_user_id(),
					'user_login' => $user && ! empty( $user->user_login ) ? sanitize_user( (string) $user->user_login ) : '',
					'action'     => 'license_reverted',
					'status'     => 'warning',
					'summary'    => __( 'Premium profile reverted because the licence is no longer active.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'meta'       => array(),
				)
			);

			update_option( 'rlcp_recommended_activity', array_slice( $entries, 0, 50 ), false );
		}

		/**
		 * Stored marker.
		 *
		 * @return array|null
		 */
		private static function get_marker() {
			$marker = get_option( self::OPTION_NAME, null );

			return is_array( $marker ) ? $marker : null;
		}

		/**
		 * Keep only optimisation keys.
		 *
		 * @param array $values Values.
		 * @return array
		 */
		private static function only_optimisation_keys( array $values ) {
			$out = array();

			foreach ( self::optimization_keys() as $key ) {
				if ( array_key_exists( $key, $values ) ) {
					$out[ $key ] = $values[ $key ];
				}
			}

			return $out;
		}

		/**
		 * Compare two optimisation value arrays exactly.
		 *
		 * @param array $first  First values.
		 * @param array $second Second values.
		 * @return bool
		 */
		private static function values_equal( array $first, array $second ) {
			foreach ( self::optimization_keys() as $key ) {
				$a = isset( $first[ $key ] ) ? (string) $first[ $key ] : '';
				$b = isset( $second[ $key ] ) ? (string) $second[ $key ] : '';

				if ( $a !== $b ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Split a handle list into lowercase values.
		 *
		 * @param mixed $value Raw list.
		 * @return string[]
		 */
		private static function parse_handles( $value ) {
			$lines = preg_split( '/\r\n|\r|\n/', (string) $value );
			$out   = array();

			foreach ( (array) $lines as $line ) {
				$line = strtolower( trim( (string) $line ) );

				if ( '' !== $line ) {
					$out[] = $line;
				}
			}

			return array_values( array_unique( $out ) );
		}
	}
}
