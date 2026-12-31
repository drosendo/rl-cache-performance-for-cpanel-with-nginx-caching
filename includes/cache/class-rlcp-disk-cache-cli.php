<?php
/**
 * WP-CLI commands for the free RL Cache Disk Cache.
 *
 * Usage: wp rlcp cache status|purge [url]|enable|disable
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Disk_Cache_CLI' ) ) {

	/**
	 * Registers nested cache commands under `wp rlcp cache`.
	 */
	final class RLCP_Disk_Cache_CLI {

		/**
		 * Disk cache engine.
		 *
		 * @var RLCP_Disk_Cache
		 */
		private $disk_cache;

		/**
		 * Initialise the commands.
		 *
		 * @param RLCP_Disk_Cache $disk_cache Disk cache engine.
		 */
		public function __construct( RLCP_Disk_Cache $disk_cache ) {
			$this->disk_cache = $disk_cache;
		}

		/**
		 * Register the nested command.
		 *
		 * @param RLCP_Disk_Cache $disk_cache Disk cache engine.
		 * @return void
		 */
		public static function register( RLCP_Disk_Cache $disk_cache ) {
			if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
				return;
			}

			WP_CLI::add_command( 'rlcp cache', new self( $disk_cache ) );
		}

		/**
		 * Show Disk Cache mode, status and statistics.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp cache status
		 *
		 * @return void
		 */
		public function status() {
			$mode     = $this->disk_cache->mode( true );
			$stats    = $this->disk_cache->stats();
			$settings = $this->disk_cache->get_settings();
			$test     = $this->disk_cache->last_test();

			WP_CLI::log( __( 'Page cache mode: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . (string) $mode['label'] );
			WP_CLI::log( __( 'Server: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . (string) $mode['server_label'] );
			WP_CLI::log( __( 'Disk cache active: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( ! empty( $stats['active'] ) ? __( 'yes', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'no', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Disk cache enabled setting: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( ! empty( $settings['enabled'] ) ? __( 'yes', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'no', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );
			WP_CLI::log( __( 'Cached pages: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . (int) $stats['pages'] );
			WP_CLI::log( __( 'Cache size: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . (string) $stats['size_human'] . ' / ' . size_format( (int) $stats['max_size_bytes'] ) );
			WP_CLI::log( __( 'Max files: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . (int) $stats['max_files'] );
			WP_CLI::log( __( 'Drop-in: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $this->dropin_status_label() );

			$wp_config = $this->disk_cache->wp_config_info();
			if ( ! empty( $wp_config['has_define'] ) && true === $wp_config['value'] ) {
				$wp_state = __( 'WP_CACHE is enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( ! empty( $wp_config['writable'] ) ) {
				$wp_state = __( 'WP_CACHE can be added automatically', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} else {
				/* translators: %s: constant line to add manually. */
				$wp_state = sprintf( __( 'wp-config.php is not writable; add %s manually', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), $wp_config['manual_line'] );
			}

			WP_CLI::log( __( 'WP_CACHE: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . $wp_state );
			WP_CLI::log( __( 'Serve without PHP: ', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . ( ! empty( $settings['serve_without_php'] ) && ! empty( $settings['serve_without_php_verified'] ) ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ) );

			if ( ! empty( $test['checked_at'] ) ) {
				WP_CLI::log(
					sprintf(
						/* translators: 1: pass/fail, 2: message, 3: UTC time. */
						__( 'Last self-test: %1$s — %2$s (%3$s UTC)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						! empty( $test['pass'] ) ? __( 'passed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						(string) $test['message'],
						gmdate( 'Y-m-d H:i:s', (int) $test['checked_at'] )
					)
				);
			} else {
				WP_CLI::log( __( 'Last self-test: never', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( ! empty( $stats['limit'] ) ) {
				WP_CLI::warning( __( 'The Disk Cache limit was reached (maximum size or file count). Caching stops until the cache is cleared or the limit is increased.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( ! empty( $stats['last_purge']['timestamp'] ) ) {
				WP_CLI::log(
					sprintf(
						/* translators: 1: UTC time, 2: reason, 3: file count. */
						__( 'Last purge: %1$s UTC — %2$s (%3$d file(s))', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						gmdate( 'Y-m-d H:i:s', (int) $stats['last_purge']['timestamp'] ),
						(string) $stats['last_purge']['reason'],
						(int) $stats['last_purge']['count']
					)
				);
			} else {
				WP_CLI::log( __( 'Last purge: never', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}
		}

		/**
		 * Purge the Disk Cache, or one URL.
		 *
		 * ## OPTIONS
		 *
		 * [<url>]
		 * : Public URL on this site to purge. Omit to clear the whole Disk Cache.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp cache purge
		 *     wp rlcp cache purge https://example.com/about/
		 *
		 * @param array $args Arguments.
		 * @return void
		 */
		public function purge( $args ) {
			if ( ! $this->disk_cache->is_active() ) {
				WP_CLI::error( __( 'Disk Cache is not active.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( ! empty( $args[0] ) ) {
				$url  = esc_url_raw( (string) $args[0] );
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
				$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );

				if ( '' === $url || $host !== $home ) {
					WP_CLI::error( __( 'Enter a public URL on this site.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				}

				$count = $this->disk_cache->purge_url( $url, 'wp_cli' );
				WP_CLI::success(
					sprintf(
						/* translators: 1: URL, 2: file count. */
						__( 'Disk cache cleared for %1$s (%2$d file(s)).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						$url,
						$count
					)
				);

				return;
			}

			$count = $this->disk_cache->purge_all( 'wp_cli' );
			WP_CLI::success(
				sprintf(
					/* translators: %d: file count. */
					__( 'Disk cache cleared completely (%d file(s)).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					$count
				)
			);
		}

		/**
		 * Enable the Disk Cache with a self-test.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp cache enable
		 *
		 * @return void
		 */
		public function enable() {
			$result = $this->disk_cache->enable();

			if ( ! empty( $result['ok'] ) ) {
				WP_CLI::success( $result['message'] );
				return;
			}

			WP_CLI::error( $result['message'] );
		}

		/**
		 * Disable the Disk Cache and remove cached files.
		 *
		 * ## EXAMPLES
		 *
		 *     wp rlcp cache disable
		 *
		 * @return void
		 */
		public function disable() {
			$result = $this->disk_cache->disable();

			if ( ! empty( $result['ok'] ) ) {
				WP_CLI::success( $result['message'] );
				return;
			}

			WP_CLI::error( $result['message'] );
		}

		/**
		 * Human-readable drop-in state.
		 *
		 * @return string
		 */
		private function dropin_status_label() {
			if ( $this->disk_cache->has_foreign_dropin() ) {
				return __( 'another plugin owns advanced-cache.php', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			if ( RLCP_Disk_Cache::is_our_dropin() ) {
				return __( 'installed', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			return __( 'not installed', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
		}
	}
}
