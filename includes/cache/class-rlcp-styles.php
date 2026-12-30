<?php
/**
 * Front-end async CSS loading.
 *
 * Rewrites selected enqueued stylesheets into `rel=preload as=style` with a
 * JS onload swap, plus a `<noscript>` fallback, so non-critical CSS stops
 * blocking the first paint. Off by default and opt-in per site.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Styles' ) ) {

	/**
	 * Loads selected front-end stylesheets asynchronously.
	 */
	final class RLCP_Styles {

		/**
		 * Settings store.
		 *
		 * @var RLCP_Settings
		 */
		private $settings;

		/**
		 * Initialise the stylesheet filter.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 */
		public function __construct( RLCP_Settings $settings ) {
			$this->settings = $settings;
		}

		/**
		 * Register the stylesheet filter.
		 *
		 * @return void
		 */
		public function register() {
			add_filter( 'style_loader_tag', array( $this, 'filter_style_tag' ), 10, 4 );
		}

		/**
		 * Whether async CSS is enabled in settings.
		 *
		 * @return bool
		 */
		public function is_enabled() {
			return ! empty( $this->settings->get( 'rlcp_async_css_enabled' ) );
		}

		/**
		 * Handles that must stay render-blocking.
		 *
		 * @return string[]
		 */
		public function protected_handles() {
			$protected = apply_filters( 'rlcp_async_protected_style_handles', array() );

			return array_map( 'strtolower', array_map( 'strval', (array) $protected ) );
		}

		/**
		 * Configured style handles.
		 *
		 * @return string[]
		 */
		public function configured_handles() {
			return $this->parse_lines( (string) $this->settings->get( 'rlcp_async_style_handles', '' ), true );
		}

		/**
		 * Configured style URL fragments.
		 *
		 * @return string[]
		 */
		public function configured_urls() {
			return $this->parse_lines( (string) $this->settings->get( 'rlcp_async_style_urls', '' ), false );
		}

		/**
		 * Split a textarea value into trimmed non-empty lines.
		 *
		 * @param string $raw      Raw textarea value.
		 * @param bool   $sanitize Sanitize as handles.
		 * @return string[]
		 */
		private function parse_lines( $raw, $sanitize ) {
			$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
			$out   = array();

			foreach ( (array) $lines as $line ) {
				$line = trim( (string) $line );

				if ( '' === $line || '#' === $line[0] ) {
					continue;
				}

				$out[] = $sanitize ? sanitize_key( $line ) : $line;
			}

			return array_values( array_unique( array_filter( $out ) ) );
		}

		/**
		 * Whether a single stylesheet should load asynchronously.
		 *
		 * @param string $handle Style handle.
		 * @param string $href   Style URL.
		 * @param string $media  Media attribute.
		 * @return bool
		 */
		public function should_async( $handle, $href, $media = 'all' ) {
			if ( ! $this->is_enabled() ) {
				return false;
			}

			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return false;
			}

			$handle = strtolower( (string) $handle );
			$href   = (string) $href;
			$media  = strtolower( trim( (string) $media ) );

			if ( '' === $href ) {
				return false;
			}

			// Already non-blocking or print-only stylesheets need no rewrite.
			if ( '' !== $media && false !== strpos( $media, 'print' ) ) {
				return false;
			}

			if ( '' !== $handle && in_array( $handle, $this->protected_handles(), true ) ) {
				return false;
			}

			$handles = $this->configured_handles();
			$should  = in_array( $handle, $handles, true ) || in_array( $handle . '-css', $handles, true );

			if ( ! $should ) {
				foreach ( $this->configured_urls() as $needle ) {
					if ( false !== stripos( $href, $needle ) ) {
						$should = true;
						break;
					}
				}
			}

			return (bool) apply_filters( 'rlcp_should_async_style', $should, $handle, $href, $media, $this );
		}

		/**
		 * Rewrite a matched stylesheet link into a non-blocking preload.
		 *
		 * @param string $tag    Link tag markup.
		 * @param string $handle Style handle.
		 * @param string $href   Style URL.
		 * @param string $media  Media attribute.
		 * @return string
		 */
		public function filter_style_tag( $tag, $handle, $href, $media ) {
			$tag = (string) $tag;

			if ( ! $this->should_async( $handle, $href, $media ) ) {
				return $tag;
			}

			if ( false === stripos( $tag, 'stylesheet' ) || false !== stripos( $tag, 'onload=' ) ) {
				return $tag;
			}

			$link = trim( $tag );

			$async = (string) preg_replace(
				'/rel=([\'"])stylesheet\1/i',
				'rel=\'preload\' as=\'style\' onload="this.onload=null;this.rel=\'stylesheet\'"',
				$link,
				1
			);

			if ( $async === $link ) {
				return $tag;
			}

			return $async . "\n<noscript>" . $link . "</noscript>\n";
		}
	}
}
