<?php
/**
 * WP-CLI commands for the cPanel NGINX cache manager.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_CLI' ) ) {

	/**
	 * Registers WP-CLI commands for cache management.
	 */
	final class RLCP_CLI {

		/**
		 * Settings store.
		 *
		 * @var RLCP_Settings
		 */
		private $settings;

		/**
		 * Purge queue runner.
		 *
		 * @var RLCP_Purger
		 */
		private $purger;

		/**
		 * The cPanel API client.
		 *
		 * @var RLCP_Client
		 */
		private $client;

		/**
		 * Status store.
		 *
		 * @var RLCP_Status
		 */
		private $status;

		/**
		 * Initialise the WP-CLI commands.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 * @param RLCP_Purger   $purger   Purge queue runner.
		 * @param RLCP_Client   $client   cPanel API client.
		 * @param RLCP_Status   $status   Status store.
		 */
		public function __construct(
			RLCP_Settings $settings,
			RLCP_Purger $purger,
			RLCP_Client $client,
			RLCP_Status $status
		) {
			$this->settings = $settings;
			$this->purger   = $purger;
			$this->client   = $client;
			$this->status   = $status;
		}

		/**
		 * Register the command with WP-CLI.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 * @param RLCP_Purger   $purger   Purger.
		 * @param RLCP_Client   $client   API client.
		 * @param RLCP_Status   $status   Status store.
		 * @return void
		 */
		public static function register(
			RLCP_Settings $settings,
			RLCP_Purger $purger,
			RLCP_Client $client,
			RLCP_Status $status
		) {
			if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
				return;
			}

			WP_CLI::add_command( 'rlcp', new self( $settings, $purger, $client, $status ) );
		}

		/**
		 * Purge the cPanel NGINX cache immediately.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp purge
		 *
		 * @return void
		 */
		public function purge() {
			$result = $this->purger->purge_now( 'wp_cli' );

			if ( ! empty( $result['ok'] ) ) {
				WP_CLI::success( $result['message'] );

				return;
			}

			WP_CLI::error(
				sprintf(
					/* translators: 1: error class, 2: error message. */
					__( '[%1$s] %2$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					$result['error_class'],
					$result['message']
				)
			);
		}

		/**
		 * Enable NGINX caching for the account.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp enable
		 *
		 * @return void
		 */
		public function enable() {
			$this->apply_state( true );
		}

		/**
		 * Disable NGINX caching for the account.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp disable
		 *
		 * @return void
		 */
		public function disable() {
			$this->apply_state( false );
		}

		/**
		 * Reset the account's NGINX caching configuration.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp reset-config
		 *
		 * @return void
		 */
		public function reset_config() {
			$result = $this->purger->reset_cache_config();

			if ( ! empty( $result['ok'] ) ) {
				WP_CLI::success( $result['message'] );

				return;
			}

			WP_CLI::error(
				sprintf(
					/* translators: 1: error class, 2: error message. */
					__( '[%1$s] %2$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					$result['error_class'],
					$result['message']
				)
			);
		}

		/**
		 * Shared enable/disable handling.
		 *
		 * @param bool $enable Whether to enable caching.
		 * @return void
		 */
		private function apply_state( $enable ) {
			$result = $this->purger->set_cache_state( $enable, 'wp_cli' );

			if ( ! empty( $result['ok'] ) ) {
				WP_CLI::success( $result['message'] );

				return;
			}

			WP_CLI::error(
				sprintf(
					/* translators: 1: error class, 2: error message. */
					__( '[%1$s] %2$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					$result['error_class'],
					$result['message']
				)
			);
		}

		/**
		 * Show configuration, queue, and last purge status.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp status
		 *
		 * @return void
		 */
		public function status() {
			$last     = $this->status->last();
			$url      = (string) $this->settings->get( 'rlcp_cpanel_url' );
			$username = (string) $this->settings->get( 'rlcp_cpanel_username' );

			WP_CLI::log( __( 'cPanel URL: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( '' !== $url ? $url : __( '(not set)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Username: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( '' !== $username ? $username : __( '(not set)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Secret: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->has_stored_secret() ? __( 'stored', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( '(not set)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Auth method: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $this->settings->auth_method() );
			WP_CLI::log( __( 'Automatic purge: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->is_auto_clear_enabled() ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Cache headers: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->is_cache_headers_enabled() ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) . __( ' (production only)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			WP_CLI::log( __( 'Script defer: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->is_script_defer_enabled() ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Script delay: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->is_script_delay_enabled() ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Delay interaction only: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->is_delay_interaction_only() ? __( 'yes', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'no', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Delay inline snippets: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->is_delay_inline_enabled() ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Async CSS: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $this->settings->is_async_css_enabled() ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );

			$cache_state = $this->status->cache_state();
			WP_CLI::log(
				__( 'NGINX caching: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( empty( $cache_state )
					? __( 'unknown (no status endpoint)', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
					: ( ! empty( $cache_state['enabled'] ) ? __( 'on', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'off', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) . __( ' as of ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . gmdate( 'Y-m-d H:i:s', (int) $cache_state['timestamp'] ) . ' UTC' )
			);
			WP_CLI::log(
				sprintf(
					/* translators: %d: queue delay in seconds. */
					__( 'Queue delay: %d s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					(int) $this->settings->get( 'rlcp_queue_delay', 15 )
				)
			);
			WP_CLI::log( __( 'Queued events: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $this->purger->pending_count() );

			$next = wp_next_scheduled( RLCP_Purger::CRON_HOOK );
			WP_CLI::log( __( 'Next run: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $next ? gmdate( 'Y-m-d H:i:s', (int) $next ) . ' UTC' : __( 'none', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );

			if ( empty( $last['timestamp'] ) ) {
				WP_CLI::log( __( 'Last purge: never', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );

				return;
			}

			WP_CLI::log( __( 'Last purge: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . gmdate( 'Y-m-d H:i:s', (int) $last['timestamp'] ) . ' UTC' );
			WP_CLI::log( __( '  result: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( ! empty( $last['success'] ) ? __( 'success', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( '  http: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . (int) $last['http_code'] );
			WP_CLI::log( __( '  source: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $last['reason'] );

			if ( ! empty( $last['error_class'] ) ) {
				WP_CLI::log( __( '  error class: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $last['error_class'] );
			}

			WP_CLI::log( __( '  message: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $last['message'] );
			WP_CLI::log( __( '  context: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $last['context_summary'] );
		}

		/**
		 * Test the cPanel connection without purging.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp test
		 *
		 * @return void
		 */
		public function test() {
			$check = $this->client->test_connection();

			WP_CLI::log( __( 'Endpoint: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $check['url'] );
			WP_CLI::log( __( 'HTTP: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . (int) $check['http_code'] );
			WP_CLI::log( __( 'Auth: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $check['auth_ok'] ? __( 'accepted', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'rejected', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Module: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( $check['module_present'] ? __( 'available', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'missing', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );

			if ( ! empty( $check['ok'] ) ) {
				WP_CLI::success( $check['message'] );
			} else {
				WP_CLI::error( $check['message'] );
			}
		}

		/**
		 * Show queued purge events.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp queue
		 *
		 * @return void
		 */
		public function queue() {
			$queue = $this->purger->pending();

			if ( empty( $queue ) ) {
				WP_CLI::log( __( 'Queue is empty.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );

				return;
			}

			foreach ( $queue as $entry ) {
				WP_CLI::log(
					sprintf(
						/* translators: 1: UTC timestamp, 2: trigger key, 3: reason key, 4: user login or guest. */
						__( '%1$s | trigger=%2$s | reason=%3$s | user=%4$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						gmdate( 'Y-m-d H:i:s', (int) $entry['timestamp'] ) . ' UTC',
						$entry['trigger'],
						$entry['reason'],
						! empty( $entry['user_login'] ) ? $entry['user_login'] : __( 'guest', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
					)
				);
			}
		}

		/**
		 * Remove scheduled events and clear the pending queue.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp reset-queue
		 *
		 * @return void
		 */
		public function reset_queue() {
			$this->purger->unschedule();
			WP_CLI::success( __( 'Scheduled purges and the pending queue were cleared.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
		}
	}
}
