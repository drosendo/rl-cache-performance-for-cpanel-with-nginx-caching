<?php
/**
 * Free static HTML disk cache for sites without a cPanel NGINX page cache.
 *
 * The drop-in lives in wp-content/advanced-cache.php and reads a generated
 * PHP configuration file; it never queries the database. WordPress-side
 * code in this class manages enable/disable, self-tests, purge and the
 * optional Apache/LiteSpeed .htaccess static-serving mode.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Disk_Cache' ) ) {

	/**
	 * Manages the RL Cache Disk Cache engine.
	 */
	final class RLCP_Disk_Cache {

		const SETTINGS_OPTION   = 'rlcp_disk_cache';
		const RUNTIME_OPTION    = 'rlcp_disk_cache_runtime';
		const LAST_TEST_OPTION  = 'rlcp_disk_cache_last_test';
		const LAST_PURGE_OPTION = 'rlcp_disk_cache_last_purge';
		const CONFIG_FILENAME   = 'rlcp-config.php';
		const CACHE_SUBDIR      = 'cache/rl-cache';
		const DROPIN_MARKER     = 'RL Cache Performance Disk Cache';
		const CONFIG_MARKER     = 'RL Cache Performance Disk Cache configuration';
		const HTACCESS_START    = '# BEGIN RL Cache';
		const HTACCESS_END      = '# END RL Cache';
		const DEFAULT_LIFESPAN  = 10;
		const DEFAULT_MAX_SIZE  = 500;
		const DEFAULT_MAX_FILES = 20000;
		const MIN_LIFESPAN      = 1;
		const MAX_LIFESPAN      = 720;
		const MIN_MAX_SIZE      = 10;
		const MAX_MAX_SIZE      = 10240;
		const MIN_MAX_FILES     = 100;
		const MAX_MAX_FILES     = 200000;
		const SELFTEST_UA       = 'RL Cache Self-Test';

		/**
		 * Main settings store.
		 *
		 * @var RLCP_Settings
		 */
		private $settings;

		/**
		 * Status store.
		 *
		 * @var RLCP_Status
		 */
		private $status;

		/**
		 * Initialise the disk cache manager.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 * @param RLCP_Status   $status   Status store.
		 */
		public function __construct( RLCP_Settings $settings, RLCP_Status $status ) {
			$this->settings = $settings;
			$this->status   = $status;
		}

		/**
		 * Register WordPress-side hooks.
		 *
		 * @return void
		 */
		public function register() {
			add_action( 'admin_init', array( $this, 'maybe_enforce_mode' ), 30 );
			add_action( 'update_option_' . RLCP_Settings::OPTION_NAME, array( $this, 'on_main_settings_updated' ), 10, 2 );
		}

		// ------------------------------------------------------------------
		// Paths and files
		// ------------------------------------------------------------------

		/**
		 * Root directory of the disk cache.
		 *
		 * @return string
		 */
		public static function cache_root() {
			$default = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/' . self::CACHE_SUBDIR;

			if ( function_exists( 'apply_filters' ) ) {
				$default = (string) apply_filters( 'rlcp_disk_cache_dir', $default );
			}

			return rtrim( $default, '/\\' );
		}

		/**
		 * Generated configuration file path.
		 *
		 * @return string
		 */
		public static function config_path() {
			return rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/' . self::CONFIG_FILENAME;
		}

		/**
		 * WordPress advanced-cache.php drop-in path.
		 *
		 * @return string
		 */
		public static function dropin_path() {
			return rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/advanced-cache.php';
		}

		/**
		 * Whether a file is our advanced-cache drop-in.
		 *
		 * @param string|null $path Optional path.
		 * @return bool
		 */
		public static function is_our_dropin( $path = null ) {
			$path = null === $path ? self::dropin_path() : (string) $path;

			if ( ! is_file( $path ) ) {
				return false;
			}

			$contents = @file_get_contents( $path, false, null, 0, 16384 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Read-only marker check.

			return is_string( $contents ) && false !== strpos( $contents, self::DROPIN_MARKER );
		}

		/**
		 * Whether a file is our generated configuration file.
		 *
		 * @param string|null $path Optional path.
		 * @return bool
		 */
		public static function is_our_config( $path = null ) {
			$path = null === $path ? self::config_path() : (string) $path;

			if ( ! is_file( $path ) ) {
				return false;
			}

			$contents = @file_get_contents( $path, false, null, 0, 2048 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Read-only marker check.

			return is_string( $contents ) && false !== strpos( $contents, self::CONFIG_MARKER );
		}

		/**
		 * Whether another plugin's advanced-cache.php drop-in exists.
		 *
		 * @return bool
		 */
		public function has_foreign_dropin() {
			return is_file( self::dropin_path() ) && ! self::is_our_dropin();
		}

		/**
		 * Whether a file exists and is not ours.
		 *
		 * @return bool
		 */
		public function has_foreign_config() {
			return is_file( self::config_path() ) && ! self::is_our_config();
		}

		// ------------------------------------------------------------------
		// Settings
		// ------------------------------------------------------------------

		/**
		 * Default disk cache settings.
		 *
		 * @return array
		 */
		public function defaults() {
			return array(
				'enabled'                    => 0,
				'lifespan_hours'             => self::DEFAULT_LIFESPAN,
				'mobile_cache'               => 0,
				'excluded_urls'              => '',
				'excluded_cookies'           => '',
				'excluded_user_agents'       => '',
				'serve_without_php'          => 0,
				'serve_without_php_verified' => 0,
				'max_size_mb'                => self::DEFAULT_MAX_SIZE,
				'max_files'                  => self::DEFAULT_MAX_FILES,
			);
		}

		/**
		 * Stored settings merged over defaults.
		 *
		 * @return array
		 */
		public function get_settings() {
			$stored = get_option( self::SETTINGS_OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$out    = wp_parse_args( $stored, $this->defaults() );

			$out['enabled']                    = ! empty( $out['enabled'] ) ? 1 : 0;
			$out['mobile_cache']               = ! empty( $out['mobile_cache'] ) ? 1 : 0;
			$out['serve_without_php']          = ! empty( $out['serve_without_php'] ) ? 1 : 0;
			$out['serve_without_php_verified'] = ! empty( $out['serve_without_php_verified'] ) ? 1 : 0;
			$out['lifespan_hours']             = max( self::MIN_LIFESPAN, min( self::MAX_LIFESPAN, absint( $out['lifespan_hours'] ) ) );
			$out['max_size_mb']                = max( self::MIN_MAX_SIZE, min( self::MAX_MAX_SIZE, absint( $out['max_size_mb'] ) ) );
			$out['max_files']                  = max( self::MIN_MAX_FILES, min( self::MAX_MAX_FILES, absint( $out['max_files'] ) ) );

			foreach ( array( 'excluded_urls', 'excluded_cookies', 'excluded_user_agents' ) as $key ) {
				$out[ $key ] = (string) $out[ $key ];
			}

			return $out;
		}

		/**
		 * Sanitise the Page Cache settings form.
		 *
		 * @param mixed $input Raw input.
		 * @return array
		 */
		public function sanitize_settings( $input ) {
			$input  = is_array( $input ) ? $input : array();
			$stored = $this->get_settings();
			$clean  = $stored;

			$clean['enabled']                    = ! empty( $input['enabled'] ) ? 1 : 0;
			$clean['mobile_cache']               = ! empty( $input['mobile_cache'] ) ? 1 : 0;
			$clean['serve_without_php']          = ! empty( $input['serve_without_php'] ) ? 1 : 0;
			$clean['serve_without_php_verified'] = ! empty( $stored['serve_without_php_verified'] ) && ! empty( $clean['serve_without_php'] ) ? 1 : 0;

			$lifespan                = isset( $input['lifespan_hours'] ) ? absint( $input['lifespan_hours'] ) : self::DEFAULT_LIFESPAN;
			$clean['lifespan_hours'] = max( self::MIN_LIFESPAN, min( self::MAX_LIFESPAN, $lifespan ) );

			$max_size             = isset( $input['max_size_mb'] ) ? absint( $input['max_size_mb'] ) : self::DEFAULT_MAX_SIZE;
			$clean['max_size_mb'] = max( self::MIN_MAX_SIZE, min( self::MAX_MAX_SIZE, $max_size ) );

			$max_files          = isset( $input['max_files'] ) ? absint( $input['max_files'] ) : self::DEFAULT_MAX_FILES;
			$clean['max_files'] = max( self::MIN_MAX_FILES, min( self::MAX_MAX_FILES, $max_files ) );

			foreach ( array( 'excluded_urls', 'excluded_cookies', 'excluded_user_agents' ) as $key ) {
				if ( isset( $input[ $key ] ) ) {
					$clean[ $key ] = sanitize_textarea_field( (string) $input[ $key ] );
				}
			}

			return apply_filters( 'rlcp_disk_cache_settings', $clean, $input );
		}

		/**
		 * Persist settings without changing runtime files.
		 *
		 * @param array $input Raw input.
		 * @return array
		 */
		public function save_settings( array $input ) {
			$clean = $this->sanitize_settings( $input );
			update_option( self::SETTINGS_OPTION, $clean, false );

			return $clean;
		}

		/**
		 * Whether disk cache is enabled in settings and operating.
		 *
		 * @return bool
		 */
		public function is_active() {
			$settings = $this->get_settings();
			$mode     = $this->mode();

			return ! empty( $settings['enabled'] )
				&& RLCP_Cache_Mode::MODE_DISK === $mode['mode']
				&& self::is_our_dropin()
				&& self::is_our_config();
		}

		/**
		 * Whether the enabled checkbox is stored.
		 *
		 * @return bool
		 */
		public function is_enabled_setting() {
			$settings = $this->get_settings();

			return ! empty( $settings['enabled'] );
		}

		/**
		 * Current mode detection.
		 *
		 * @param bool $store Whether to persist it.
		 * @return array
		 */
		public function mode( $store = false ) {
			return RLCP_Cache_Mode::detect( $this->settings, $this->status, $store );
		}

		/**
		 * Refresh and persist the mode, disabling disk cache on conflicts.
		 *
		 * @return void
		 */
		public function maybe_enforce_mode() {
			$mode = $this->mode( true );

			if ( ! empty( $this->get_settings()['enabled'] ) && RLCP_Cache_Mode::MODE_DISK !== $mode['mode'] ) {
				$this->disable();
			}
		}

		/**
		 * Regenerate configuration and purge when main settings change.
		 *
		 * @param mixed $old_value Old value.
		 * @param mixed $value     New value.
		 * @return void
		 */
		public function on_main_settings_updated( $old_value, $value ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Hook signature.
			$this->settings->reset();

			if ( ! $this->is_active() ) {
				return;
			}

			$this->write_config_file();
			$this->refresh_htaccess_rules();
			$this->purge_all( 'settings' );
		}

		/**
		 * Rewrite the managed .htaccess block when exclusions or mobile settings change.
		 *
		 * @return bool
		 */
		public function refresh_htaccess_rules() {
			$settings = $this->get_settings();

			if ( empty( $settings['serve_without_php'] ) || empty( $settings['serve_without_php_verified'] ) ) {
				return false;
			}

			$path = RLCP_Cache_Mode::htaccess_path();

			if ( ! is_file( $path ) || ! is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks .htaccess writability before refreshing the managed block.
				return false;
			}

			$current = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads .htaccess before refreshing the managed block.

			if ( ! is_string( $current ) || false === strpos( $current, self::HTACCESS_START ) ) {
				return false;
			}

			$stripped = $this->strip_htaccess_block( $current );
			$block    = $this->build_htaccess_block();
			$new      = '' === trim( $stripped ) ? $block . "\n" : $block . "\n\n" . ltrim( $stripped, "\r\n" );

			return self::atomic_write( $path, $new, true );
		}

		// ------------------------------------------------------------------
		// Configuration and drop-in generation
		// ------------------------------------------------------------------

		/**
		 * Build the configuration array used by the drop-in.
		 *
		 * @return array
		 */
		public function build_config() {
			$settings = $this->get_settings();
			$home     = home_url( '/' );
			$host     = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );

			$config = array(
				'enabled'              => ! empty( $settings['enabled'] ),
				'cache_dir'            => self::cache_root(),
				'lifespan'             => (int) $settings['lifespan_hours'] * HOUR_IN_SECONDS,
				'mobile_cache'         => ! empty( $settings['mobile_cache'] ),
				'excluded_paths'       => $this->excluded_path_patterns(),
				'excluded_cookies'     => $this->excluded_cookie_prefixes(),
				'excluded_user_agents' => $this->excluded_user_agents(),
				'max_size_bytes'       => (int) $settings['max_size_mb'] * MB_IN_BYTES,
				'max_files'            => (int) $settings['max_files'],
				'site_url'             => $home,
				'site_host'            => $host,
			);

			return apply_filters( 'rlcp_disk_cache_config', $config, $settings );
		}

		/**
		 * Write wp-content/rlcp-config.php.
		 *
		 * @return true|WP_Error
		 */
		public function write_config_file() {
			$config = $this->build_config();
			$export = var_export( $config, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generates the static configuration file.
			$header = "<?php\n/**\n * " . self::CONFIG_MARKER . ".\n *\n * Generated by RL Cache Performance. Do not edit.\n */\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn ";

			if ( ! self::atomic_write( self::config_path(), $header . $export . ";\n" ) ) {
				return new WP_Error( 'rlcp_disk_config_write', __( 'The Disk Cache configuration file could not be written in wp-content.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			return true;
		}

		/**
		 * Write the advanced-cache.php drop-in from the bundled template.
		 *
		 * @return true|WP_Error
		 */
		public function write_dropin() {
			if ( $this->has_foreign_dropin() ) {
				return new WP_Error( 'rlcp_disk_foreign_dropin', __( 'Another plugin already provides wp-content/advanced-cache.php. Disk Cache was not enabled and the existing drop-in was not modified.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$template = RLCP_DIR . 'includes/cache/disk-cache/advanced-cache.php';

			if ( ! is_readable( $template ) ) {
				return new WP_Error( 'rlcp_disk_template_missing', __( 'The bundled Disk Cache drop-in template is missing.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$contents = file_get_contents( $template ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the bundled plugin template.

			if ( false === $contents ) {
				return new WP_Error( 'rlcp_disk_template_read', __( 'The bundled Disk Cache drop-in template could not be read.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$version  = defined( 'RLCP_VERSION' ) ? RLCP_VERSION : '1.3.0';
			$contents = str_replace( '__RLCP_VERSION__', $version, $contents );

			if ( ! self::atomic_write( self::dropin_path(), $contents ) ) {
				return new WP_Error( 'rlcp_disk_dropin_write', __( 'wp-content/advanced-cache.php could not be written.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			return true;
		}

		/**
		 * Create the cache directory and its protection files.
		 *
		 * @return true|WP_Error
		 */
		public function protect_cache_dir() {
			$root = self::cache_root();

			if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
				return new WP_Error( 'rlcp_disk_cache_dir', __( 'The cache directory could not be created under wp-content/cache.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$index = $root . '/index.php';
			if ( ! is_file( $index ) ) {
				self::atomic_write( $index, "<?php\n// Silence is golden.\n" );
			}

			$htaccess = $root . '/.htaccess';
			if ( ! is_file( $htaccess ) ) {
				$rules = "<IfModule mod_authz_core.c>\n<FilesMatch \"^(?!.*\\.(?:html?|gz)$).*$\">\nRequire all denied\n</FilesMatch>\n</IfModule>\n<IfModule !mod_authz_core.c>\n<FilesMatch \"^(?!.*\\.(?:html?|gz)$).*$\">\nOrder allow,deny\nDeny from all\n</FilesMatch>\n</IfModule>\nOptions -Indexes\n";
				self::atomic_write( $htaccess, $rules );
			}

			return true;
		}

		/**
		 * Excluded path regex patterns for the drop-in.
		 *
		 * @return string[]
		 */
		private function excluded_path_patterns() {
			$lines = array_merge(
				$this->split_lines( (string) $this->settings->get( 'rlcp_excluded_paths', '' ) ),
				$this->split_lines( (string) $this->get_settings()['excluded_urls'] )
			);

			$page_ids       = array_map( 'intval', preg_split( '/[\s,]+/', (string) $this->settings->get( 'rlcp_excluded_page_ids', '' ) ) );
			$root_exclusion = false;

			foreach ( array_filter( array_unique( $page_ids ) ) as $page_id ) {
				$link = get_permalink( (int) $page_id );

				if ( ! is_string( $link ) || '' === $link ) {
					continue;
				}

				$path  = (string) wp_parse_url( $link, PHP_URL_PATH );
				$query = (string) wp_parse_url( $link, PHP_URL_QUERY );

				if ( '' === $path ) {
					continue;
				}

				if ( '/' === $path ) {
					// Draft pages and library templates fall back to query-string URLs such as
					// ?page_id=12. Their path is "/", so a prefix pattern would exclude every
					// page. Only a real root permalink (the front page) is excluded, exactly.
					if ( '' === $query ) {
						$root_exclusion = true;
					}
					continue;
				}

				$lines[] = $path;
			}

			$patterns = array();

			foreach ( $lines as $line ) {
				if ( '' === $line || '#' === $line[0] ) {
					continue;
				}

				if ( preg_match( '#^https?://#i', $line ) ) {
					$path = (string) wp_parse_url( $line, PHP_URL_PATH );
					$line = '' !== $path ? $path : $line;
				}

				if ( '' === $line || '/' !== $line[0] ) {
					$line = '/' . ltrim( $line, '/' );
				}

				$parts   = preg_split( '/(\(\.\*\))/', $line, -1, PREG_SPLIT_DELIM_CAPTURE );
				$escaped = '';

				foreach ( (array) $parts as $index => $part ) {
					$escaped .= ( 0 === $index % 2 ) ? preg_quote( $part, '#' ) : '(.*)';
				}

				$patterns[] = '#^' . $escaped . '#i';
			}

			if ( $root_exclusion ) {
				$patterns[] = '#^/$#i';
			}

			$patterns = array_values( array_unique( $patterns ) );

			return array_values( array_filter( (array) apply_filters( 'rlcp_disk_cache_excluded_paths', $patterns ) ) );
		}

		/**
		 * Cookie prefixes that always bypass the disk cache.
		 *
		 * @return string[]
		 */
		private function excluded_cookie_prefixes() {
			$defaults = array(
				'wordpress_logged_in_',
				'wordpress_sec_',
				'wp-postpass_',
				'comment_author_',
				'wp-settings-',
				'woocommerce_',
				'wp_woocommerce_session_',
				'phpsessid',
			);

			$custom = array_map( 'strtolower', $this->split_lines( (string) $this->get_settings()['excluded_cookies'] ) );
			$all    = array_values( array_unique( array_filter( array_merge( $defaults, $custom ) ) ) );

			return array_values( array_filter( (array) apply_filters( 'rlcp_disk_cache_excluded_cookies', $all ) ) );
		}

		/**
		 * User-agent fragments that bypass the disk cache.
		 *
		 * @return string[]
		 */
		private function excluded_user_agents() {
			$custom = array_map( 'strtolower', $this->split_lines( (string) $this->get_settings()['excluded_user_agents'] ) );

			return array_values( array_filter( (array) apply_filters( 'rlcp_disk_cache_excluded_user_agents', $custom ) ) );
		}

		/**
		 * Split a textarea into trimmed non-comment lines.
		 *
		 * @param string $raw Raw text.
		 * @return string[]
		 */
		private function split_lines( $raw ) {
			$lines = array();

			foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
				$line = trim( (string) $line );

				if ( '' !== $line && '#' !== $line[0] ) {
					$lines[] = $line;
				}
			}

			return $lines;
		}

		// ------------------------------------------------------------------
		// WP_CACHE and wp-config.php
		// ------------------------------------------------------------------

		/**
		 * Current wp-config.php WP_CACHE information.
		 *
		 * @return array
		 */
		public function wp_config_info() {
			$path        = RLCP_Cache_Mode::wp_config_path();
			$manual_line = "define( 'WP_CACHE', true );";
			$info        = array(
				'path'        => $path,
				'writable'    => false,
				'readable'    => false,
				'has_define'  => false,
				'value'       => null,
				'manual_line' => $manual_line,
				'constant'    => defined( 'WP_CACHE' ) ? (bool) WP_CACHE : null,
			);

			if ( is_file( $path ) ) {
				$info['readable'] = is_readable( $path );
				$info['writable'] = is_writable( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks wp-config.php writability before a guarded edit.
			} elseif ( is_writable( dirname( $path ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks whether wp-config.php can be created in its directory.
				$info['writable'] = true;
			}

			if ( ! $info['readable'] ) {
				return $info;
			}

			$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads wp-config.php to add or remove WP_CACHE safely.

			if ( ! is_string( $contents ) ) {
				return $info;
			}

			if ( preg_match( "/define\\s*\\(\\s*(['\"])WP_CACHE\\1\\s*,\\s*([^)]+)\\)/i", $contents, $matches ) ) {
				$info['has_define'] = true;
				$value              = strtolower( trim( (string) $matches[2] ) );
				$info['value']      = in_array( $value, array( 'true', '1' ), true ) ? true : ( in_array( $value, array( 'false', '0' ), true ) ? false : null );
			}

			return $info;
		}

		/**
		 * Add or update WP_CACHE in wp-config.php with backup and rollback.
		 *
		 * @return array
		 */
		private function apply_wp_config_constant() {
			$info = $this->wp_config_info();

			if ( ! empty( $info['has_define'] ) && true === $info['value'] ) {
				return array(
					'ok'          => true,
					'message'     => __( 'WP_CACHE is already enabled in wp-config.php; it was left unchanged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'change'      => 'existing',
					'previous'    => '',
					'manual_line' => '',
				);
			}

			if ( empty( $info['writable'] ) || empty( $info['readable'] ) ) {
				return array(
					'ok'          => false,
					'message'     => sprintf(
						/* translators: 1: wp-config.php path, 2: constant line. */
						__( 'wp-config.php is not writable. Add this line to %1$s manually, then enable Disk Cache again: %2$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						$info['path'],
						$info['manual_line']
					),
					'change'      => 'error',
					'previous'    => '',
					'manual_line' => $info['manual_line'],
				);
			}

			$contents = file_get_contents( $info['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads wp-config.php before a guarded edit.

			if ( false === $contents ) {
				return array(
					'ok'          => false,
					'message'     => __( 'wp-config.php could not be read.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'change'      => 'error',
					'previous'    => '',
					'manual_line' => $info['manual_line'],
				);
			}

			$original = $contents;
			$change   = 'added';
			$previous = '';

			if ( preg_match( "/^[ \\t]*define\\s*\\(\\s*['\"]WP_CACHE['\"]\\s*,[^\\r\\n]*/im", $contents, $line_match ) ) {
				$previous = trim( (string) $line_match[0] );
				$contents = preg_replace(
					"/^[ \\t]*define\\s*\\(\\s*['\"]WP_CACHE['\"]\\s*,[^\\r\\n]*/im",
					"define( 'WP_CACHE', true ); // RL Cache Performance",
					$contents,
					1
				);
				$change   = 'modified';
			} else {
				$new_line  = "define( 'WP_CACHE', true ); // Added by RL Cache Performance\n";
				$candidate = str_replace(
					"/* That's all, stop editing! Happy publishing. */",
					$new_line . "/* That's all, stop editing! Happy publishing. */",
					$contents
				);

				if ( $candidate === $contents ) {
					$candidate = preg_replace(
						"/^(require(?:_once)?\\s*\\(?\\s*[^\\r\\n]*wp-settings\\.php[^\\r\\n]*;)/mi",
						$new_line . '$1',
						$contents,
						1
					);
				}

				if ( $candidate === $contents || ! is_string( $candidate ) ) {
					return array(
						'ok'          => false,
						'message'     => sprintf(
							/* translators: 1: wp-config.php path, 2: constant line. */
							__( 'The WP_CACHE line could not be inserted automatically in %1$s. Add this line manually: %2$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							$info['path'],
							$info['manual_line']
						),
						'change'      => 'error',
						'previous'    => '',
						'manual_line' => $info['manual_line'],
					);
				}

				$contents = $candidate;
			}

			if ( ! is_string( $contents ) || ! self::atomic_write( $info['path'], $contents, true ) ) {
				return array(
					'ok'          => false,
					'message'     => __( 'wp-config.php could not be updated. The previous file was kept.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'change'      => 'error',
					'previous'    => '',
					'manual_line' => $info['manual_line'],
				);
			}

			return array(
				'ok'          => true,
				'message'     => __( 'WP_CACHE was enabled in wp-config.php.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'change'      => $change,
				'previous'    => $previous,
				'manual_line' => '',
			);
		}

		/**
		 * Restore the WP_CACHE line we added or changed.
		 *
		 * @return bool
		 */
		private static function remove_wp_config_constant() {
			$runtime = self::runtime();
			$change  = isset( $runtime['wp_config_change'] ) ? (string) $runtime['wp_config_change'] : '';
			$info    = array(
				'path'   => RLCP_Cache_Mode::wp_config_path(),
				'change' => $change,
				'prev'   => isset( $runtime['wp_config_previous'] ) ? (string) $runtime['wp_config_previous'] : '',
			);

			if ( '' === $change || ! is_file( $info['path'] ) || ! is_writable( $info['path'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks wp-config.php writability before restoring the plugin change.
				return false;
			}

			$contents = file_get_contents( $info['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Restores the plugin's wp-config.php change.

			if ( ! is_string( $contents ) ) {
				return false;
			}

			$original = $contents;

			if ( 'added' === $change ) {
				$contents = preg_replace( "/^[ \\t]*define\\s*\\(\\s*['\"]WP_CACHE['\"]\\s*,\\s*true\\s*\\)\\s*;\\s*\\/\\/\\s*Added by RL Cache Performance[^\\r\\n]*\\r?\\n?/mi", '', $contents, 1 );
			} elseif ( 'modified' === $change && preg_match( "/define\\s*\\(\\s*['\"]WP_CACHE['\"]/i", $info['prev'] ) ) {
				$contents = preg_replace(
					"/^[ \\t]*define\\s*\\(\\s*['\"]WP_CACHE['\"]\\s*,\\s*true\\s*\\)\\s*;\\s*\\/\\/\\s*RL Cache Performance[^\\r\\n]*/im",
					$info['prev'],
					$contents,
					1
				);
			} else {
				return false;
			}

			if ( ! is_string( $contents ) || $contents === $original ) {
				return true;
			}

			return self::atomic_write( $info['path'], $contents, true );
		}

		// ------------------------------------------------------------------
		// Enable, disable and self-test
		// ------------------------------------------------------------------

		/**
		 * Enable the Disk Cache with a guest MISS/HIT self-test.
		 *
		 * @return array
		 */
		public function enable() {
			$mode = $this->mode( true );

			if ( RLCP_Cache_Mode::MODE_MULTISITE === $mode['mode'] ) {
				return $this->result( false, __( 'Disk Cache is not supported on multisite in this version.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( RLCP_Cache_Mode::MODE_EXTERNAL === $mode['mode'] ) {
				return $this->result( false, RLCP_Cache_Mode::mode_sentence( $mode ) );
			}

			if ( RLCP_Cache_Mode::MODE_NGINX === $mode['mode'] ) {
				return $this->result( false, __( 'Your site is using the cPanel NGINX server cache. Disk Cache stays off so the two caches never run together.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( $this->has_foreign_dropin() ) {
				return $this->result( false, __( 'Another plugin already provides wp-content/advanced-cache.php. The existing drop-in was left untouched and Disk Cache was not enabled.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( $this->has_foreign_config() ) {
				return $this->result( false, __( 'wp-content/rlcp-config.php already exists and was not created by RL Cache Performance. It was left untouched.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$settings                               = $this->get_settings();
			$settings['enabled']                    = 1;
			$settings['serve_without_php']          = 0;
			$settings['serve_without_php_verified'] = 0;
			update_option( self::SETTINGS_OPTION, $settings, false );

			$config_result = $this->write_config_file();

			if ( is_wp_error( $config_result ) ) {
				$this->disable();
				return $this->result( false, $config_result->get_error_message() );
			}

			$protect = $this->protect_cache_dir();

			if ( is_wp_error( $protect ) ) {
				$this->disable();
				return $this->result( false, $protect->get_error_message() );
			}

			$dropin = $this->write_dropin();

			if ( is_wp_error( $dropin ) ) {
				$this->disable();
				return $this->result( false, $dropin->get_error_message() );
			}

			$wp_config = $this->apply_wp_config_constant();

			if ( empty( $wp_config['ok'] ) ) {
				$this->disable();
				return $this->result(
					false,
					(string) $wp_config['message'],
					array(
						__( 'Manual line', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $wp_config['manual_line'],
					)
				);
			}

			$runtime                       = self::runtime();
			$runtime['wp_config_change']   = (string) $wp_config['change'];
			$runtime['wp_config_previous'] = (string) $wp_config['previous'];
			$runtime['enabled_at']         = time();
			update_option( self::RUNTIME_OPTION, $runtime, false );

			$test = $this->run_self_test();

			if ( empty( $test['pass'] ) ) {
				$this->disable();
				return $this->result(
					false,
					sprintf(
						/* translators: %s: self-test failure reason. */
						__( 'Disk Cache self-test failed and was rolled back: %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						(string) $test['message']
					),
					array(
						__( 'First request', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => (string) $test['first'],
						__( 'Second request', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $test['second'],
					)
				);
			}

			$settings            = $this->get_settings();
			$settings['enabled'] = 1;
			update_option( self::SETTINGS_OPTION, $settings, false );

			return $this->result(
				true,
				__( 'Disk Cache enabled. The self-test received MISS then HIT for a guest request.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				array(
					__( 'First request', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => (string) $test['first'],
					__( 'Second request', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $test['second'],
				)
			);
		}

		/**
		 * Disable Disk Cache and remove all runtime files.
		 *
		 * @return array
		 */
		public function disable() {
			self::cleanup_artifacts();
			self::delete_cache_dir();

			$settings                               = $this->get_settings();
			$settings['enabled']                    = 0;
			$settings['serve_without_php']          = 0;
			$settings['serve_without_php_verified'] = 0;
			update_option( self::SETTINGS_OPTION, $settings, false );

			return $this->result( true, __( 'Disk Cache disabled and cached files were removed.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
		}

		/**
		 * Run the guest MISS/HIT self-test.
		 *
		 * @param bool $expect_static Whether to require .htaccess static serving.
		 * @return array
		 */
		public function run_self_test( $expect_static = false ) {
			$this->empty_cache_dir();

			$url    = home_url( '/' );
			$first  = $this->guest_request( $url );
			$second = $this->guest_request( $url );

			$first_status  = strtoupper( (string) $first['status'] );
			$second_status = strtoupper( (string) $second['status'] );
			$pass          = 200 === (int) $first['code'] && 200 === (int) $second['code'] && 'MISS' === $first_status && 'HIT' === $second_status;

			if ( $pass && $expect_static && 'static' !== strtolower( (string) $second['mode'] ) ) {
				$pass = false;
			}

			$message = '';

			if ( $pass ) {
				$message = $expect_static
					? __( 'MISS then HIT confirmed with Apache/LiteSpeed static serving.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
					: __( 'MISS then HIT confirmed.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( '' !== (string) $first['error'] ) {
					$message = (string) $first['error'];
			} elseif ( 'MISS' !== $first_status || 'HIT' !== $second_status ) {
				$message = sprintf(
					/* translators: 1: first X-RL-Cache status, 2: second X-RL-Cache status. */
					__( 'Expected X-RL-Cache MISS then HIT, received %1$s then %2$s.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'' !== $first_status ? $first_status : __( 'no header', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'' !== $second_status ? $second_status : __( 'no header', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
				);
			} elseif ( $expect_static ) {
				$message = __( 'The second request was served by PHP instead of the .htaccess static rules.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} else {
				$message = __( 'The self-test requests did not return HTTP 200.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			$result = array(
				'pass'        => $pass,
				'message'     => $message,
				'first'       => '' !== $first_status ? $first_status : __( 'no header', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'second'      => '' !== $second_status ? $second_status : __( 'no header', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'first_code'  => (int) $first['code'],
				'second_code' => (int) $second['code'],
				'static'      => 'static' === strtolower( (string) $second['mode'] ),
				'checked_at'  => time(),
			);

			update_option( self::LAST_TEST_OPTION, $result, false );

			return $result;
		}

		/**
		 * Last stored self-test result.
		 *
		 * @return array
		 */
		public function last_test() {
			$test = get_option( self::LAST_TEST_OPTION, array() );

			return is_array( $test ) ? $test : array();
		}

		/**
		 * Make one guest request for the self-test.
		 *
		 * @param string $url URL.
		 * @return array
		 */
		private function guest_request( $url ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 15,
					'redirection' => 0,
					'sslverify'   => true,
					'blocking'    => true,
					'cookies'     => array(),
					'user-agent'  => self::SELFTEST_UA,
					'headers'     => array(
						'Accept' => 'text/html,application/xhtml+xml',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				return array(
					'code'   => 0,
					'status' => '',
					'mode'   => '',
					'error'  => $response->get_error_message(),
				);
			}

			$status = wp_remote_retrieve_header( $response, 'x-rl-cache' );
			$mode   = wp_remote_retrieve_header( $response, 'x-rl-cache-mode' );

			if ( is_array( $status ) ) {
				$status = reset( $status );
			}

			if ( is_array( $mode ) ) {
				$mode = reset( $mode );
			}

			return array(
				'code'   => (int) wp_remote_retrieve_response_code( $response ),
				'status' => strtoupper( trim( (string) $status ) ),
				'mode'   => strtolower( trim( (string) $mode ) ),
				'error'  => '',
			);
		}

		// ------------------------------------------------------------------
		// Purge integration
		// ------------------------------------------------------------------

		/**
		 * Purge all cached disk files.
		 *
		 * @param string $reason Reason slug.
		 * @return int Number of HTML pages removed (approximate).
		 */
		public function purge_all( $reason = 'manual' ) {
			$count = $this->empty_cache_dir();
			$this->record_last_purge( $reason, true, array(), $count );

			return $count;
		}

		/**
		 * Purge one URL (desktop and mobile variants).
		 *
		 * @param string $url    URL.
		 * @param string $reason Reason slug.
		 * @return int Number of files removed.
		 */
		public function purge_url( $url, $reason = 'manual' ) {
			$urls  = array( (string) $url );
			$count = $this->delete_url_files( $urls );
			$this->record_last_purge( $reason, false, array_values( array_unique( array_map( 'strval', $urls ) ) ), $count );

			return $count;
		}

		/**
		 * Purge multiple URLs.
		 *
		 * @param string[] $urls   URLs.
		 * @param string   $reason Reason slug.
		 * @return int Number of files removed.
		 */
		public function purge_urls( array $urls, $reason = 'manual' ) {
			$clean = array();

			foreach ( $urls as $url ) {
				$url = esc_url_raw( (string) $url );

				if ( '' !== $url ) {
					$clean[] = $url;
				}
			}

			$clean = array_values( array_unique( $clean ) );
			$count = $this->delete_url_files( $clean );
			$this->record_last_purge( $reason, false, $clean, $count );

			return $count;
		}

		/**
		 * List the cached pages, most recently cached first.
		 *
		 * Mirrors the directory layout written by the advanced-cache drop-in:
		 * <cache root>/<host>/<path segments>/index.html, with an optional
		 * mobile/index.html variant when mobile caching is enabled.
		 *
		 * @param int $limit Maximum entries to return; 0 returns every cached page.
		 * @return array[] Each entry: relative, host, path, url, mobile, size, size_human, cached_at, expired.
		 */
		public function cached_pages( $limit = 100 ) {
			$root   = self::cache_root();
			$limit  = max( 0, (int) $limit );
			$pages  = array();
			$scheme = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
			$scheme = '' !== $scheme ? $scheme : 'https';

			if ( ! is_dir( $root ) ) {
				return array();
			}

			$settings = $this->get_settings();
			$lifespan = max( 1, (int) $settings['lifespan_hours'] ) * HOUR_IN_SECONDS;
			$now      = time();

			try {
				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
				);

				foreach ( $iterator as $file ) {
					if ( ! $file->isFile() || $file->isLink() ) {
						continue;
					}

					if ( 'index.html' !== strtolower( (string) $file->getFilename() ) ) {
						continue;
					}

					$absolute = str_replace( '\\', '/', (string) $file->getPathname() );
					$relative = (string) substr( $absolute, strlen( $root ) + 1 );
					$parts    = explode( '/', $relative );

					if ( count( $parts ) < 2 ) {
						continue;
					}

					$host = (string) array_shift( $parts );
					array_pop( $parts );

					$mobile = false;

					if ( ! empty( $parts ) && 'mobile' === end( $parts ) ) {
						$mobile = true;
						array_pop( $parts );
					}

					$path  = '/' . ( ! empty( $parts ) ? implode( '/', $parts ) . '/' : '' );
					$mtime = (int) $file->getMTime();
					$size  = (int) $file->getSize();
					$gz    = is_file( $absolute . '.gz' ) ? (int) filesize( $absolute . '.gz' ) : 0;

					$pages[] = array(
						'relative'   => $relative,
						'host'       => $host,
						'path'       => $path,
						'url'        => $scheme . '://' . $host . $path,
						'mobile'     => $mobile,
						'size'       => $size,
						'size_total' => $size + $gz,
						'size_human' => size_format( $size + $gz ),
						'cached_at'  => $mtime,
						'expired'    => ( $now - $mtime ) > $lifespan,
					);
				}
			} catch ( Exception $e ) {
				return array();
			}

			usort(
				$pages,
				function ( $a, $b ) {
					return $b['cached_at'] <=> $a['cached_at'];
				}
			);

			if ( $limit > 0 && count( $pages ) > $limit ) {
				$pages = array_slice( $pages, 0, $limit );
			}

			return $pages;
		}

		/**
		 * Query the cached pages with optional search, sorting and pagination.
		 *
		 * @param array $args {
		 *     Optional. Query arguments.
		 *
		 *     @type int    $page     Current page, 1-based. Default 1.
		 *     @type int    $per_page Entries per page (1-200). Default 25.
		 *     @type string $orderby  path|cached_at|size. Default cached_at.
		 *     @type string $order    asc|desc. Default desc.
		 *     @type string $search   Case-insensitive host and path filter. Default ''.
		 * }
		 * @return array { items: array[], total: int, filtered: int, pages: int, page: int, per_page: int, orderby: string, order: string, search: string }
		 */
		public function query_cached_pages( $args = array() ) {
			$args = wp_parse_args(
				$args,
				array(
					'page'     => 1,
					'per_page' => 25,
					'orderby'  => 'cached_at',
					'order'    => 'desc',
					'search'   => '',
				)
			);

			$per_page = max( 1, min( 200, (int) $args['per_page'] ) );
			$page     = max( 1, (int) $args['page'] );
			$orderby  = in_array( $args['orderby'], array( 'path', 'cached_at', 'size' ), true ) ? (string) $args['orderby'] : 'cached_at';
			$order    = 'asc' === strtolower( (string) $args['order'] ) ? 'asc' : 'desc';
			$search   = trim( (string) $args['search'] );

			$all   = $this->cached_pages( 0 );
			$total = count( $all );

			if ( '' !== $search ) {
				$needle = strtolower( $search );
				$all    = array_values(
					array_filter(
						$all,
						function ( $entry ) use ( $needle ) {
							return false !== strpos( strtolower( $entry['host'] . $entry['path'] ), $needle );
						}
					)
				);
			}

			usort(
				$all,
				function ( $a, $b ) use ( $orderby, $order ) {
					$cmp = 0;

					if ( 'path' === $orderby ) {
						$cmp = strcasecmp( $a['host'] . $a['path'], $b['host'] . $b['path'] );
					} elseif ( 'size' === $orderby ) {
						$cmp = (int) $a['size_total'] <=> (int) $b['size_total'];
					} else {
						$cmp = (int) $a['cached_at'] <=> (int) $b['cached_at'];
					}

					if ( 0 === $cmp ) {
						$cmp = strcasecmp( $a['host'] . $a['path'], $b['host'] . $b['path'] );
					}

					return 'asc' === $order ? $cmp : -$cmp;
				}
			);

			$filtered = count( $all );
			$pages    = max( 1, (int) ceil( $filtered / $per_page ) );
			$page     = min( $page, $pages );
			$items    = array_slice( $all, ( $page - 1 ) * $per_page, $per_page );

			return array(
				'items'    => $items,
				'total'    => $total,
				'filtered' => $filtered,
				'pages'    => $pages,
				'page'     => $page,
				'per_page' => $per_page,
				'orderby'  => $orderby,
				'order'    => $order,
				'search'   => $search,
			);
		}

		/**
		 * Delete one cached page by its path relative to the cache root.
		 *
		 * @param string $relative Relative path, for example example.com/about/index.html.
		 * @param string $reason   Reason slug.
		 * @return array { removed: int, url: string }
		 */
		public function purge_cached_page( $relative, $reason = 'manual' ) {
			$relative = str_replace( '\\', '/', trim( (string) $relative ) );
			$removed  = 0;
			$result   = array(
				'removed' => 0,
				'url'     => '',
			);

			if ( 1 !== preg_match( '#^[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*/index\.html$#', $relative ) || false !== strpos( $relative, '..' ) ) {
				return $result;
			}

			$root = str_replace( '\\', '/', self::cache_root() );
			$file = $root . '/' . $relative;

			if ( is_file( $file ) && ! is_link( $file ) ) {
				if ( @unlink( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes a generated cache file inside the plugin cache directory.
					++$removed;
				}

				if ( is_file( $file . '.gz' ) && @unlink( $file . '.gz' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the gzip copy of a generated cache file inside the plugin cache directory.
					++$removed;
				}
			}

			$parts = explode( '/', $relative );
			array_pop( $parts );
			$host = (string) array_shift( $parts );

			if ( ! empty( $parts ) && 'mobile' === end( $parts ) ) {
				array_pop( $parts );
			}

			$scheme = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME );
			$scheme = '' !== $scheme ? $scheme : 'https';
			$url    = $scheme . '://' . $host . '/' . ( ! empty( $parts ) ? implode( '/', $parts ) . '/' : '' );

			if ( $removed > 0 ) {
				$state = $root . '/.rlcp-state.json';

				if ( is_file( $state ) ) {
					@unlink( $state ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Resets the approximate cache counter after a targeted purge.
				}
			}

			$this->record_last_purge( $reason, false, $removed > 0 ? array( $url ) : array(), $removed );

			return array(
				'removed' => $removed,
				'url'     => $url,
			);
		}

		/**
		 * Purge Disk Cache for purge contexts.
		 *
		 * @param string $reason   Reason slug.
		 * @param array  $contexts Purge contexts.
		 * @return array
		 */
		public function purge_for_contexts( $reason, array $contexts ) {
			if ( ! $this->is_active() ) {
				return array(
					'ok'          => false,
					'error_class' => 'disk_cache_disabled',
					'http_code'   => 0,
					'message'     => __( 'Disk Cache is not active, so nothing was purged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'body'        => '',
					'duration_ms' => 0,
				);
			}

			$started = microtime( true );
			$target  = $this->urls_from_contexts( $contexts );

			if ( ! empty( $target['full'] ) ) {
				$count = $this->purge_all( (string) $reason );
				$text  = __( 'Disk cache cleared completely.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} else {
				$count = $this->purge_urls( $target['urls'], (string) $reason );
				$text  = sprintf(
					/* translators: 1: number of URLs, 2: number of files. */
					__( 'Disk cache cleared for %1$d URL(s) (%2$d file(s)).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					count( $target['urls'] ),
					$count
				);
			}

			return array(
				'ok'          => true,
				'error_class' => '',
				'http_code'   => 0,
				'message'     => $text,
				'body'        => '',
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			);
		}

		/**
		 * Resolve purge contexts into full or targeted URLs.
		 *
		 * @param array $contexts Contexts.
		 * @return array { full: bool, urls: string[] }
		 */
		public function urls_from_contexts( array $contexts ) {
			if ( empty( $contexts ) ) {
				return array(
					'full' => true,
					'urls' => array(),
				);
			}

			$urls = array( home_url( '/' ) );
			$full = false;

			foreach ( $contexts as $context ) {
				if ( ! is_array( $context ) ) {
					$full = true;
					break;
				}

				if ( isset( $context['context'] ) && is_array( $context['context'] ) ) {
					$context = $context['context'];
				}

				$handled = false;

				if ( ! empty( $context['post']['id'] ) ) {
					$this->append_post_urls( (int) $context['post']['id'], $urls );
					$handled = true;
				}

				if ( ! empty( $context['object_id'] ) ) {
					$object_id = (int) $context['object_id'];

					if ( get_post( $object_id ) ) {
						$this->append_post_urls( $object_id, $urls );
						$handled = true;
					}
				}

				if ( ! empty( $context['term_id'] ) ) {
					$taxonomy  = ! empty( $context['taxonomy'] ) ? sanitize_key( (string) $context['taxonomy'] ) : '';
					$term_link = get_term_link( (int) $context['term_id'], '' !== $taxonomy ? $taxonomy : '' );

					if ( ! is_wp_error( $term_link ) && is_string( $term_link ) ) {
						$urls[]  = $term_link;
						$handled = true;
					}
				}

				if ( ! empty( $context['comment_id'] ) ) {
					$comment = get_comment( (int) $context['comment_id'] );

					if ( $comment && ! empty( $comment->comment_post_ID ) ) {
						$this->append_post_urls( (int) $comment->comment_post_ID, $urls );
						$handled = true;
					}
				}

				if ( ! $handled ) {
					$full = true;
					break;
				}
			}

			$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
			$unique    = array();

			if ( ! $full ) {
				foreach ( $urls as $url ) {
					$url  = esc_url_raw( (string) $url );
					$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

					if ( '' !== $url && $host === $home_host ) {
						$unique[ $url ] = $url;
					}
				}
			}

			return array(
				'full' => $full,
				'urls' => array_values( $unique ),
			);
		}

		/**
		 * Append a post, its archives and taxonomy URLs.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $urls    URL list.
		 * @return void
		 */
		private function append_post_urls( $post_id, array &$urls ) {
			$post = get_post( $post_id );

			if ( ! $post ) {
				return;
			}

			if ( 'revision' === $post->post_type ) {
				$parent = wp_get_post_parent_id( $post_id );

				if ( $parent ) {
					$post_id = (int) $parent;
					$post    = get_post( $post_id );
				}
			}

			if ( ! $post ) {
				return;
			}

			$permalink = get_permalink( $post_id );

			if ( is_string( $permalink ) && '' !== $permalink ) {
				$urls[] = $permalink;
			}

			$archive = get_post_type_archive_link( $post->post_type );

			if ( is_string( $archive ) && '' !== $archive ) {
				$urls[] = $archive;
			}

			if ( 'product' === $post->post_type && function_exists( 'wc_get_page_id' ) ) {
				$shop_id = (int) wc_get_page_id( 'shop' );

				if ( $shop_id > 0 ) {
					$shop_url = get_permalink( $shop_id );

					if ( is_string( $shop_url ) && '' !== $shop_url ) {
						$urls[] = $shop_url;
					}
				}
			}

			$taxonomies = get_object_taxonomies( $post->post_type, 'names' );

			foreach ( $taxonomies as $taxonomy ) {
				$terms = get_the_terms( $post_id, $taxonomy );

				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						$term_link = get_term_link( $term );

						if ( ! is_wp_error( $term_link ) && is_string( $term_link ) ) {
							$urls[] = $term_link;
						}
					}
				}
			}

			$author = get_userdata( (int) $post->post_author );

			if ( $author ) {
				$author_url = get_author_posts_url( (int) $author->ID );

				if ( is_string( $author_url ) && '' !== $author_url ) {
					$urls[] = $author_url;
				}
			}
		}

		/**
		 * Delete cache files for URLs.
		 *
		 * @param string[] $urls URLs.
		 * @return int
		 */
		private function delete_url_files( array $urls ) {
			$deleted = 0;
			$root    = self::cache_root();
			$home    = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );

			foreach ( $urls as $url ) {
				$parts = wp_parse_url( (string) $url );
				$host  = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';

				if ( '' === $host || $host !== $home ) {
					continue;
				}

				$path     = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
				$segments = array();

				foreach ( explode( '/', trim( rawurldecode( $path ), '/' ) ) as $segment ) {
					if ( '' === $segment || '.' === $segment || '..' === $segment ) {
						continue;
					}

					$segment = preg_replace( '/[^A-Za-z0-9._~-]/', '_', $segment );

					if ( '' !== $segment ) {
						$segments[] = $segment;
					}
				}

				$dir = $root . '/' . $host;

				if ( ! empty( $segments ) ) {
					$dir .= '/' . implode( '/', $segments );
				}

				foreach ( array( $dir . '/index.html', $dir . '/index.html.gz', $dir . '/mobile/index.html', $dir . '/mobile/index.html.gz' ) as $file ) {
					if ( is_file( $file ) ) {
						if ( @unlink( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes a generated cache file inside the plugin cache directory.
							++$deleted;
						}
					}
				}
			}

			if ( $deleted > 0 ) {
				$state = $root . '/.rlcp-state.json';

				if ( is_file( $state ) ) {
					@unlink( $state ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Resets the approximate cache counter after targeted purges.
				}
			}

			return $deleted;
		}

		/**
		 * Delete all children of the cache directory, keeping protection files.
		 *
		 * @return int Number of HTML files removed.
		 */
		private function empty_cache_dir() {
			$root = self::cache_root();

			if ( ! is_dir( $root ) ) {
				$this->protect_cache_dir();
				return 0;
			}

			$count = 0;
			$items = scandir( $root );

			if ( ! is_array( $items ) ) {
				return 0;
			}

			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item || 'index.php' === $item || '.htaccess' === $item ) {
					continue;
				}

				$path = $root . '/' . $item;

				if ( is_link( $path ) ) {
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes symlinks without traversing them.
					continue;
				}

				if ( is_dir( $path ) ) {
					$count += self::delete_directory( $path );
				} elseif ( is_file( $path ) ) {
					if ( preg_match( '/\.html$/i', $item ) ) {
						++$count;
					}
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes generated cache files.
				}
			}

			$this->protect_cache_dir();

			return $count;
		}

		/**
		 * Recursively delete a cache subdirectory.
		 *
		 * @param string $dir Directory.
		 * @return int HTML files removed.
		 */
		private static function delete_directory( $dir ) {
			if ( is_link( $dir ) || ! is_dir( $dir ) ) {
				return 0;
			}

			$count = 0;
			$items = scandir( $dir );

			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					if ( '.' === $item || '..' === $item ) {
						continue;
					}

					$path = $dir . '/' . $item;

					if ( is_link( $path ) ) {
						@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes symlinks without traversing them.
					} elseif ( is_dir( $path ) ) {
						$count += self::delete_directory( $path );
					} elseif ( is_file( $path ) ) {
						if ( preg_match( '/\.html$/i', $item ) ) {
							++$count;
						}
						@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes generated cache files.
					}
				}
			}

			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an empty cache subdirectory.

			return $count;
		}

		/**
		 * Delete the whole cache directory on disable/deactivation/uninstall.
		 *
		 * @return void
		 */
		private static function delete_cache_dir() {
			$root = self::cache_root();

			if ( is_link( $root ) ) {
				@unlink( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes a symlink without traversing it.
				return;
			}

			if ( is_dir( $root ) ) {
				self::delete_directory( $root );
			}
		}

		/**
		 * Record the last purge for the Page Cache screen.
		 *
		 * @param string   $reason Reason slug.
		 * @param bool     $full   Whether it was a full purge.
		 * @param string[] $urls   Purged URLs.
		 * @param int      $count  Number of files removed.
		 * @return void
		 */
		private function record_last_purge( $reason, $full, array $urls, $count ) {
			$user = wp_get_current_user();

			update_option(
				self::LAST_PURGE_OPTION,
				array(
					'timestamp'  => time(),
					'reason'     => sanitize_key( (string) $reason ),
					'full'       => (bool) $full,
					'count'      => (int) $count,
					'urls'       => array_slice( $urls, 0, 20 ),
					'user_id'    => (int) get_current_user_id(),
					'user_login' => $user && $user->exists() ? sanitize_user( (string) $user->user_login ) : '',
				),
				false
			);
		}

		/**
		 * Last purge record.
		 *
		 * @return array
		 */
		public function last_purge() {
			$last = get_option( self::LAST_PURGE_OPTION, array() );

			return is_array( $last ) ? $last : array();
		}

		// ------------------------------------------------------------------
		// Apache/LiteSpeed static serving
		// ------------------------------------------------------------------

		/**
		 * Whether .htaccess static serving can be enabled.
		 *
		 * @return true|WP_Error
		 */
		public function serve_without_php_allowed() {
			$server = RLCP_Cache_Mode::detect_server();

			if ( ! RLCP_Cache_Mode::server_supports_htaccess( $server ) ) {
				return new WP_Error( 'rlcp_htaccess_server', __( 'Serve without PHP is available on Apache and LiteSpeed only.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( ! RLCP_Cache_Mode::htaccess_writable() ) {
				return new WP_Error( 'rlcp_htaccess_not_writable', __( 'The site .htaccess file is not writable.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			return true;
		}

		/**
		 * Add .htaccess rules and run a static-serving self-test.
		 *
		 * @return array
		 */
		public function enable_serve_without_php() {
			if ( ! $this->is_active() ) {
				return $this->result( false, __( 'Enable Disk Cache first, then enable Serve without PHP.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$allowed = $this->serve_without_php_allowed();

			if ( is_wp_error( $allowed ) ) {
				return $this->result( false, $allowed->get_error_message() );
			}

			$path        = RLCP_Cache_Mode::htaccess_path();
			$had_file    = is_file( $path );
			$original    = $had_file ? file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads .htaccess before adding the managed block.
			$original    = is_string( $original ) ? $original : '';
			$current     = $this->strip_htaccess_block( $original );
			$block       = $this->build_htaccess_block();
			$new_content = '' === trim( $current ) ? $block . "\n" : $block . "\n\n" . ltrim( $current, "\r\n" );

			if ( ! self::atomic_write( $path, $new_content, true ) ) {
				return $this->result( false, __( 'The .htaccess rules could not be written. The file was left unchanged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$runtime                     = self::runtime();
			$runtime['htaccess_created'] = $had_file ? 0 : 1;
			update_option( self::RUNTIME_OPTION, $runtime, false );

			$test = $this->run_self_test( true );

			if ( empty( $test['pass'] ) ) {
				$this->restore_htaccess( $had_file, $original );
				$settings                               = $this->get_settings();
				$settings['serve_without_php']          = 0;
				$settings['serve_without_php_verified'] = 0;
				update_option( self::SETTINGS_OPTION, $settings, false );

				return $this->result(
					false,
					sprintf(
						/* translators: %s: self-test failure reason. */
						__( 'Serve without PHP self-test failed and the .htaccess rules were rolled back: %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						(string) $test['message']
					),
					array(
						__( 'First request', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => (string) $test['first'],
						__( 'Second request', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $test['second'],
					)
				);
			}

			$settings                               = $this->get_settings();
			$settings['serve_without_php']          = 1;
			$settings['serve_without_php_verified'] = 1;
			update_option( self::SETTINGS_OPTION, $settings, false );

			return $this->result(
				true,
				__( 'Serve without PHP enabled. The self-test confirmed Apache/LiteSpeed served the cached HTML directly.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				array(
					__( 'First request', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => (string) $test['first'],
					__( 'Second request', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $test['second'],
				)
			);
		}

		/**
		 * Remove the managed .htaccess block.
		 *
		 * @return array
		 */
		public function disable_serve_without_php() {
			$path     = RLCP_Cache_Mode::htaccess_path();
			$had_file = is_file( $path );

			if ( $had_file ) {
				$original = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads .htaccess before removing the managed block.
				$current  = is_string( $original ) ? $this->strip_htaccess_block( $original ) : '';
				$runtime  = self::runtime();

				if ( '' === trim( $current ) && ! empty( $runtime['htaccess_created'] ) ) {
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the .htaccess file we created when it has no other rules.
				} elseif ( $current !== $original && ! self::atomic_write( $path, $current, true ) ) {
					return $this->result( false, __( 'The .htaccess rules could not be removed. Check file permissions and try again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				}
			}

			$runtime                     = self::runtime();
			$runtime['htaccess_created'] = 0;
			update_option( self::RUNTIME_OPTION, $runtime, false );

			$settings                               = $this->get_settings();
			$settings['serve_without_php']          = 0;
			$settings['serve_without_php_verified'] = 0;
			update_option( self::SETTINGS_OPTION, $settings, false );

			return $this->result( true, __( 'Serve without PHP disabled and the managed .htaccess rules were removed.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
		}

		/**
		 * Restore .htaccess to its previous state.
		 *
		 * @param bool   $had_file Whether the file existed.
		 * @param string $original Original contents.
		 * @return void
		 */
		private function restore_htaccess( $had_file, $original ) {
			$path = RLCP_Cache_Mode::htaccess_path();

			if ( ! $had_file ) {
				if ( is_file( $path ) ) {
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the .htaccess file created by the failed enable attempt.
				}
				return;
			}

			self::atomic_write( $path, (string) $original, true );
		}

		/**
		 * Remove the managed .htaccess block from a string.
		 *
		 * @param string $contents Contents.
		 * @return string
		 */
		private function strip_htaccess_block( $contents ) {
			$contents = (string) $contents;

			if ( false === strpos( $contents, self::HTACCESS_START ) ) {
				return $contents;
			}

			$pattern = '/\s*' . preg_quote( self::HTACCESS_START, '/' ) . '\b.*?' . preg_quote( self::HTACCESS_END, '/' ) . '\b[^\n]*\n?/s';
			$cleaned = preg_replace( $pattern, "\n", $contents );

			return is_string( $cleaned ) ? ltrim( $cleaned, "\r\n" ) : $contents;
		}

		/**
		 * Build the managed .htaccess block for the current site.
		 *
		 * @return string
		 */
		private function build_htaccess_block() {
			$home       = home_url( '/' );
			$host       = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
			$scheme     = strtolower( (string) wp_parse_url( $home, PHP_URL_SCHEME ) );
			$cache_dir  = self::cache_root();
			$home_path  = function_exists( 'get_home_path' ) ? rtrim( wp_normalize_path( get_home_path() ), '/' ) : rtrim( wp_normalize_path( ABSPATH ), '/' );
			$cache_norm = wp_normalize_path( $cache_dir );
			$relative   = '';

			if ( 0 === strpos( $cache_norm, $home_path . '/' ) ) {
				$relative = trim( substr( $cache_norm, strlen( $home_path ) ), '/' );
			} else {
				$relative = trim( $cache_norm, '/' );
			}

			$doc_prefix = 0 === strpos( $relative, '/' ) ? $relative : '%{DOCUMENT_ROOT}/' . $relative;
			$host_dir   = preg_replace( '/[^a-z0-9.-]/', '', $host );
			$settings   = $this->get_settings();
			$config     = $this->build_config();
			$lines      = array();
			$lines[]    = self::HTACCESS_START;
			$lines[]    = '<IfModule mod_rewrite.c>';
			$lines[]    = 'RewriteEngine On';
			$lines[]    = 'RewriteCond %{REQUEST_METHOD} !^(GET|HEAD)$ [NC]';
			$lines[]    = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			$lines[]    = 'RewriteCond %{QUERY_STRING} !^$';
			$lines[]    = 'RewriteRule ^ - [E=rlcp_bypass:1]';

			$cookie_patterns = array_map(
				function ( $prefix ) {
					return preg_quote( (string) $prefix, '' );
				},
				$config['excluded_cookies']
			);

			if ( ! empty( $cookie_patterns ) ) {
				$lines[] = 'RewriteCond %{HTTP_COOKIE} (?:' . implode( '|', $cookie_patterns ) . ') [NC]';
				$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			}

			$agent_patterns = array_map(
				function ( $agent ) {
					return str_replace( ' ', '\\s+', preg_quote( (string) $agent, '' ) );
				},
				$config['excluded_user_agents']
			);

			if ( ! empty( $agent_patterns ) ) {
				$lines[] = 'RewriteCond %{HTTP_USER_AGENT} (?:' . implode( '|', $agent_patterns ) . ') [NC]';
				$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			}

			$path_patterns = array_map(
				function ( $pattern ) {
					$pattern = preg_replace( '/^#\^/', '', (string) $pattern );
					return preg_replace( '/#i?$/', '', $pattern );
				},
				$config['excluded_paths']
			);

			if ( ! empty( $path_patterns ) ) {
				$lines[] = 'RewriteCond %{REQUEST_URI} (?:' . implode( '|', $path_patterns ) . ') [NC]';
				$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			}

			if ( 'https' === $scheme ) {
				$lines[] = 'RewriteCond %{HTTPS} !=on';
				$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			} else {
				$lines[] = 'RewriteCond %{HTTPS} =on';
				$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			}

			$lines[] = 'RewriteCond %{REQUEST_URI} ^/(?:wp-admin|wp-login\\.php|wp-json|wp-content|wp-includes|xmlrpc\\.php|wp-cron\\.php|feed)(?:/|$) [NC]';
			$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			$lines[] = 'RewriteCond %{REQUEST_URI} /(?:feed|comments/feed)/?$ [NC]';
			$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';
			$lines[] = 'RewriteCond %{HTTP_HOST} !^' . preg_quote( $host, '' ) . '(?::\\d+)?$ [NC]';
			$lines[] = 'RewriteRule ^ - [E=rlcp_bypass:1]';

			$mobile_regex = '(?:mobile|android|iphone|ipad|ipod|blackberry|iemobile|opera\\s+mini|windows\\s+phone|webos)';
			$desktop_cond = '';
			$cache_prefix = $doc_prefix . '/' . $host_dir;
			$cache_path   = $relative . '/' . $host_dir;

			if ( ! empty( $settings['mobile_cache'] ) ) {
				$lines[]      = 'RewriteCond %{ENV:rlcp_bypass} !=1';
				$lines[]      = 'RewriteCond %{HTTP_USER_AGENT} ' . $mobile_regex . ' [NC]';
				$lines[]      = 'RewriteCond ' . $cache_prefix . '/mobile/index.html -f';
				$lines[]      = 'RewriteRule ^$ ' . $cache_path . '/mobile/index.html [L,E=rlcp_cache_hit:1]';
				$lines[]      = 'RewriteCond %{ENV:rlcp_bypass} !=1';
				$lines[]      = 'RewriteCond %{HTTP_USER_AGENT} ' . $mobile_regex . ' [NC]';
				$lines[]      = 'RewriteCond %{REQUEST_URI} ^/(.+?)/?$';
				$lines[]      = 'RewriteCond ' . $cache_prefix . '/%1/mobile/index.html -f';
				$lines[]      = 'RewriteRule ^ ' . $cache_path . '/%1/mobile/index.html [L,E=rlcp_cache_hit:1]';
				$desktop_cond = 'RewriteCond %{HTTP_USER_AGENT} !' . $mobile_regex . ' [NC]';
			}

			$lines[] = 'RewriteCond %{ENV:rlcp_bypass} !=1';
			if ( '' !== $desktop_cond ) {
				$lines[] = $desktop_cond;
			}
			$lines[] = 'RewriteCond ' . $cache_prefix . '/index.html -f';
			$lines[] = 'RewriteRule ^$ ' . $cache_path . '/index.html [L,E=rlcp_cache_hit:1]';
			$lines[] = 'RewriteCond %{ENV:rlcp_bypass} !=1';
			if ( '' !== $desktop_cond ) {
				$lines[] = $desktop_cond;
			}
			$lines[] = 'RewriteCond %{REQUEST_URI} ^/(.+?)/?$';
			$lines[] = 'RewriteCond ' . $cache_prefix . '/%1/index.html -f';
			$lines[] = 'RewriteRule ^ ' . $cache_path . '/%1/index.html [L,E=rlcp_cache_hit:1]';
			$lines[] = '</IfModule>';
			$lines[] = '<IfModule mod_headers.c>';
			$lines[] = 'Header set X-RL-Cache "HIT" env=REDIRECT_rlcp_cache_hit';
			$lines[] = 'Header set X-RL-Cache-Mode "static" env=REDIRECT_rlcp_cache_hit';
			$lines[] = '</IfModule>';
			$lines[] = self::HTACCESS_END;

			return implode( "\n", $lines );
		}

		// ------------------------------------------------------------------
		// Stats and notices
		// ------------------------------------------------------------------

		/**
		 * Cache statistics and limit information.
		 *
		 * @return array
		 */
		public function stats() {
			$root  = self::cache_root();
			$pages = 0;
			$bytes = 0;
			$last  = $this->last_purge();
			$limit = $this->limit_info();

			if ( is_dir( $root ) ) {
				try {
					$iterator = new RecursiveIteratorIterator(
						new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
					);

					foreach ( $iterator as $file ) {
						if ( ! $file->isFile() || $file->isLink() ) {
							continue;
						}

						$path = $file->getPathname();

						if ( preg_match( '/\.html?$/i', $path ) ) {
							++$pages;
						}

						if ( preg_match( '/\.(?:html?|gz)$/i', $path ) ) {
							$bytes += (int) $file->getSize();
						}
					}
				} catch ( Exception $e ) {
					$pages = 0;
					$bytes = 0;
				}
			}

			$settings = $this->get_settings();

			return array(
				'pages'           => $pages,
				'size_bytes'      => $bytes,
				'size_human'      => size_format( $bytes ),
				'max_size_bytes'  => (int) $settings['max_size_mb'] * MB_IN_BYTES,
				'max_size_mb'     => (int) $settings['max_size_mb'],
				'max_files'       => (int) $settings['max_files'],
				'limit'           => $limit,
				'last_purge'      => $last,
				'last_test'       => $this->last_test(),
				'active'          => $this->is_active(),
				'enabled_setting' => $this->is_enabled_setting(),
			);
		}

		/**
		 * Read the limit marker file, if any.
		 *
		 * @return array|null
		 */
		public function limit_info() {
			$file = self::cache_root() . '/.rlcp-limit.json';

			if ( ! is_file( $file ) ) {
				return null;
			}

			$raw  = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the plugin's cache limit marker.
			$data = is_string( $raw ) ? json_decode( $raw, true ) : null;

			return is_array( $data ) ? $data : array( 'reason' => 'limit' );
		}

		/**
		 * Clear the limit marker after a purge.
		 *
		 * @return void
		 */
		public function clear_limit_marker() {
			$file = self::cache_root() . '/.rlcp-limit.json';
			if ( is_file( $file ) ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clears the plugin's limit marker.
			}
		}

		// ------------------------------------------------------------------
		// Cleanup
		// ------------------------------------------------------------------

		/**
		 * Runtime option value.
		 *
		 * @return array
		 */
		public static function runtime() {
			$runtime = get_option( self::RUNTIME_OPTION, array() );

			return is_array( $runtime ) ? $runtime : array();
		}

		/**
		 * Remove drop-in, config, .htaccess block, WP_CACHE line and cache files.
		 *
		 * @return void
		 */
		private static function cleanup_artifacts() {
			if ( is_file( self::dropin_path() ) && self::is_our_dropin() ) {
				@unlink( self::dropin_path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the plugin's own drop-in.
			}

			if ( is_file( self::config_path() ) && self::is_our_config() ) {
				@unlink( self::config_path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the plugin's generated config file.
			}

			self::remove_wp_config_constant();

			$path = RLCP_Cache_Mode::htaccess_path();

			if ( is_file( $path ) && is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks .htaccess writability before removing the managed block.
				$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads .htaccess before removing the managed block.

				if ( is_string( $contents ) && false !== strpos( $contents, self::HTACCESS_START ) ) {
					$pattern = '/\s*' . preg_quote( self::HTACCESS_START, '/' ) . '\b.*?' . preg_quote( self::HTACCESS_END, '/' ) . '\b[^\n]*\n?/s';
					$cleaned = preg_replace( $pattern, "\n", $contents );

					if ( is_string( $cleaned ) ) {
						self::atomic_write( $path, ltrim( $cleaned, "\r\n" ), true );
					}
				}
			}

			delete_option( self::RUNTIME_OPTION );
		}

		/**
		 * Deactivation cleanup: remove all runtime artifacts and disable.
		 *
		 * @return void
		 */
		public static function cleanup_on_deactivate() {
			self::cleanup_artifacts();
			self::delete_cache_dir();

			$settings = get_option( self::SETTINGS_OPTION, array() );

			if ( is_array( $settings ) ) {
				$settings['enabled']                    = 0;
				$settings['serve_without_php']          = 0;
				$settings['serve_without_php_verified'] = 0;
				update_option( self::SETTINGS_OPTION, $settings, false );
			}
		}

		/**
		 * Uninstall cleanup.
		 *
		 * @return void
		 */
		public static function cleanup_on_uninstall() {
			self::cleanup_artifacts();
			self::delete_cache_dir();
			delete_option( self::SETTINGS_OPTION );
			delete_option( self::LAST_TEST_OPTION );
			delete_option( self::LAST_PURGE_OPTION );
		}

		/**
		 * Atomic file write with temp file in the same directory.
		 *
		 * @param string $path     Target path.
		 * @param string $contents Contents.
		 * @param bool   $preserve Whether to preserve target permissions.
		 * @return bool
		 */
		private static function atomic_write( $path, $contents, $preserve = false ) {
			$dir = dirname( $path );

			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return false;
			}

			$mode = 0644;

			if ( $preserve && is_file( $path ) ) {
				$perms = fileperms( $path );

				if ( false !== $perms ) {
					$mode = $perms & 0777;
				}
			}

			$tmp = $path . '.rlcp-tmp-' . getmypid();

			if ( false === file_put_contents( $tmp, $contents, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Atomic write of a plugin-managed file.
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleans up a failed temporary file.
				return false;
			}

			@chmod( $tmp, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserves file permissions when replacing plugin-managed files.

			if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement of a plugin-managed file.
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleans up a failed temporary file.
				return false;
			}

			return true;
		}

		/**
		 * Uniform action result.
		 *
		 * @param bool   $ok      Success flag.
		 * @param string $message Message.
		 * @param array  $details Extra details.
		 * @return array
		 */
		private function result( $ok, $message, array $details = array() ) {
			return array(
				'ok'      => (bool) $ok,
				'message' => (string) $message,
				'details' => $details,
			);
		}
	}
}
