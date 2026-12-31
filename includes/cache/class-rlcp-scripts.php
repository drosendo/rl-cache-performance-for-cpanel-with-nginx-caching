<?php
/**
 * Front-end script deferral.
 *
 * Adds the `defer` attribute to selected enqueued scripts (by handle or URL
 * fragment) so they stop blocking HTML parsing. Off by default and opt-in
 * per site from Settings -> RL Cache Performance -> Script Defer.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Scripts' ) ) {

	/**
	 * Adds defer and delay behaviour to selected front-end scripts.
	 */
	final class RLCP_Scripts {

		/**
		 * Settings store.
		 *
		 * @var RLCP_Settings
		 */
		private $settings;

		/**
		 * Whether any script was converted into a delayed placeholder.
		 *
		 * @var bool
		 */
		private $has_delayed = false;

		/**
		 * Whether the delay loader markup was already printed.
		 *
		 * @var bool
		 */
		private $loader_printed = false;

		/**
		 * Initialise the script filters.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 */
		public function __construct( RLCP_Settings $settings ) {
			$this->settings = $settings;
		}

		/**
		 * Register the script tag filter and the delay loader.
		 *
		 * @return void
		 */
		public function register() {
			add_filter( 'script_loader_tag', array( $this, 'filter_script_tag' ), 10, 3 );
			// Footer scripts print on wp_footer priority 20; the loader must come after them.
			add_action( 'wp_footer', array( $this, 'print_delay_loader' ), 999 );
			add_action( 'template_redirect', array( $this, 'maybe_start_buffer' ), 0 );
		}

		/**
		 * Whether delayed scripts wait only for a user interaction.
		 *
		 * @return bool
		 */
		public function is_delay_interaction_only() {
			return ! empty( $this->settings->get( 'rlcp_delay_scripts_interaction_only' ) );
		}

		/**
		 * Whether known inline third-party snippets are delayed too.
		 *
		 * @return bool
		 */
		public function is_delay_inline_enabled() {
			return ! empty( $this->settings->get( 'rlcp_delay_inline_snippets_enabled' ) );
		}

		/**
		 * Whether script deferral is enabled in settings.
		 *
		 * @return bool
		 */
		public function is_delay_enabled() {
			return ! empty( $this->settings->get( 'rlcp_delay_scripts_enabled' ) );
		}

		/**
		 * Handles that are never delayed.
		 *
		 * @return string[]
		 */
		public function delay_protected_handles() {
			$protected = apply_filters(
				'rlcp_delay_protected_handles',
				array( 'jquery', 'jquery-core', 'jquery-migrate' )
			);

			return array_map( 'strtolower', array_map( 'strval', (array) $protected ) );
		}

		/**
		 * Configured delay script handles.
		 *
		 * @return string[]
		 */
		public function delay_handles() {
			return $this->parse_lines( (string) $this->settings->get( 'rlcp_delay_script_handles', '' ), true );
		}

		/**
		 * Configured delay script URL fragments.
		 *
		 * @return string[]
		 */
		public function delay_urls() {
			return $this->parse_lines( (string) $this->settings->get( 'rlcp_delay_script_urls', '' ), false );
		}

		/**
		 * Whether a single script should be delayed until user interaction.
		 *
		 * @param string $handle Script handle.
		 * @param string $src    Script URL.
		 * @return bool
		 */
		public function should_delay( $handle, $src ) {
			if ( ! $this->is_delay_enabled() ) {
				return false;
			}

			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return false;
			}

			$handle = strtolower( (string) $handle );
			$src    = (string) $src;

			if ( '' === $src ) {
				return false;
			}

			if ( '' !== $handle && in_array( $handle, $this->delay_protected_handles(), true ) ) {
				return false;
			}

			$handles = $this->delay_handles();
			$should  = in_array( $handle, $handles, true ) || in_array( $handle . '-js', $handles, true );

			if ( ! $should ) {
				foreach ( $this->delay_urls() as $needle ) {
					if ( false !== stripos( $src, $needle ) ) {
						$should = true;
						break;
					}
				}
			}

			return (bool) apply_filters( 'rlcp_should_delay_script', $should, $handle, $src, $this );
		}

		/**
		 * Replace a matched script tag with an inert placeholder.
		 *
		 * @param string $tag Full tag string (may include inline text).
		 * @return string
		 */
		private function delay_script_tag( $tag ) {
			if ( ! preg_match( '/<script(?=[^>]*\ssrc=)[^>]*>/i', $tag, $matches ) ) {
				return $tag;
			}

			$script_tag = $matches[0];

			if ( ! preg_match( '/\ssrc=([\'"])(.*?)\1/i', $script_tag, $src_match ) ) {
				return $tag;
			}

			$script_src = html_entity_decode( $src_match[2], ENT_QUOTES );
			$id_attr    = '';

			if ( preg_match( '/\sid=([\'"])(.*?)\1/i', $script_tag, $id_match ) ) {
				$id_attr = ' id="' . esc_attr( $id_match[2] ) . '"';
			}

			$placeholder = '<script type="text/plain" data-rlcp-delay="1" data-rlcp-src="' . esc_url( $script_src ) . '"' . $id_attr . '>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Replaces an already enqueued script tag with a delayed placeholder.
			$pos         = strpos( $tag, $script_tag );

			if ( false === $pos ) {
				return $tag;
			}

			$this->has_delayed = true;

			return substr_replace( $tag, $placeholder, $pos, strlen( $script_tag ) );
		}

		/**
		 * Whether script deferral is enabled in settings.
		 *
		 * @return bool
		 */
		public function is_enabled() {
			return ! empty( $this->settings->get( 'rlcp_defer_scripts_enabled' ) );
		}

		/**
		 * Handles that are never deferred.
		 *
		 * @return string[]
		 */
		public function protected_handles() {
			$protected = apply_filters(
				'rlcp_defer_protected_handles',
				array( 'jquery', 'jquery-core', 'jquery-migrate' )
			);

			return array_map( 'strtolower', array_map( 'strval', (array) $protected ) );
		}

		/**
		 * Configured script handles.
		 *
		 * @return string[]
		 */
		public function configured_handles() {
			return $this->parse_lines( (string) $this->settings->get( 'rlcp_defer_script_handles', '' ), true );
		}

		/**
		 * Configured URL fragments.
		 *
		 * @return string[]
		 */
		public function configured_urls() {
			return $this->parse_lines( (string) $this->settings->get( 'rlcp_defer_script_urls', '' ), false );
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
		 * Whether a single script should receive the defer attribute.
		 *
		 * @param string $handle Script handle.
		 * @param string $src    Script URL.
		 * @return bool
		 */
		public function should_defer( $handle, $src ) {
			if ( ! $this->is_enabled() ) {
				return false;
			}

			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return false;
			}

			$handle = strtolower( (string) $handle );
			$src    = (string) $src;

			if ( '' === $src ) {
				return false;
			}

			if ( '' !== $handle && in_array( $handle, $this->protected_handles(), true ) ) {
				return false;
			}

			$handles = $this->configured_handles();
			$should  = in_array( $handle, $handles, true ) || in_array( $handle . '-js', $handles, true );

			if ( ! $should ) {
				foreach ( $this->configured_urls() as $needle ) {
					if ( false !== stripos( $src, $needle ) ) {
						$should = true;
						break;
					}
				}
			}

			return (bool) apply_filters( 'rlcp_should_defer_script', $should, $handle, $src, $this );
		}

		/**
		 * Add the defer attribute to matching script tags.
		 *
		 * @param string $tag    Script tag markup.
		 * @param string $handle Script handle.
		 * @param string $src    Script URL.
		 * @return string
		 */
		public function filter_script_tag( $tag, $handle, $src ) {
			$tag = (string) $tag;

			if ( $this->should_delay( $handle, $src ) ) {
				return $this->delay_script_tag( $tag );
			}

			if ( ! $this->should_defer( $handle, $src ) ) {
				return $tag;
			}

			// When a script has inline data attached, WordPress builds one string
			// containing the inline <script> tag(s) and the external tag. Target
			// the external tag (the one with a src attribute) only.
			if ( ! preg_match( '/<script(?=[^>]*\ssrc=)[^>]*>/i', $tag, $matches ) ) {
				return $tag;
			}

			$script_tag = $matches[0];

			if ( preg_match( '/\s(?:defer|async)(?=[\s>=])/i', $script_tag ) ) {
				return $tag;
			}

			$new_tag = (string) preg_replace( '/^<script/i', '<script defer', $script_tag, 1 );
			$pos     = strpos( $tag, $script_tag );

			if ( false === $pos ) {
				return $tag;
			}

			return substr_replace( $tag, $new_tag, $pos, strlen( $script_tag ) );
		}

		/**
		 * Markup for the loader that restores delayed scripts on interaction.
		 *
		 * When "interaction only" is enabled the loader has no timer, so scripts
		 * such as analytics tags are fetched only after a real user action.
		 *
		 * @return string
		 */
		public function get_loader_script() {
			$auto = $this->is_delay_interaction_only()
				? ''
				: "\n\t\t\t\tfunction autoLoad() {\n\t\t\t\t\twindow.setTimeout(loadDelayed, 2500);\n\t\t\t\t}\n\n\t\t\t\tif ('complete' === document.readyState) {\n\t\t\t\t\tautoLoad();\n\t\t\t\t} else {\n\t\t\t\t\twindow.addEventListener('load', autoLoad);\n\t\t\t\t}";

			$script = <<<'RLCP_DELAY_LOADER'
<script id="rlcp-delay-loader">
(function () {
	var started = false;
	var events = ['keydown', 'mousedown', 'mousemove', 'pointerdown', 'touchstart', 'scroll', 'wheel'];

	function loadDelayed() {
		if (started) {
			return;
		}

		started = true;

		var placeholders = document.querySelectorAll('script[data-rlcp-delay="1"]');

		for (var i = 0; i < placeholders.length; i++) {
			var old = placeholders[i];
			var src = old.getAttribute('data-rlcp-src');
			var inline = old.getAttribute('data-rlcp-inline');
			var s = document.createElement('script');

			if (src) {
				s.src = src;
				s.async = true;
			} else if (inline) {
				s.text = old.textContent;
			} else {
				continue;
			}

			var id = old.getAttribute('id');

			if (id) {
				s.id = id;
			}

			if (old.parentNode) {
				old.parentNode.insertBefore(s, old.nextSibling);
				old.parentNode.removeChild(old);
			}
		}

		for (var j = 0; j < events.length; j++) {
			window.removeEventListener(events[j], loadDelayed);
		}
	}

	for (var k = 0; k < events.length; k++) {
		window.addEventListener(events[k], loadDelayed, { passive: true, once: true });
	}
/*RLCP_AUTO_START*/
}());
</script>
RLCP_DELAY_LOADER;

			return str_replace( '/*RLCP_AUTO_START*/', $auto, $script );
		}

		/**
		 * Print the small loader that restores delayed scripts on interaction.
		 *
		 * @return void
		 */
		public function print_delay_loader() {
			if ( $this->loader_printed || ! $this->has_delayed ) {
				return;
			}

			$this->loader_printed = true;

			echo $this->get_loader_script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		/**
		 * URL fragments of inline/external snippets rewritten in the final HTML.
		 *
		 * @return string[]
		 */
		public function inline_snippet_fragments() {
			$defaults = array(
				'googletagmanager.com/gtm.js',
				'accounts.google.com/gsi/client',
			);

			$fragments = (array) apply_filters( 'rlcp_delay_inline_fragments', $defaults, $this );

			return array_values( array_filter( array_map( 'strval', $fragments ) ) );
		}

		/**
		 * Start output buffering when inline snippet delaying is active.
		 *
		 * @return void
		 */
		public function maybe_start_buffer() {
			if ( ! $this->is_delay_enabled() || ! $this->is_delay_inline_enabled() ) {
				return;
			}

			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return;
			}

			if ( is_feed() || is_robots() || is_trackback() || is_embed() ) {
				return;
			}

			if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
				return;
			}

			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : '';

			if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
				return;
			}

			ob_start( array( $this, 'filter_output' ) );
		}

		/**
		 * Rewrite known third-party snippets in the final HTML.
		 *
		 * @param string $html Buffered HTML.
		 * @return string
		 */
		public function filter_output( $html ) {
			if ( ! is_string( $html ) || '' === $html || false === stripos( $html, '</body>' ) ) {
				return $html;
			}

			foreach ( $this->inline_snippet_fragments() as $fragment ) {
				$html = $this->delay_script_snippet( $html, $fragment );
			}

			if ( false !== strpos( $html, 'data-rlcp-delay="1"' ) && false === strpos( $html, 'id="rlcp-delay-loader"' ) ) {
				$pos = strripos( $html, '</body>' );

				if ( false !== $pos ) {
					$html = substr( $html, 0, $pos ) . $this->get_loader_script() . substr( $html, $pos );
				}
			}

			return $html;
		}

		/**
		 * Convert a script element containing the fragment into an inert placeholder.
		 *
		 * @param string $html     HTML document.
		 * @param string $fragment URL fragment identifying the snippet.
		 * @return string
		 */
		private function delay_script_snippet( $html, $fragment ) {
			$offset = 0;

			for ( $guard = 0; $guard < 25; $guard++ ) {
				$pos = strpos( $html, $fragment, $offset );

				if ( false === $pos ) {
					break;
				}

				$open       = strrpos( substr( $html, 0, $pos ), '<script' );
				$prev_close = strrpos( substr( $html, 0, $pos ), '</script>' );
				$tag_end    = false === $open ? false : strpos( $html, '>', $open );
				$close      = false === $tag_end ? false : strpos( $html, '</script>', $tag_end );

				if (
					false === $open
					|| false === $tag_end
					|| false === $close
					|| $close < $pos
					|| ( false !== $prev_close && $prev_close > $open )
				) {
					$offset = $pos + strlen( $fragment );
					continue;
				}

				$opening = substr( $html, $open, $tag_end - $open + 1 );
				$body    = substr( $html, $tag_end + 1, $close - $tag_end - 1 );

				if ( false !== stripos( $opening, 'data-rlcp-delay' ) ) {
					$offset = $close + 9;
					continue;
				}

				$has_src = (bool) preg_match( '/\ssrc=([\'"])(.*?)\1/i', $opening, $src_match );

				if ( $pos < $tag_end ) {
					// The fragment sits inside the opening tag: external snippet.
					if ( ! $has_src || false === strpos( $src_match[2], $fragment ) || '' !== trim( $body ) ) {
						$offset = $pos + strlen( $fragment );
						continue;
					}

					$placeholder = '<script type="text/plain" data-rlcp-delay="1" data-rlcp-src="' . esc_url( html_entity_decode( $src_match[2], ENT_QUOTES ) ) . '"></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Replaces a matched third-party script snippet with a delayed placeholder.
				} else {
					// The fragment sits inside the script body: inline snippet.
					if ( $has_src || preg_match( '/\stype=([\'"])(?!text\/javascript|application\/javascript)/i', $opening ) ) {
						$offset = $close + 9;
						continue;
					}

					$placeholder = '<script type="text/plain" data-rlcp-delay="1" data-rlcp-inline="1">' . $body . '</script>';
				}

				$html   = substr( $html, 0, $open ) . $placeholder . substr( $html, $close + 9 );
				$offset = $open + strlen( $placeholder );
			}

			return $html;
		}
	}
}
