<?php
/**
 * Freemius licence and account state shown on the Licence screen.
 *
 * Freemius only adds its Account submenu after the site is connected to a
 * Freemius account, and it adds the licence key dialog only on the Plugins
 * screen. This class reads the SDK state so the plugin's own admin screen can
 * always point the administrator to the right place: enter or change a licence
 * key, connect the account, or open the Freemius account page.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_License' ) ) {

	/**
	 * Licence and account state for the admin UI.
	 */
	final class RLCP_License {

		/**
		 * Placeholder Freemius returns when the site has no plan attached yet.
		 */
		const UNKNOWN_PLAN = 'PLAN_TITLE';

		/**
		 * Collect the licence state used by the admin screens.
		 *
		 * Every value is read through method_exists() so the class keeps working
		 * when the Freemius SDK is unavailable or replaced by a test double.
		 *
		 * @return array {
		 *     @type bool   $available    Freemius SDK loaded.
		 *     @type bool   $free_build   Free package: Premium code is not running.
		 *     @type bool   $connected    Site connected to a Freemius account.
		 *     @type bool   $anonymous    Opt-in skipped on this site.
		 *     @type bool   $licensed     Premium code may be used on this site.
		 *     @type bool   $trial        Trial licence active.
		 *     @type string $plan         Plan title when a licence is active.
		 *     @type string $expires      Formatted expiry date, empty for lifetime or no licence.
		 *     @type bool   $can_activate Licence key dialog available (Premium build with paid plans).
		 *     @type string $affix        Freemius unique affix, used as the dialog trigger class.
		 *     @type string $account_url  Freemius account page, empty until the site is connected.
		 *     @type string $connect_url  Nonce-protected opt-in/connect URL, empty when connected.
		 *     @type string $upgrade_url  Freemius upgrade/pricing URL.
		 *     @type string $status       Status label for the admin pill.
		 *     @type string $tone         Pill tone: ok, warn or idle.
		 * }
		 */
		public static function state() {
			$state = array(
				'available'    => false,
				'free_build'   => true,
				'connected'    => false,
				'anonymous'    => false,
				'licensed'     => false,
				'trial'        => false,
				'plan'         => '',
				'expires'      => '',
				'can_activate' => false,
				'affix'        => '',
				'account_url'  => '',
				'connect_url'  => '',
				'upgrade_url'  => '',
				'status'       => __( 'Licence unavailable', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'tone'         => 'idle',
			);

			if ( ! function_exists( 'rcpfcwnc_fs' ) ) {
				return $state;
			}

			$fs = rcpfcwnc_fs();

			if ( ! is_object( $fs ) ) {
				return $state;
			}

			$state['available']  = true;
			$state['free_build'] = ! ( method_exists( $fs, 'is_premium' ) && $fs->is_premium() );
			$state['connected']  = method_exists( $fs, 'is_registered' ) && $fs->is_registered();
			$state['anonymous']  = method_exists( $fs, 'is_anonymous' ) && $fs->is_anonymous();
			$state['licensed']   = method_exists( $fs, 'can_use_premium_code' ) && $fs->can_use_premium_code();
			$state['trial']      = method_exists( $fs, 'is_trial' ) && $fs->is_trial();

			if ( method_exists( $fs, 'get_unique_affix' ) ) {
				$affix = (string) $fs->get_unique_affix();

				if ( '' !== $affix ) {
					$state['affix'] = $affix;
				}
			}

			if ( method_exists( $fs, 'get_upgrade_url' ) ) {
				$state['upgrade_url'] = (string) $fs->get_upgrade_url();
			}

			if ( $state['connected'] ) {
				if ( method_exists( $fs, 'get_account_url' ) ) {
					$state['account_url'] = (string) $fs->get_account_url();
				}
			} elseif ( '' !== $state['affix'] && method_exists( $fs, 'get_activation_url' ) ) {
				$state['connect_url'] = (string) $fs->get_activation_url(
					array(
						'nonce'     => wp_create_nonce( $state['affix'] . '_reconnect' ),
						'fs_action' => $state['affix'] . '_reconnect',
					)
				);
			}

			$state['can_activate'] = ! $state['free_build']
				&& '' !== $state['affix']
				&& method_exists( $fs, 'has_paid_plan' )
				&& $fs->has_paid_plan();

			if ( $state['licensed'] ) {
				if ( method_exists( $fs, 'get_plan_title' ) ) {
					$plan = (string) $fs->get_plan_title();

					$state['plan'] = self::UNKNOWN_PLAN === $plan ? '' : $plan;
				}

				if ( method_exists( $fs, '_get_license' ) ) {
					$license = $fs->_get_license();

					if ( is_object( $license ) && ! empty( $license->expiration ) ) {
						$expires = strtotime( (string) $license->expiration );

						if ( $expires ) {
							$state['expires'] = date_i18n( (string) get_option( 'date_format' ), $expires );
						}
					}
				}
			}

			if ( $state['free_build'] ) {
				$state['status'] = __( 'Free version', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
				$state['tone']   = 'idle';
			} elseif ( $state['licensed'] && $state['trial'] ) {
				$state['status'] = __( 'Trial active', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
				$state['tone']   = 'warn';
			} elseif ( $state['licensed'] ) {
				$state['status'] = __( 'Licence active', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
				$state['tone']   = 'ok';
			} else {
				$state['status'] = __( 'No active licence', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
				$state['tone']   = 'warn';
			}

			return $state;
		}
	}
}
