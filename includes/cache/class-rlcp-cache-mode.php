<?php
/**
 * Page-cache engine detection.
 *
 * Decides whether this site should use the cPanel NGINX server cache, the
 * plugin's own disk cache, or stay disabled because another page cache is
 * already active. The result is stored so the admin screen and WP-CLI can
 * display a stable answer; detection itself is cheap and re-run when needed.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Cache_Mode' ) ) {

	/**
	 * Detects the active page-cache mode and server environment.
	 */
	final class RLCP_Cache_Mode {

		const OPTION_NAME      = 'rlcp_cache_mode';
		const MODE_NGINX       = 'nginx';
		const MODE_DISK        = 'disk';
		const MODE_EXTERNAL    = 'external';
		const MODE_MULTISITE   = 'multisite';
		const DROPIN_MARKER    = 'RL Cache Performance Disk Cache';
		const SERVER_APACHE    = 'apache';
		const SERVER_LITESPEED = 'litespeed';
		const SERVER_NGINX     = 'nginx';
		const SERVER_OTHER     = 'other';

		/**
		 * Detect the current page-cache mode.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 * @param RLCP_Status   $status   Status store.
		 * @param bool          $store    Whether to persist the result.
		 * @return array
		 */
		public static function detect( RLCP_Settings $settings, RLCP_Status $status, $store = false ) {
			$external  = self::detect_external_cache();
			$nginx     = self::detect_nginx( $settings, $status );
			$multisite = is_multisite();
			$server    = self::detect_server();

			if ( $nginx ) {
				$mode = self::MODE_NGINX;
			} elseif ( '' !== $external ) {
				$mode = self::MODE_EXTERNAL;
			} elseif ( $multisite ) {
				$mode = self::MODE_MULTISITE;
			} else {
				$mode = self::MODE_DISK;
			}

			/**
			 * Filter the detected page-cache mode.
			 *
			 * @param string        $mode     nginx|disk|external|multisite.
			 * @param array         $context  Detection details.
			 * @param RLCP_Settings $settings Settings store.
			 */
			$mode = (string) apply_filters(
				'rlcp_cache_mode',
				$mode,
				array(
					'external_name' => $external,
					'nginx'         => $nginx,
					'multisite'     => $multisite,
					'server'        => $server,
				),
				$settings
			);

			$allowed = array( self::MODE_NGINX, self::MODE_DISK, self::MODE_EXTERNAL, self::MODE_MULTISITE );
			if ( ! in_array( $mode, $allowed, true ) ) {
				$mode = self::MODE_DISK;
			}

			if ( self::MODE_EXTERNAL === $mode && '' === $external ) {
				$external = __( 'another page cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			$summary = array(
				'mode'               => $mode,
				'label'              => self::mode_label( $mode, $external ),
				'external_name'      => $external,
				'server'             => $server,
				'server_label'       => self::server_label( $server ),
				'nginx_detected'     => (bool) $nginx,
				'multisite'          => (bool) $multisite,
				'htaccess_writable'  => self::htaccess_writable(),
				'wp_config_writable' => self::wp_config_writable(),
				'detected_at'        => time(),
			);

			if ( $store ) {
				self::store( $summary );
			}

			return $summary;
		}

		/**
		 * Stored detection result, if any.
		 *
		 * @return array
		 */
		public static function stored() {
			$stored = get_option( self::OPTION_NAME, array() );

			return is_array( $stored ) ? $stored : array();
		}

		/**
		 * Persist a detection result when it changed.
		 *
		 * @param array $summary Detection summary.
		 * @return void
		 */
		public static function store( array $summary ) {
			$previous = self::stored();
			$compare  = $summary;
			$old      = $previous;

			unset( $compare['detected_at'], $old['detected_at'] );

			if ( $compare !== $old ) {
				update_option( self::OPTION_NAME, $summary, false );
			}
		}

		/**
		 * Human-readable mode label.
		 *
		 * @param string $mode          Mode key.
		 * @param string $external_name External cache name.
		 * @return string
		 */
		public static function mode_label( $mode, $external_name = '' ) {
			switch ( $mode ) {
				case self::MODE_NGINX:
					return __( 'NGINX server cache (cPanel)', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
				case self::MODE_DISK:
					return __( 'Disk cache (RL Cache)', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
				case self::MODE_EXTERNAL:
					return sprintf(
						/* translators: %s: name of the other active page cache. */
						__( 'Disabled – another cache is active (%s)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'' !== $external_name ? $external_name : __( 'another page cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
					);
				case self::MODE_MULTISITE:
					return __( 'Disabled – multisite is not supported', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			return __( 'Disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
		}

		/**
		 * One-sentence explanation for the status card.
		 *
		 * @param array $summary Detection summary.
		 * @return string
		 */
		public static function mode_sentence( array $summary ) {
			$mode = isset( $summary['mode'] ) ? (string) $summary['mode'] : self::MODE_DISK;

			if ( self::MODE_NGINX === $mode ) {
				return __( 'Your server (cPanel NGINX) is caching your pages. This is the fastest option, so Disk Cache stays off. RL Cache clears it automatically when content changes.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			if ( self::MODE_DISK === $mode ) {
				return __( 'Your hosting has no server page cache. Disk Cache saves a ready-made copy of each page so visitors get it instantly instead of WordPress building it every time.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			if ( self::MODE_EXTERNAL === $mode ) {
				return sprintf(
					/* translators: %s: name of the other active page cache. */
					__( '%s is already caching your pages. Using two page caches causes outdated pages, so Disk Cache is disabled. You can still use RL Cache optimizations.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					! empty( $summary['external_name'] ) ? (string) $summary['external_name'] : __( 'Another page cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
				);
			}

			return __( 'Disk Cache is disabled because multisite is not supported in this version. RL Cache optimizations and the NGINX tools keep working where available.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
		}

		/**
		 * Whether a cPanel NGINX cache is considered active.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 * @param RLCP_Status   $status   Status store.
		 * @return bool
		 */
		public static function detect_nginx( RLCP_Settings $settings, RLCP_Status $status ) {
			$configured     = $settings->is_configured();
			$headers_on     = $settings->is_cache_headers_enabled();
			$stored_state   = $status->cache_state();
			$local          = $status->detect_local_cache_state( (string) $settings->get( 'rlcp_cpanel_username' ) );
			$nginx_detected = false;

			if ( $configured && $headers_on ) {
				$nginx_detected = true;
			}

			if ( $configured && ! empty( $stored_state['enabled'] ) ) {
				$nginx_detected = true;
			}

			if ( ! empty( $local['known'] ) && ! empty( $local['enabled'] ) ) {
				$nginx_detected = true;
			}

			/**
			 * Filter whether the cPanel NGINX cache is active.
			 *
			 * @param bool          $nginx_detected Detected value.
			 * @param RLCP_Settings $settings       Settings store.
			 * @param RLCP_Status   $status         Status store.
			 */
			return (bool) apply_filters( 'rlcp_nginx_cache_active', $nginx_detected, $settings, $status );
		}

		/**
		 * Detect another page-cache plugin, drop-in or hosting cache.
		 *
		 * @return string Name, or an empty string when none is detected.
		 */
		public static function detect_external_cache() {
			$name = '';

			$dropin = self::wp_content_dir() . '/advanced-cache.php';

			if ( is_file( $dropin ) ) {
				$contents = @file_get_contents( $dropin, false, null, 0, 16384 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Read-only inspection of the advanced-cache drop-in header.

				if ( is_string( $contents ) && false === strpos( $contents, self::DROPIN_MARKER ) ) {
					$name = self::name_from_dropin( $contents );
				}
			}

			if ( '' === $name ) {
				$plugins = (array) get_option( 'active_plugins', array() );

				if ( is_multisite() ) {
					$network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
					$plugins         = array_merge( $plugins, array_keys( $network_plugins ) );
				}

				$map = array(
					'wp-rocket'               => 'WP Rocket',
					'w3-total-cache'          => 'W3 Total Cache',
					'wp-super-cache'          => 'WP Super Cache',
					'wp-fastest-cache'        => 'WP Fastest Cache',
					'litespeed-cache'         => 'LiteSpeed Cache',
					'cache-enabler'           => 'Cache Enabler',
					'sg-cachepress'           => 'SiteGround Optimizer',
					'cloudflare-page-caching' => 'Cloudflare APO',
					'cloudflare-apc'          => 'Cloudflare APO',
				);

				foreach ( $plugins as $plugin ) {
					$folder = strtolower( strtok( (string) $plugin, '/' ) );

					if ( '' !== $folder && isset( $map[ $folder ] ) ) {
						$name = $map[ $folder ];
						break;
					}
				}
			}

			if ( '' === $name && self::has_host_cache() ) {
				$name = self::host_cache_name();
			}

			/**
			 * Filter the detected external page-cache name.
			 *
			 * @param string $name Detected name, or empty.
			 */
			return (string) apply_filters( 'rlcp_detected_external_cache', $name );
		}

		/**
		 * Name a foreign advanced-cache.php from its header comments.
		 *
		 * @param string $contents Drop-in contents.
		 * @return string
		 */
		private static function name_from_dropin( $contents ) {
			$known = array(
				'WP Rocket'        => 'WP Rocket',
				'W3 Total Cache'   => 'W3 Total Cache',
				'WP Super Cache'   => 'WP Super Cache',
				'WP Fastest Cache' => 'WP Fastest Cache',
				'LiteSpeed'        => 'LiteSpeed Cache',
				'Cache Enabler'    => 'Cache Enabler',
				'Pantheon'         => 'Pantheon Advanced Page Cache',
				'Batcache'         => 'Batcache',
			);

			foreach ( $known as $needle => $label ) {
				if ( false !== stripos( $contents, $needle ) ) {
					return $label;
				}
			}

			return __( 'an advanced-cache.php drop-in', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
		}

		/**
		 * Whether a hosting page cache is detectable.
		 *
		 * @return bool
		 */
		private static function has_host_cache() {
			return '' !== self::host_cache_name();
		}

		/**
		 * Detect known hosting page caches from constants, classes and functions.
		 *
		 * @return string
		 */
		private static function host_cache_name() {
			if (
				defined( 'SG_CACHEPRESS_ENV' )
				|| defined( 'SG_OPTIMIZER_VERSION' )
				|| defined( 'SG_PATHS_DIR' )
				|| class_exists( 'SiteGround_Optimizer\SiteGround_Optimizer' )
			) {
				return 'SiteGround Optimizer';
			}

			if (
				defined( 'KINSTA_CACHE_ZONE' )
				|| defined( 'KINSTA_VERSION' )
				|| class_exists( 'KinstaCache' )
				|| function_exists( 'is_kinsta' )
			) {
				return 'Kinsta cache';
			}

			if (
				defined( 'WPE_APIKEY' )
				|| defined( 'WPE_CLUSTER_ID' )
				|| defined( 'WPE_ENVIRONMENT' )
				|| class_exists( 'WpeCommon' )
				|| function_exists( 'is_wpe' )
			) {
				return 'WP Engine cache';
			}

			if (
				defined( 'CLOUDFLARE_APO' )
				|| defined( 'CLOUDFLARE_APO_ENABLED' )
				|| defined( 'CF_APO' )
				|| class_exists( 'Cloudflare\APO\Plugin' )
				|| class_exists( 'Cloudflare_APO' )
			) {
				return 'Cloudflare APO';
			}

			return '';
		}

		/**
		 * Detect the web server software.
		 *
		 * @return string apache|litespeed|nginx|other.
		 */
		public static function detect_server() {
			$software = isset( $_SERVER['SERVER_SOFTWARE'] )
				? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) )
				: '';

			/**
			 * Filter the server software string used for detection.
			 *
			 * @param string $software Lowercase server software string.
			 */
			$software = strtolower( (string) apply_filters( 'rlcp_server_software', $software ) );

			if ( false !== strpos( $software, 'litespeed' ) ) {
				return self::SERVER_LITESPEED;
			}

			if ( false !== strpos( $software, 'nginx' ) ) {
				return self::SERVER_NGINX;
			}

			if ( false !== strpos( $software, 'apache' ) ) {
				return self::SERVER_APACHE;
			}

			return self::SERVER_OTHER;
		}

		/**
		 * Human-readable server label.
		 *
		 * @param string $server Server key.
		 * @return string
		 */
		public static function server_label( $server ) {
			switch ( $server ) {
				case self::SERVER_APACHE:
					return 'Apache';
				case self::SERVER_LITESPEED:
					return 'LiteSpeed';
				case self::SERVER_NGINX:
					return 'NGINX';
			}

			return __( 'Other / unknown', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
		}

		/**
		 * Whether the server can use .htaccess static serving.
		 *
		 * @param string|null $server Optional detected server.
		 * @return bool
		 */
		public static function server_supports_htaccess( $server = null ) {
			$server = null === $server ? self::detect_server() : (string) $server;

			return in_array( $server, array( self::SERVER_APACHE, self::SERVER_LITESPEED ), true );
		}

		/**
		 * WordPress content directory.
		 *
		 * @return string
		 */
		public static function wp_content_dir() {
			return defined( 'WP_CONTENT_DIR' ) ? rtrim( (string) WP_CONTENT_DIR, '/\\' ) : rtrim( ABSPATH . 'wp-content', '/\\' );
		}

		/**
		 * Path to the site root .htaccess file.
		 *
		 * @return string
		 */
		public static function htaccess_path() {
			$home = function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH;

			return rtrim( (string) $home, '/\\' ) . '/.htaccess';
		}

		/**
		 * Whether the .htaccess file can be written.
		 *
		 * @return bool
		 */
		public static function htaccess_writable() {
			$path = self::htaccess_path();

			if ( file_exists( $path ) ) {
				return is_writable( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks file writability before guarded plugin edits.
			}

			return is_writable( dirname( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks directory writability before guarded plugin edits.
		}

		/**
		 * Path to wp-config.php.
		 *
		 * @return string
		 */
		public static function wp_config_path() {
			$candidates = array(
				rtrim( ABSPATH, '/\\' ) . '/wp-config.php',
				dirname( rtrim( ABSPATH, '/\\' ) ) . '/wp-config.php',
			);

			foreach ( $candidates as $candidate ) {
				if ( is_file( $candidate ) ) {
					return $candidate;
				}
			}

			return $candidates[0];
		}

		/**
		 * Whether wp-config.php can be written.
		 *
		 * @return bool
		 */
		public static function wp_config_writable() {
			$path = self::wp_config_path();

			if ( is_file( $path ) ) {
				return is_writable( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks file writability before guarded plugin edits.
			}

			return is_writable( dirname( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks directory writability before guarded plugin edits.
		}
	}
}
