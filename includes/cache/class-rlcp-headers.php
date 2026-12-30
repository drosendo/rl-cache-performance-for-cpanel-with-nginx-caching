<?php
/**
 * Front-end cache header policy for cPanel NGINX caching.
 *
 * The cPanel NGINX cache stores anonymous responses unless the origin sends a
 * restrictive Cache-Control header. This class describes when a response may
 * be cached and reserves no-store headers for login, account, checkout,
 * preview, search, nonce and form pages.
 *
 * Excluded paths and page IDs are site-configured and default to empty.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Headers' ) ) {

	/**
	 * Decides which front-end responses may be cached by a shared cache.
	 */
	final class RLCP_Headers {

		/**
		 * Settings store.
		 *
		 * @var RLCP_Settings
		 */
		private $settings;

		/**
		 * Default excluded URL patterns.
		 *
		 * Site-specific paths are opt-in through the rlcp_excluded_paths
		 * setting or the rlcp_excluded_paths filter.
		 *
		 * @return string
		 */
		public static function default_excluded_paths() {
			return '';
		}

		/**
		 * Default excluded page IDs.
		 *
		 * @return int[]
		 */
		public static function default_excluded_page_ids() {
			return array();
		}

		/**
		 * Initialise the header policy.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 */
		public function __construct( RLCP_Settings $settings ) {
			$this->settings = $settings;
		}

		/**
		 * Hook the header policy into the front-end request.
		 *
		 * Priority 99 lets redirects and password gates run before a cacheable
		 * header is sent.
		 *
		 * @return void
		 */
		public function register() {
			add_action( 'template_redirect', array( $this, 'maybe_send_headers' ), 99 );
		}

		/**
		 * Apply either private or cacheable headers for the current request.
		 *
		 * @return void
		 */
		public function maybe_send_headers() {
			if ( ! $this->should_manage_headers() ) {
				return;
			}

			if ( $this->should_never_cache() ) {
				$this->send_private_headers();

				return;
			}

			$this->send_cacheable_headers();
		}

		/**
		 * Whether this request is in scope for header management.
		 *
		 * The policy is production-only because staging shares a cPanel account
		 * family and is protected by a password gate; cPanel's NGINX cache is
		 * only part of the public production path.
		 *
		 * @return bool
		 */
		public function should_manage_headers() {
			if ( ! $this->settings->is_cache_headers_enabled() ) {
				return false;
			}

			$enabled = function_exists( 'rlcp_is_production_environment' )
				? rlcp_is_production_environment()
				: false;

			return (bool) apply_filters( 'rlcp_manage_headers', $enabled, $this );
		}

		/**
		 * Whether the current request must receive no-store headers.
		 *
		 * @return bool
		 */
		public function should_never_cache() {
			if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
				return true;
			}

			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return true;
			}

			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

			if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
				return true;
			}

			if ( is_user_logged_in() ) {
				return true;
			}

			if (
				is_preview()
				|| is_customize_preview()
				|| is_search()
				|| is_404()
				|| is_feed()
				|| is_comment_feed()
				|| is_embed()
				|| is_trackback()
				|| is_robots()
				|| post_password_required()
			) {
				return true;
			}

			if ( $this->has_nonce_request() || $this->has_uncacheable_query_string() ) {
				return true;
			}

			if ( $this->has_auth_cookie() ) {
				return true;
			}

			if ( $this->is_woocommerce_private_request() ) {
				return true;
			}

			if ( $this->is_excluded_singular() ) {
				return true;
			}

			if ( $this->matches_excluded_path() ) {
				return true;
			}

			return (bool) apply_filters( 'rlcp_should_never_cache', false, $this );
		}

		/**
		 * Whether the request carries a nonce, which usually means a form or
		 * state-changing/private interaction.
		 *
		 * @return bool
		 */
		private function has_nonce_request() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only cache detection; no state change.
			foreach ( array_keys( (array) $_GET ) as $key ) {
				$key = strtolower( (string) $key );

				if (
					in_array( $key, array( '_wpnonce', '_ajax_nonce', 'wpnonce', 'nonce', 'security', '_wp_http_referer' ), true )
					|| false !== strpos( $key, 'nonce' )
				) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether this is a WooCommerce cart, checkout, account or order request.
		 *
		 * @return bool
		 */
		private function is_woocommerce_private_request() {
			if ( function_exists( 'is_cart' ) && is_cart() ) {
				return true;
			}

			if ( function_exists( 'is_checkout' ) && is_checkout() ) {
				return true;
			}

			if ( function_exists( 'is_account_page' ) && is_account_page() ) {
				return true;
			}

			if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) {
				return true;
			}

			if (
				function_exists( 'is_woocommerce' )
				&& function_exists( 'WC' )
				&& is_woocommerce()
				&& isset( WC()->cart )
				&& is_object( WC()->cart )
				&& method_exists( WC()->cart, 'is_empty' )
				&& ! WC()->cart->is_empty()
			) {
				return true;
			}

			return false;
		}

		/**
		 * Query strings are cache-key variants and often personalise state.
		 *
		 * Only well-known analytics parameters are allowed through; anything
		 * else (search, filters, preview, nonce, pagination query args) is
		 * treated as private.
		 *
		 * @return bool
		 */
		private function has_uncacheable_query_string() {
			if ( empty( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only cache detection; no state change.
				return false;
			}

			$allowed = apply_filters(
				'rlcp_allowed_query_args',
				array(
					'utm_source',
					'utm_medium',
					'utm_campaign',
					'utm_term',
					'utm_content',
					'utm_id',
					'fbclid',
					'gclid',
					'msclkid',
					'ref',
					'_ga',
				)
			);

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only cache detection; no state change.
			$blocked = array_diff( array_map( 'strval', array_keys( $_GET ) ), array_map( 'strval', (array) $allowed ) );

			return ! empty( $blocked );
		}

		/**
		 * Authentication, password and session cookies bypass the public cache.
		 *
		 * @return bool
		 */
		private function has_auth_cookie() {
			$prefixes = apply_filters(
				'rlcp_bypass_cookie_prefixes',
				array(
					'wordpress_logged_in_',
					'wordpress_sec_',
					'wp-postpass_',
					'comment_author_',
					'PHPSESSID',
					'woocommerce_',
					'wp_woocommerce_session_',
				)
			);

			foreach ( array_keys( (array) $_COOKIE ) as $name ) {
				foreach ( (array) $prefixes as $prefix ) {
					if ( '' !== $prefix && 0 === stripos( (string) $name, (string) $prefix ) ) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Configured excluded paths, one pattern per line.
		 *
		 * @return string
		 */
		public function excluded_paths() {
			$raw = (string) $this->settings->get( 'rlcp_excluded_paths', self::default_excluded_paths() );

			$filtered = apply_filters( 'rlcp_excluded_paths', $raw, $this );

			if ( is_array( $filtered ) ) {
				$filtered = implode( "\n", array_map( 'strval', $filtered ) );
			}

			return (string) $filtered;
		}

		/**
		 * Configured excluded page IDs.
		 *
		 * @return int[]
		 */
		public function excluded_page_ids() {
			$raw = (string) $this->settings->get( 'rlcp_excluded_page_ids', '' );
			$ids = preg_split( '/[\s,]+/', $raw );
			$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );

			$ids = (array) apply_filters( 'rlcp_excluded_page_ids', $ids, $this );

			$ids = array_map( 'intval', $ids );

			return array_values( array_unique( array_filter( $ids ) ) );
		}

		/**
		 * Singular content whose page ID is explicitly excluded.
		 *
		 * @return bool
		 */
		private function is_excluded_singular() {
			if ( ! is_singular() ) {
				return false;
			}

			$post_id = (int) get_queried_object_id();

			if ( $post_id <= 0 ) {
				return false;
			}

			return in_array( $post_id, $this->excluded_page_ids(), true );
		}

		/**
		 * Match the current request against the excluded path list.
		 *
		 * @return bool
		 */
		private function matches_excluded_path() {
			$raw = $this->excluded_paths();

			if ( '' === trim( $raw ) ) {
				return false;
			}

			$request_uri = isset( $_SERVER['REQUEST_URI'] )
				? (string) $_SERVER['REQUEST_URI'] // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				: '/';

			$lines = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );

			foreach ( $lines as $line ) {
				if ( '' === $line || '#' === $line[0] ) {
					continue;
				}

				$parsed = wp_parse_url( $line );
				$path   = isset( $parsed['path'] ) && '' !== $parsed['path'] ? $parsed['path'] : $line;

				if ( ! empty( $parsed['query'] ) ) {
					$path .= '?' . $parsed['query'];
				}

				$parts   = preg_split( '/(\(\.\*\))/', $path, -1, PREG_SPLIT_DELIM_CAPTURE );
				$escaped = '';

				foreach ( (array) $parts as $i => $part ) {
					$escaped .= ( 0 === $i % 2 ) ? preg_quote( $part, '#' ) : '(.*)';
				}

				if ( @preg_match( '#^' . $escaped . '#i', $request_uri ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					return true;
				}
			}

			return false;
		}

		/**
		 * Send private/no-store headers for sensitive requests.
		 *
		 * @return void
		 */
		private function send_private_headers() {
			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}

			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
		}

		/**
		 * Remove restrictive headers so cPanel's NGINX cache can store the page.
		 *
		 * An optional rlcp_cache_max_age setting can add an explicit shared/browser
		 * lifetime; by default cPanel's configured TTL (60 minutes) applies.
		 *
		 * @return void
		 */
		private function send_cacheable_headers() {
			header_remove( 'Cache-Control' );
			header_remove( 'Pragma' );
			header_remove( 'Expires' );

			$max_age = absint( $this->settings->get( 'rlcp_cache_max_age', 0 ) );

			if ( $max_age > 0 ) {
				header( 'Cache-Control: public, max-age=' . $max_age );
			}
		}
	}
}
