<?php
/**
 * Settings storage and sanitisation for RL Cache Performance.
 *
 * The option is stored under the unique rlcp_ prefix. Legacy options are
 * copied by RLCP_Migrator on activation / first admin load.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Settings' ) ) {

	/**
	 * Stores and sanitises the plugin settings.
	 */
	final class RLCP_Settings {

		const OPTION_GROUP = 'rlcp_options';
		const OPTION_NAME  = 'rlcp_settings';

		const AUTH_PASSWORD  = 'password';
		const AUTH_API_TOKEN = 'api_token';

		/**
		 * In-memory cache of the option value.
		 *
		 * @var array|null
		 */
		private $cache = null;

		/**
		 * Crypto helper instance.
		 *
		 * @var RLCP_Crypto|null
		 */
		private $crypto = null;

		/**
		 * Memoised decrypted secret.
		 *
		 * @var string|null
		 */
		private $secret = null;

		/**
		 * Initialise the settings store.
		 *
		 * @param RLCP_Crypto|object|null $crypto Optional crypto helper, for tests.
		 */
		public function __construct( $crypto = null ) {
			if ( is_object( $crypto ) ) {
				$this->crypto = $crypto;
			}
		}

		/**
		 * Crypto helper.
		 *
		 * @return RLCP_Crypto
		 */
		private function crypto() {
			if ( null === $this->crypto ) {
				$this->crypto = new RLCP_Crypto();
			}

			return $this->crypto;
		}

		/**
		 * Whether the token comes from wp-config.php.
		 *
		 * @return bool
		 */
		public function token_from_constant() {
			return '' !== $this->crypto()->token_constant();
		}

		/**
		 * Where the secret comes from: constant, encrypted, plaintext, broken, none.
		 *
		 * @return string
		 */
		public function secret_source() {
			if ( $this->token_from_constant() ) {
				return 'constant';
			}

			$stored = (string) $this->get( 'rlcp_cpanel_password' );

			if ( '' === $stored ) {
				return 'none';
			}

			if ( ! $this->crypto()->is_encrypted( $stored ) ) {
				return 'plaintext';
			}

			if ( false === $this->crypto()->decrypt( $stored ) ) {
				return 'broken';
			}

			return $this->crypto()->is_salt_derived( $stored ) ? 'encrypted_salts' : 'encrypted';
		}

		/**
		 * The usable API secret, decrypted when needed.
		 *
		 * @return string
		 */
		public function secret() {
			if ( null !== $this->secret ) {
				return $this->secret;
			}

			$constant = $this->crypto()->token_constant();

			if ( '' !== $constant ) {
				$this->secret = $constant;

				return $this->secret;
			}

			$stored = (string) $this->get( 'rlcp_cpanel_password' );

			if ( '' === $stored ) {
				$this->secret = '';

				return $this->secret;
			}

			if ( ! $this->crypto()->is_encrypted( $stored ) ) {
				$this->secret = $stored;

				return $this->secret;
			}

			$plain        = $this->crypto()->decrypt( $stored );
			$this->secret = false === $plain ? '' : $plain;

			return $this->secret;
		}

		/**
		 * Encrypt a legacy plain-text secret in place.
		 *
		 * @return void
		 */
		public function maybe_migrate_stored_secret() {
			$stored = (string) $this->get( 'rlcp_cpanel_password' );

			if ( '' !== $this->crypto()->token_constant() ) {
				if ( '' !== $stored ) {
					$options                         = $this->all();
					$options['rlcp_cpanel_password'] = '';
					$this->update( $options );
				}

				return;
			}

			if ( '' === $stored ) {
				return;
			}

			// Plain text -> ciphertext.
			if ( ! $this->crypto()->is_encrypted( $stored ) ) {
				if ( ! $this->crypto()->can_encrypt() ) {
					return;
				}

				$encrypted = $this->crypto()->encrypt( $stored );

				if ( false === $encrypted ) {
					return;
				}

				$options                         = $this->all();
				$options['rlcp_cpanel_password'] = $encrypted;
				$this->update( $options );

				return;
			}

			// Legacy ciphertext -> current ciphertext and key format.
			if ( ! $this->crypto()->is_legacy_ciphertext( $stored ) ) {
				return;
			}

			$plain = $this->crypto()->decrypt( $stored );

			if ( false === $plain || '' === $plain ) {
				return;
			}

			$encrypted = $this->crypto()->encrypt( $plain );

			if ( false === $encrypted || $encrypted === $stored ) {
				return;
			}

			$options                         = $this->all();
			$options['rlcp_cpanel_password'] = $encrypted;
			$this->update( $options );
		}

		/**
		 * Default option values.
		 *
		 * @return array
		 */
		public function defaults() {
			return array(
				'rlcp_cpanel_url'                     => '',
				'rlcp_cpanel_username'                => '',
				'rlcp_cpanel_password'                => '',
				'rlcp_cpanel_auth_method'             => self::AUTH_API_TOKEN,
				'rlcp_cpanel_verify_ssl'              => 1,
				'rlcp_cpanel_allow_http'              => 0,
				'rlcp_cpanel_auto_clear'              => 0,
				'rlcp_purge_events'                   => $this->default_trigger_keys(),
				'rlcp_queue_delay'                    => 15,
				'rlcp_cache_headers_enabled'          => 0,
				'rlcp_excluded_paths'                 => '',
				'rlcp_excluded_page_ids'              => '',
				'rlcp_cache_max_age'                  => 0,
				'rlcp_defer_scripts_enabled'          => 0,
				'rlcp_defer_script_handles'           => '',
				'rlcp_defer_script_urls'              => '',
				'rlcp_delay_scripts_enabled'          => 0,
				'rlcp_delay_script_handles'           => '',
				'rlcp_delay_script_urls'              => '',
				'rlcp_delay_scripts_interaction_only' => 0,
				'rlcp_delay_inline_snippets_enabled'  => 0,
				'rlcp_async_css_enabled'              => 0,
				'rlcp_async_style_handles'            => '',
				'rlcp_async_style_urls'               => '',
			);
		}

		/**
		 * All trigger keys, used as the default selection.
		 *
		 * Resolved from the trigger map so the two can never drift apart.
		 *
		 * @return array
		 */
		private function default_trigger_keys() {
			if ( class_exists( 'RLCP_Triggers' ) ) {
				return array_keys( RLCP_Triggers::map() );
			}

			return array();
		}

		/**
		 * Read the stored option.
		 *
		 * @return array
		 */
		private function stored_options() {
			$stored = get_option( self::OPTION_NAME, array() );

			return is_array( $stored ) ? $stored : array();
		}

		/**
		 * Full option set, merged over defaults.
		 *
		 * @return array
		 */
		public function all() {
			if ( null === $this->cache ) {
				$stored = $this->stored_options();
				$merged = wp_parse_args( $stored, $this->defaults() );

				if ( ! is_array( $merged['rlcp_purge_events'] ) ) {
					$merged['rlcp_purge_events'] = array();
				}

				$this->cache = $merged;
			}

			return $this->cache;
		}

		/**
		 * Single option value.
		 *
		 * @param string $key           Option key.
		 * @param mixed  $default_value Fallback.
		 * @return mixed
		 */
		public function get( $key, $default_value = null ) {
			$options = $this->all();

			return array_key_exists( $key, $options ) ? $options[ $key ] : $default_value;
		}

		/**
		 * Drop the in-memory cache so the next read hits the database again.
		 *
		 * @return void
		 */
		public function reset() {
			$this->cache  = null;
			$this->secret = null;
		}

		/**
		 * Persist a full option array.
		 *
		 * @param array $options Options to store.
		 * @return void
		 */
		public function update( array $options ) {
			$this->cache  = null;
			$this->secret = null;
			update_option( self::OPTION_NAME, $options, false );
			$this->cache  = null;
			$this->secret = null;
		}

		/**
		 * Whether all credentials required for a purge are present.
		 *
		 * @return bool
		 */
		public function is_configured() {
			return ! empty( $this->get( 'rlcp_cpanel_url' ) )
				&& ! empty( $this->get( 'rlcp_cpanel_username' ) )
				&& '' !== $this->secret();
		}

		/**
		 * Whether automatic purges are switched on.
		 *
		 * @return bool
		 */
		public function is_auto_clear_enabled() {
			return ! empty( $this->get( 'rlcp_cpanel_auto_clear' ) );
		}

		/**
		 * Whether front-end cache headers are managed by this plugin.
		 *
		 * @return bool
		 */
		public function is_cache_headers_enabled() {
			return ! empty( $this->get( 'rlcp_cache_headers_enabled' ) );
		}

		/**
		 * Whether front-end script deferral is enabled.
		 *
		 * @return bool
		 */
		public function is_script_defer_enabled() {
			return ! empty( $this->get( 'rlcp_defer_scripts_enabled' ) );
		}

		/**
		 * Whether front-end script delay is enabled.
		 *
		 * @return bool
		 */
		public function is_script_delay_enabled() {
			return ! empty( $this->get( 'rlcp_delay_scripts_enabled' ) );
		}

		/**
		 * Whether delayed scripts wait only for a user interaction (no timer).
		 *
		 * @return bool
		 */
		public function is_delay_interaction_only() {
			return ! empty( $this->get( 'rlcp_delay_scripts_interaction_only' ) );
		}

		/**
		 * Whether known inline third-party snippets (GTM, Google Sign-In) are delayed.
		 *
		 * @return bool
		 */
		public function is_delay_inline_enabled() {
			return ! empty( $this->get( 'rlcp_delay_inline_snippets_enabled' ) );
		}

		/**
		 * Whether front-end async CSS is enabled.
		 *
		 * @return bool
		 */
		public function is_async_css_enabled() {
			return ! empty( $this->get( 'rlcp_async_css_enabled' ) );
		}

		/**
		 * Configured auth method, normalised.
		 *
		 * @return string
		 */
		public function auth_method() {
			return self::AUTH_PASSWORD === $this->get( 'rlcp_cpanel_auth_method' )
				? self::AUTH_PASSWORD
				: self::AUTH_API_TOKEN;
		}

		/**
		 * Whether plain HTTP was explicitly allowed for the cPanel endpoint.
		 *
		 * @return bool
		 */
		public function allows_insecure_http() {
			$allowed = ! empty( $this->get( 'rlcp_cpanel_allow_http' ) );

			return (bool) apply_filters( 'rlcp_allow_insecure_http', $allowed, $this );
		}

		/**
		 * Whether the configured cPanel URL uses an accepted transport.
		 *
		 * @return bool
		 */
		public function url_is_secure() {
			$scheme = strtolower( (string) wp_parse_url( (string) $this->get( 'rlcp_cpanel_url' ), PHP_URL_SCHEME ) );

			if ( 'https' === $scheme ) {
				return true;
			}

			return 'http' === $scheme && $this->allows_insecure_http();
		}

		/**
		 * HTTP Authorization header value for the cPanel API.
		 *
		 * @return string
		 */
		public function authorization_header() {
			$username = (string) $this->get( 'rlcp_cpanel_username' );
			$secret   = $this->secret();

			if ( self::AUTH_API_TOKEN === $this->auth_method() ) {
				return 'cpanel ' . $username . ':' . $secret;
			}

			return 'Basic ' . base64_encode( $username . ':' . $secret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication header encoding.
		}

		/**
		 * Any stored secret, for change detection only. Never rendered.
		 *
		 * @return bool
		 */
		public function has_stored_secret() {
			return in_array( $this->secret_source(), array( 'constant', 'encrypted', 'plaintext' ), true );
		}

		/**
		 * Normalise a cPanel URL to scheme://host[:port], or '' when invalid.
		 *
		 * Plain HTTP is refused unless explicitly allowed.
		 *
		 * @param string $raw        Raw URL.
		 * @param bool   $allow_http Whether plain HTTP is permitted.
		 * @return string
		 */
		public function normalize_url( $raw, $allow_http = false ) {
			$raw = trim( (string) $raw );

			if ( '' === $raw ) {
				return '';
			}

			if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) ) {
				$raw = 'https://' . $raw;
			}

			$url = esc_url_raw( $raw );
			if ( '' === $url ) {
				return '';
			}

			$parts = wp_parse_url( $url );
			if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				return '';
			}

			$host             = (string) $parts['host'];
			$host_unbracketed = trim( $host, '[]' );

			if ( ! filter_var( $host_unbracketed, FILTER_VALIDATE_IP ) && ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
				return '';
			}

			$scheme = strtolower( $parts['scheme'] );

			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return '';
			}

			if ( 'http' === $scheme && ! $allow_http ) {
				return '';
			}

			$normalized = $scheme . '://' . $parts['host'];

			if ( ! empty( $parts['port'] ) ) {
				$normalized .= ':' . (int) $parts['port'];
			}

			return untrailingslashit( $normalized );
		}

		/**
		 * Sanitise the submitted settings form.
		 *
		 * A blank secret field keeps the stored value so saving unrelated
		 * settings can never wipe the API token.
		 *
		 * @param mixed $input Raw form input.
		 * @return array
		 */
		public function sanitize( $input ) {
			$input   = is_array( $input ) ? $input : array();
			$current = $this->all();
			$clean   = $current;

			$allow_http                      = ! empty( $input['rlcp_cpanel_allow_http'] );
			$clean['rlcp_cpanel_allow_http'] = $allow_http ? 1 : 0;

			if ( isset( $input['rlcp_cpanel_url'] ) ) {
				$raw = trim( (string) $input['rlcp_cpanel_url'] );

				if ( '' === $raw ) {
					$clean['rlcp_cpanel_url'] = '';
				} else {
					$url        = $this->normalize_url( $raw, $allow_http );
					$looks_http = 0 === stripos( $raw, 'http://' );

					if ( '' === $url ) {
						add_settings_error(
							self::OPTION_NAME,
							'rlcp_invalid_url',
							$looks_http && ! $allow_http
								? __( 'The cPanel URL must use https://. Plain HTTP is refused unless you explicitly allow insecure connections. The previous value was kept.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
								: __( 'The cPanel URL must look like https://server.example.com:2083. The previous value was kept.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							'error'
						);
					} else {
						$clean['rlcp_cpanel_url'] = $url;
					}
				}
			}

			if ( isset( $input['rlcp_cpanel_username'] ) ) {
				$clean['rlcp_cpanel_username'] = sanitize_text_field( (string) $input['rlcp_cpanel_username'] );
			}

			if ( $this->crypto()->token_constant() !== '' ) {
				// The constant wins; never keep a second copy in the database.
				$clean['rlcp_cpanel_password'] = '';

				if ( isset( $input['rlcp_cpanel_password'] ) && '' !== trim( (string) $input['rlcp_cpanel_password'] ) ) {
					add_settings_error(
						self::OPTION_NAME,
						'rlcp_constant_token',
						sprintf(
							/* translators: %s: constant name. */
							__( 'The API token is managed by the %s constant in wp-config.php, so the value you typed was ignored.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							'RLCP_API_TOKEN'
						),
						'warning'
					);
				}
			} elseif ( ! empty( $input['rlcp_cpanel_clear_secret'] ) ) {
				$clean['rlcp_cpanel_password'] = '';
			} elseif ( isset( $input['rlcp_cpanel_password'] ) ) {
				$secret = trim( (string) $input['rlcp_cpanel_password'] );

				if ( '' !== $secret ) {
					if ( $this->crypto()->is_encrypted( $secret ) && false !== $this->crypto()->decrypt( $secret ) ) {
						// Already encrypted (for example by maybe_migrate_stored_secret()).
						$clean['rlcp_cpanel_password'] = $secret;
					} else {
						$encrypted = $this->crypto()->encrypt( $secret );

						if ( false === $encrypted ) {
							// Never store a credential in plain text. Keep any
							// previous ciphertext intact and tell the administrator.
							add_settings_error(
								self::OPTION_NAME,
								'rlcp_unencrypted',
								__( 'The credential was not saved because it could not be encrypted. Define RLCP_KEY in wp-config.php, or make the account home directory writable, then save again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'error'
							);
						} else {
							$clean['rlcp_cpanel_password'] = $encrypted;
						}
					}
				}
			}

			if ( isset( $input['rlcp_cpanel_auth_method'] ) ) {
				$method                           = sanitize_key( (string) $input['rlcp_cpanel_auth_method'] );
				$clean['rlcp_cpanel_auth_method'] = self::AUTH_PASSWORD === $method
					? self::AUTH_PASSWORD
					: self::AUTH_API_TOKEN;
			} else {
				$clean['rlcp_cpanel_auth_method'] = $this->auth_method();
			}

			$clean['rlcp_cpanel_verify_ssl'] = ! empty( $input['rlcp_cpanel_verify_ssl'] ) ? 1 : 0;
			$clean['rlcp_cpanel_auto_clear'] = ! empty( $input['rlcp_cpanel_auto_clear'] ) ? 1 : 0;

			$delay                     = isset( $input['rlcp_queue_delay'] ) ? absint( $input['rlcp_queue_delay'] ) : 15;
			$clean['rlcp_queue_delay'] = max( 5, min( 300, $delay ) );

			$clean['rlcp_cache_headers_enabled'] = ! empty( $input['rlcp_cache_headers_enabled'] ) ? 1 : 0;

			if ( isset( $input['rlcp_excluded_paths'] ) ) {
				$clean['rlcp_excluded_paths'] = sanitize_textarea_field( (string) $input['rlcp_excluded_paths'] );
			}

			if ( isset( $input['rlcp_excluded_page_ids'] ) ) {
				$clean['rlcp_excluded_page_ids'] = $this->sanitize_page_id_list( (string) $input['rlcp_excluded_page_ids'] );
			}

			$max_age                     = isset( $input['rlcp_cache_max_age'] ) ? absint( $input['rlcp_cache_max_age'] ) : 0;
			$clean['rlcp_cache_max_age'] = max( 0, min( 86400, $max_age ) );

			$clean['rlcp_defer_scripts_enabled'] = ! empty( $input['rlcp_defer_scripts_enabled'] ) ? 1 : 0;

			if ( isset( $input['rlcp_defer_script_handles'] ) ) {
				$clean['rlcp_defer_script_handles'] = $this->sanitize_line_list( (string) $input['rlcp_defer_script_handles'], true );
			}

			if ( isset( $input['rlcp_defer_script_urls'] ) ) {
				$clean['rlcp_defer_script_urls'] = sanitize_textarea_field( (string) $input['rlcp_defer_script_urls'] );
			}

			$clean['rlcp_delay_scripts_enabled'] = ! empty( $input['rlcp_delay_scripts_enabled'] ) ? 1 : 0;

			if ( isset( $input['rlcp_delay_script_handles'] ) ) {
				$clean['rlcp_delay_script_handles'] = $this->sanitize_line_list( (string) $input['rlcp_delay_script_handles'], true );
			}

			if ( isset( $input['rlcp_delay_script_urls'] ) ) {
				$clean['rlcp_delay_script_urls'] = sanitize_textarea_field( (string) $input['rlcp_delay_script_urls'] );
			}

			$clean['rlcp_delay_scripts_interaction_only'] = ! empty( $input['rlcp_delay_scripts_interaction_only'] ) ? 1 : 0;
			$clean['rlcp_delay_inline_snippets_enabled']  = ! empty( $input['rlcp_delay_inline_snippets_enabled'] ) ? 1 : 0;

			$clean['rlcp_async_css_enabled'] = ! empty( $input['rlcp_async_css_enabled'] ) ? 1 : 0;

			if ( isset( $input['rlcp_async_style_handles'] ) ) {
				$clean['rlcp_async_style_handles'] = $this->sanitize_line_list( (string) $input['rlcp_async_style_handles'], true );
			}

			if ( isset( $input['rlcp_async_style_urls'] ) ) {
				$clean['rlcp_async_style_urls'] = sanitize_textarea_field( (string) $input['rlcp_async_style_urls'] );
			}

			$allowed                    = class_exists( 'RLCP_Triggers' ) ? array_keys( RLCP_Triggers::map() ) : array();
			$submitted_triggers         = isset( $input['rlcp_purge_events'] ) && is_array( $input['rlcp_purge_events'] )
				? array_map( 'sanitize_key', $input['rlcp_purge_events'] )
				: array();
			$clean['rlcp_purge_events'] = array_values( array_intersect( $allowed, $submitted_triggers ) );

			if ( ! empty( $clean['rlcp_cpanel_auto_clear'] ) && empty( $clean['rlcp_purge_events'] ) ) {
				add_settings_error(
					self::OPTION_NAME,
					'rlcp_no_triggers',
					__( 'Automatic purge is enabled, but no trigger events were selected. Select at least one event or turn automatic purge off.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'warning'
				);
			}

			if ( empty( $clean['rlcp_cpanel_url'] ) && ! empty( $clean['rlcp_cpanel_auto_clear'] ) ) {
				add_settings_error(
					self::OPTION_NAME,
					'rlcp_no_url',
					__( 'Automatic purge is enabled, but no cPanel URL is saved. Purges will be skipped until the connection is configured.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'warning'
				);
			}

			if ( ! empty( $clean['rlcp_cpanel_url'] ) && ! $this->is_clean_url_secure( $clean['rlcp_cpanel_url'], $allow_http ) ) {
				add_settings_error(
					self::OPTION_NAME,
					'rlcp_insecure_url',
					__( 'Plain HTTP is enabled for the cPanel connection. Credentials can be read on the network; use https:// unless this is a private network.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'warning'
				);
			}

			$this->cache  = $clean;
			$this->secret = null;

			return $clean;
		}

		/**
		 * Whether a sanitised URL uses HTTPS or explicitly allowed HTTP.
		 *
		 * @param string $url        Normalised URL.
		 * @param bool   $allow_http Whether HTTP was explicitly allowed.
		 * @return bool
		 */
		private function is_clean_url_secure( $url, $allow_http ) {
			$scheme = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_SCHEME ) );

			return 'https' === $scheme || ( 'http' === $scheme && $allow_http );
		}

		/**
		 * Parse and normalise the excluded page ID list.
		 *
		 * Accepts newlines, commas, and spaces; stores one positive integer per line.
		 *
		 * @param string $raw Raw textarea value.
		 * @return string
		 */
		private function sanitize_page_id_list( $raw ) {
			$parts = preg_split( '/[\s,]+/', (string) $raw );
			$ids   = array();

			foreach ( (array) $parts as $part ) {
				$id = absint( trim( (string) $part ) );

				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}

			return implode( "\n", array_values( array_unique( $ids ) ) );
		}

		/**
		 * Sanitise a textarea of one-item-per-line values.
		 *
		 * @param string $raw      Raw textarea value.
		 * @param bool   $as_handles True for script handles (sanitize_key), false for URL fragments.
		 * @return string
		 */
		private function sanitize_line_list( $raw, $as_handles ) {
			$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
			$out   = array();

			foreach ( (array) $lines as $line ) {
				$line = trim( (string) $line );

				if ( '' === $line || '#' === $line[0] ) {
					continue;
				}

				$out[] = $as_handles ? sanitize_key( $line ) : sanitize_text_field( $line );
			}

			return implode( "\n", array_values( array_unique( array_filter( $out ) ) ) );
		}
	}
}
