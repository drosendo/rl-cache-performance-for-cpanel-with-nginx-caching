<?php
/**
 * Admin UI for RL Cache Performance.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Admin' ) ) {

	/**
	 * Renders the admin screen, settings and action handlers.
	 */
	final class RLCP_Admin {

		const PAGE_SLUG         = 'rl-cache-performance-for-cpanel-with-nginx-caching';
		const RECOMMENDED_SLUG  = 'rlcp-recommended-settings';
		const ACTION_PURGE      = 'rlcp_purge';
		const ACTION_TEST       = 'rlcp_test';
		const ACTION_STATE      = 'rlcp_state';
		const ACTION_EXPORT     = 'rlcp_export';
		const ACTION_IMPORT     = 'rlcp_import';
		const ACTION_PAGE_CACHE = 'rlcp_page_cache';
		const FLASH_KEY         = 'rlcp_flash_';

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
		 * Disk cache engine.
		 *
		 * @var RLCP_Disk_Cache|null
		 */
		private $disk_cache;

		/**
		 * Disk Cache statistics memoised for the current admin request.
		 *
		 * @var array|null
		 */
		private $disk_stats = null;

		/**
		 * Register admin hooks.
		 *
		 * @param RLCP_Settings   $settings Settings store.
		 * @param RLCP_Purger     $purger   Purge queue runner.
		 * @param RLCP_Client     $client     cPanel API client.
		 * @param RLCP_Status     $status     Status store.
		 * @param RLCP_Disk_Cache $disk_cache Disk cache engine.
		 */
		public function __construct(
			RLCP_Settings $settings,
			RLCP_Purger $purger,
			RLCP_Client $client,
			RLCP_Status $status,
			$disk_cache = null
		) {
			$this->settings   = $settings;
			$this->purger     = $purger;
			$this->client     = $client;
			$this->status     = $status;
			$this->disk_cache = $disk_cache instanceof RLCP_Disk_Cache ? $disk_cache : null;

			add_action( 'admin_menu', array( $this, 'add_page' ) );
			add_action( 'admin_menu', array( $this, 'maybe_redirect_legacy_urls' ), 100 );
			add_action( 'admin_init', array( $this, 'maybe_redirect_legacy_page' ), 1 );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_action( 'admin_init', array( $this, 'maybe_handle_form_post' ), 5 );
			add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_node' ), 100 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_action( 'admin_footer', array( $this, 'maybe_render_licence_modal' ) );
			add_action( 'admin_post_' . self::ACTION_PURGE, array( $this, 'handle_admin_bar_purge' ) );
			add_action( 'admin_post_' . self::ACTION_EXPORT, array( $this, 'handle_export_settings' ) );
			add_action( 'admin_post_' . self::ACTION_IMPORT, array( $this, 'handle_import_settings' ) );
			add_action( 'admin_post_' . self::ACTION_PAGE_CACHE, array( $this, 'handle_page_cache_action' ) );
			add_action( 'admin_notices', array( $this, 'render_flash_notice' ) );
			add_action( 'update_option_' . RLCP_Settings::OPTION_NAME, array( $this, 'on_option_updated' ), 10, 2 );
			add_action( 'add_option_' . RLCP_Settings::OPTION_NAME, array( $this, 'on_option_added' ), 10, 2 );
			add_filter( 'plugin_action_links_' . $this->plugin_basename(), array( $this, 'add_settings_link' ) );
			add_filter( 'admin_footer_text', array( $this, 'filter_admin_footer_text' ), PHP_INT_MAX );
		}

		/**
		 * Plugin basename used for the Settings action link.
		 *
		 * @return string
		 */
		private function plugin_basename() {
			return defined( 'RLCP_BASENAME' )
				? RLCP_BASENAME
				: 'rl-cache-performance-for-cpanel-with-nginx-caching/rl-cache-performance-for-cpanel-with-nginx-caching.php';
		}

		/**
		 * Menu icon: monochrome SVG data URI, with a Dashicon fallback.
		 *
		 * @return string
		 */
		private function menu_icon() {
			$file = RLCP_DIR . 'assets/images/menu-icon.svg';

			if ( is_readable( $file ) ) {
				$svg = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

				if ( '' !== trim( $svg ) ) {
					return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI for the admin menu icon.
				}
			}

			return 'dashicons-update';
		}

		/**
		 * Disk Cache statistics memoised for the current request.
		 *
		 * @return array|null
		 */
		private function disk_stats() {
			if ( null === $this->disk_stats && $this->disk_cache ) {
				$this->disk_stats = $this->disk_cache->stats();
			}

			return $this->disk_stats;
		}

		/**
		 * Label for the admin bar clear-cache item, or an empty string when no
		 * cache backend is available to clear.
		 *
		 * @return string
		 */
		private function clear_cache_menu_label() {
			if ( $this->disk_cache && $this->disk_cache->is_active() ) {
				return __( 'Clear Disk Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			if ( $this->settings->is_configured() ) {
				return __( 'Clear NGINX Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			return '';
		}

		/**
		 * Redirect old Settings and menu URLs to the top-level RL Cache menu.
		 *
		 * @return void
		 */
		public function maybe_redirect_legacy_page() {
			if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			global $pagenow;

			if ( ! in_array( $pagenow, array( 'options-general.php', 'admin.php' ), true ) ) {
				return;
			}

			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

			if ( 'options-general.php' === $pagenow ) {
				if ( ! in_array( $page, array( self::PAGE_SLUG, 'cpanel-nginx-cache' ), true ) ) {
					return;
				}
			} elseif ( 'cpanel-nginx-cache' !== $page ) {
				return;
			}

			if ( 'POST' === $request_method ) {
				return;
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
			exit;
		}

		/**
		 * Redirect old recommended and tab URLs to the current screens.
		 *
		 * Runs on admin_menu before WordPress validates that the requested
		 * admin page is registered.
		 *
		 * @return void
		 */
		public function maybe_redirect_legacy_urls() {
			if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy URL redirect.
			$page           = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
			$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

			if ( 'POST' === $request_method ) {
				return;
			}

			if ( self::RECOMMENDED_SLUG === $page ) {
				wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#rlcp-tab-recommended' ) );
				exit;
			}

			if ( self::PAGE_SLUG !== $page ) {
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy tab redirect.
			$legacy_tab = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( (string) $_GET['subtab'] ) ) : '';
			if ( '' === $legacy_tab ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy tab redirect.
				$legacy_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
			}

			if ( '' === $legacy_tab ) {
				return;
			}

			$map = array(
				'settings'             => 'rlcp-tab-connection',
				'settings-api'         => 'rlcp-tab-connection',
				'api'                  => 'rlcp-tab-connection',
				'credentials'          => 'rlcp-tab-connection',
				'connection'           => 'rlcp-tab-connection',
				'page-cache'           => 'rlcp-tab-page_cache',
				'page_cache'           => 'rlcp-tab-page_cache',
				'settings-page_cache'  => 'rlcp-tab-page_cache',
				'settings-purge'       => 'rlcp-settings-purge',
				'purge'                => 'rlcp-settings-purge',
				'automatic-purge'      => 'rlcp-settings-purge',
				'settings-headers'     => 'rlcp-settings-headers',
				'headers'              => 'rlcp-settings-headers',
				'cache-headers'        => 'rlcp-settings-headers',
				'settings-scripts'     => 'rlcp-settings-scripts',
				'scripts'              => 'rlcp-settings-scripts',
				'settings-async_css'   => 'rlcp-settings-async_css',
				'async_css'            => 'rlcp-settings-async_css',
				'async-css'            => 'rlcp-settings-async_css',
				'css'                  => 'rlcp-settings-async_css',
				'settings-preload'     => 'rlcp-tab-preload',
				'preload'              => 'rlcp-tab-preload',
				'settings-lcp_lazy'    => 'rlcp-tab-lcp_lazy',
				'lcp_lazy'             => 'rlcp-tab-lcp_lazy',
				'lcp-lazy'             => 'rlcp-tab-lcp_lazy',
				'recommended'          => 'rlcp-tab-recommended',
				'recommended-settings' => 'rlcp-tab-recommended',
				'licence'              => 'rlcp-tab-licence',
				'license'              => 'rlcp-tab-licence',
				'overview'             => 'rlcp-tab-overview',
				'activity'             => 'rlcp-tab-activity',
				'transfer'             => 'rlcp-tab-transfer',
				'import-export'        => 'rlcp-tab-transfer',
			);

			if ( ! isset( $map[ $legacy_tab ] ) ) {
				return;
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#' . $map[ $legacy_tab ] ) );
			exit;
		}

		/**
		 * Add a Settings link on the Plugins screen.
		 *
		 * @param array $links Existing action links.
		 * @return array
		 */
		public function add_settings_link( $links ) {
			$links = is_array( $links ) ? $links : array();

			if ( ! current_user_can( 'manage_options' ) ) {
				return $links;
			}

			array_unshift(
				$links,
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . '</a>'
			);

			return $links;
		}

		/**
		 * Admin footer text for this screen only.
		 *
		 * @param string $text Default footer text.
		 * @return string
		 */
		public function filter_admin_footer_text( $text ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

			if ( $screen && in_array( $screen->id, array( 'toplevel_page_' . self::PAGE_SLUG, 'settings_page_' . self::PAGE_SLUG ), true ) ) {
				return esc_html__( 'RL Cache Performance by RosendoLabs.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			return $text;
		}

		/**
		 * Inline monochrome SVG for the admin bar node.
		 *
		 * @return string
		 */
		private function admin_bar_icon() {
			$file = RLCP_DIR . 'assets/images/menu-icon.svg';

			if ( ! is_readable( $file ) ) {
				return '';
			}

			$svg = trim( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( '' === $svg ) {
				return '';
			}

			return '<span class="ab-icon rlcp-admin-bar-icon" aria-hidden="true">' . $svg . '</span>';
		}

		// ------------------------------------------------------------------
		// Registration
		// ------------------------------------------------------------------

		/**
		 * Register the top-level RL Cache menu.
		 *
		 * @return void
		 */
		public function add_page() {
			add_menu_page(
				__( 'RL Cache Performance', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				__( 'RL Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'manage_options',
				self::PAGE_SLUG,
				array( $this, 'render_page' ),
				$this->menu_icon(),
				81
			);
		}

		/**
		 * Whether the Premium edition is running with an active licence.
		 *
		 * @return bool
		 */
		private function is_premium_active() {
			if ( function_exists( 'rcpfcwnc_fs' ) ) {
				$fs = rcpfcwnc_fs();

				return is_object( $fs )
					&& method_exists( $fs, 'is_premium' )
					&& $fs->is_premium()
					&& method_exists( $fs, 'can_use_premium_code' )
					&& $fs->can_use_premium_code();
			}

			return false;
		}

		/**
		 * Freemius in-plugin upgrade URL, or an empty string when unavailable.
		 *
		 * @return string
		 */
		private function premium_upgrade_url() {
			if ( function_exists( 'rcpfcwnc_fs' ) && is_object( rcpfcwnc_fs() ) && method_exists( rcpfcwnc_fs(), 'get_upgrade_url' ) ) {
				$url = (string) rcpfcwnc_fs()->get_upgrade_url();

				if ( '' !== $url ) {
					return $url;
				}
			}

			return '';
		}

		/**
		 * Button label for the Premium info panels and Overview card.
		 *
		 * @return string
		 */
		private function premium_upgrade_label() {
			if ( function_exists( 'rcpfcwnc_fs' ) && is_object( rcpfcwnc_fs() ) ) {
				$fs = rcpfcwnc_fs();

				if ( method_exists( $fs, 'is_trial' ) && $fs->is_trial() ) {
					return __( 'Renew licence', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
				}

				if ( method_exists( $fs, '_get_license' ) ) {
					$license = $fs->_get_license();

					if ( is_object( $license ) && method_exists( $license, 'is_valid' ) && ! $license->is_valid() ) {
						return __( 'Renew licence', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
					}
				}
			}

			return __( 'Upgrade to Premium', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
		}

		/**
		 * Render the Premium info panel used for the three Premium tabs on sites
		 * without an active Premium licence.
		 *
		 * @param string $key recommended|preload|lcp_lazy.
		 * @return void
		 */
		private function render_premium_info_panel( $key ) {
			$panels = array(
				'recommended' => array(
					'title'    => __( 'Recommended Settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'lead'     => __( 'Scans your public CSS and JavaScript locally, previews a conservative optimisation profile and applies it only when you click Apply.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'benefits' => array(
						__( 'Local scan of the homepage and up to five public URLs you choose.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Conservative protection rules for render-blocking CSS, forms, payments, WooCommerce, login, CAPTCHAs and cookie consent.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Preview diff with the reason for every decision, editable exclusions and optional AI explanations through WordPress Connectors.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'One-click apply with an automatic snapshot, rollback on failure, up to ten restorable backups and optional PageSpeed comparisons.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					),
					'image'    => 'preview-recommended.webp',
					'alt'      => __( 'Recommended Settings premium screen with the performance overview, local scan preview and tracked pages.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				),
				'preload'     => array(
					'title'    => __( 'Smart Cache Preload', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'lead'     => __( 'Keeps the NGINX page cache warm by requesting your own public URLs after purges, content changes and on a schedule.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'benefits' => array(
						__( 'Builds a same-site URL queue from WordPress core, Yoast, Rank Math or SEOPress sitemaps, plus your homepage and selected post types and taxonomies.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Warms pages in small batches after a full purge, after post or product updates and after approved comments, with an optional scheduled full re-warm.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Records the HTTP response and cache status (MISS, HIT or BYPASS) for every request, with a last-results table and an errors filter.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Uses Action Scheduler when available or WP-Cron otherwise, with a lock, a 10-second request timeout, no redirects and a stop after repeated server errors.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					),
					'image'    => 'preview-preload.webp',
					'alt'      => __( 'Smart Cache Preload premium screen with the warm-up status card, last results table and preload settings.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				),
				'lcp_lazy'    => array(
					'title'    => __( 'LCP & Lazy Load Optimization', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'lead'     => __( 'Improves Largest Contentful Paint and defers off-screen media using first-party browser signals.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'benefits' => array(
						__( 'A tiny anonymous beacon measures the LCP element on public cacheable pages without external services, cookies or personal data.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Preloads the stored LCP image or background image, adds fetchpriority="high" and removes lazy loading from that image only.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Adds native lazy loading to images and iframes below the fold while protecting LCP images, product galleries, sliders and your exclusion lists.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Replaces YouTube and Vimeo iframes with a lightweight thumbnail and play button that loads the video only after a click.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					),
					'image'    => 'preview-lcp.webp',
					'alt'      => __( 'LCP & Lazy Load premium screen with the optimization toggles, exclusion lists and detected LCP data table.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				),
			);

			if ( ! isset( $panels[ $key ] ) ) {
				return;
			}

			$panel       = $panels[ $key ];
			$upgrade_url = $this->premium_upgrade_url();
			$label       = $this->premium_upgrade_label();
			$preview_url = RLCP_URL . 'assets/admin/premium-previews/' . $panel['image'];
			?>
			<section class="rlcp-card rlcp-premium-intro rlcp-premium-tab-intro">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title"><?php echo esc_html( $panel['title'] ); ?></h2>
					<span class="rlcp-premium-badge"><?php esc_html_e( 'Premium', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
				</div>
				<div class="rlcp-card__body">
					<p class="rlcp-premium-intro__lead"><?php echo esc_html( $panel['lead'] ); ?></p>
					<ul class="rlcp-premium-list">
						<?php foreach ( $panel['benefits'] as $benefit ) : ?>
							<li><?php echo esc_html( $benefit ); ?></li>
						<?php endforeach; ?>
					</ul>
					<div class="rlcp-premium-preview">
						<?php if ( '' !== $upgrade_url ) : ?>
							<a class="rlcp-premium-preview-link" href="<?php echo esc_url( $upgrade_url ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: premium feature name. */ __( 'Upgrade to unlock %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), $panel['title'] ) ); ?>">
						<?php else : ?>
							<span class="rlcp-premium-preview-link">
						<?php endif; ?>
							<img class="rlcp-premium-preview__image" src="<?php echo esc_url( $preview_url ); ?>" alt="<?php echo esc_attr( $panel['alt'] ); ?>" width="1200" height="936" loading="lazy" decoding="async" />
							<span class="rlcp-premium-preview__overlay" aria-hidden="true">
								<span class="rlcp-premium-preview__lock">
									<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg>
								</span>
								<span class="rlcp-premium-preview__label"><?php esc_html_e( 'Available in Premium', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
							</span>
						<?php if ( '' !== $upgrade_url ) : ?>
							</a>
						<?php else : ?>
							</span>
						<?php endif; ?>
					</div>
					<?php $licence = RLCP_License::state(); ?>
					<?php if ( '' !== $upgrade_url || ! empty( $licence['can_activate'] ) ) : ?>
						<p class="rlcp-premium-intro__action">
							<?php if ( '' !== $upgrade_url ) : ?>
								<a class="button button-primary rlcp-btn rlcp-btn--primary" href="<?php echo esc_url( $upgrade_url ); ?>"><?php echo esc_html( $label ); ?></a>
							<?php endif; ?>
							<?php $this->render_licence_quick_actions( $licence ); ?>
						</p>
					<?php endif; ?>
				</div>
			</section>
			<?php
		}

		/**
		 * Small Premium card on the Overview tab for sites without a licence.
		 *
		 * @return void
		 */
		private function render_premium_overview_card() {
			$upgrade_url = $this->premium_upgrade_url();
			$label       = $this->premium_upgrade_label();
			?>
			<section class="rlcp-card rlcp-premium-overview-card">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title"><?php esc_html_e( 'Premium features', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<span class="rlcp-premium-badge"><?php esc_html_e( 'Premium', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
				</div>
				<div class="rlcp-card__body">
					<p class="rlcp-premium-overview-card__lead"><?php esc_html_e( 'More optimisation tools are available in the Premium edition. The free features above remain unlimited.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					<ul class="rlcp-premium-list">
						<li><strong><?php esc_html_e( 'Recommended Settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong> — <?php esc_html_e( 'local scan, conservative profile preview, one-click apply with snapshot, backups and optional PageSpeed checks.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
						<li><strong><?php esc_html_e( 'Preload', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong> — <?php esc_html_e( 'keeps the NGINX cache warm from your own sitemap, after purges and on a schedule.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
						<li><strong><?php esc_html_e( 'LCP & Lazy Load', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong> — <?php esc_html_e( 'measures the LCP element on this site, preloads it and lazy-loads below-the-fold media.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
					</ul>
					<?php $licence = RLCP_License::state(); ?>
					<?php if ( '' !== $upgrade_url || ! empty( $licence['can_activate'] ) ) : ?>
						<p class="rlcp-premium-overview-card__action">
							<?php if ( '' !== $upgrade_url ) : ?>
								<a class="button button-primary rlcp-btn rlcp-btn--primary" href="<?php echo esc_url( $upgrade_url ); ?>"><?php echo esc_html( $label ); ?></a>
							<?php endif; ?>
							<?php $this->render_licence_quick_actions( $licence ); ?>
						</p>
					<?php endif; ?>
				</div>
			</section>
			<?php
		}

		/**
		 * Render the Freemius licence key dialog in the admin footer of this screen.
		 *
		 * Freemius prints the activation dialog on the Plugins screen only. The
		 * Licence screen and the Premium cards open the same dialog from here.
		 *
		 * @return void
		 */
		public function maybe_render_licence_modal() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

			if ( ! $screen || 'toplevel_page_' . self::PAGE_SLUG !== (string) $screen->id ) {
				return;
			}

			$licence = RLCP_License::state();

			if ( empty( $licence['can_activate'] ) || ! function_exists( 'rcpfcwnc_fs' ) ) {
				return;
			}

			$fs = rcpfcwnc_fs();

			if ( is_object( $fs ) && method_exists( $fs, '_add_license_activation_dialog_box' ) ) {
				$fs->_add_license_activation_dialog_box();
			}
		}

		/**
		 * Button that opens the Freemius licence key dialog.
		 *
		 * @param array  $licence Licence state from RLCP_License::state().
		 * @param string $label   Button label.
		 * @param string $style   Button classes.
		 * @return void
		 */
		private function render_licence_trigger( array $licence, $label, $style = 'button rlcp-btn' ) {
			if ( empty( $licence['can_activate'] ) || '' === $licence['affix'] ) {
				return;
			}

			printf(
				'<button type="button" class="%1$s activate-license-trigger %2$s">%3$s</button>',
				esc_attr( $style ),
				esc_attr( $licence['affix'] ),
				esc_html( $label )
			);
		}

		/**
		 * Licence key button and Licence screen link for the Premium cards.
		 *
		 * @param array $licence Licence state from RLCP_License::state().
		 * @return void
		 */
		private function render_licence_quick_actions( array $licence ) {
			if ( ! empty( $licence['can_activate'] ) ) {
				$this->render_licence_trigger(
					$licence,
					__( 'Enter licence key', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'button rlcp-btn rlcp-btn--secondary'
				);
			}

			printf(
				'<a class="rlcp-licence-link" href="#rlcp-tab-licence">%s</a>',
				esc_html__( 'Licence & account', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Render the Licence screen: licence status, key entry and account links.
		 *
		 * @return void
		 */
		private function render_licence_panel() {
			$licence = RLCP_License::state();

			if ( empty( $licence['available'] ) ) {
				?>
				<section class="rlcp-card rlcp-licence-card" aria-labelledby="rlcp-licence-title">
					<div class="rlcp-card__head">
						<h2 class="rlcp-card__title" id="rlcp-licence-title"><?php esc_html_e( 'Licence & account', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					</div>
					<div class="rlcp-card__body">
						<p><?php esc_html_e( 'The licensing library did not load on this site, so the licence status cannot be read. Deactivate and activate the plugin again to reload it.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					</div>
				</section>
				<?php
				return;
			}

			if ( $licence['licensed'] && $licence['trial'] ) {
				$lead = __( 'Premium is running on a trial licence. Enter a paid licence key before the trial ends to keep the Premium screens and updates active.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( $licence['licensed'] ) {
				$lead = __( 'Premium is active on this site. The licence belongs to the Freemius account connected to this installation.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( $licence['free_build'] ) {
				$lead = __( 'This is the free version of the plugin. Licence keys are activated in the Premium version: connect your Freemius account to download the Premium package you bought, then enter the key on this site.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} else {
				$lead = __( 'No licence is active on this site yet. Enter the licence key from your purchase email to unlock the Premium screens, updates and support.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}
			?>
			<section class="rlcp-card rlcp-licence-card" aria-labelledby="rlcp-licence-title">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title" id="rlcp-licence-title"><?php esc_html_e( 'Licence & account', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<span class="rlcp-pill rlcp-pill--<?php echo esc_attr( $licence['tone'] ); ?>"><?php echo esc_html( $licence['status'] ); ?></span>
				</div>
				<div class="rlcp-card__body">
					<p class="rlcp-licence__lead"><?php echo esc_html( $lead ); ?></p>

					<?php if ( '' !== $licence['plan'] || '' !== $licence['expires'] ) : ?>
						<dl class="rlcp-facts rlcp-licence__facts">
							<?php if ( '' !== $licence['plan'] ) : ?>
								<div class="rlcp-facts__row">
									<dt class="rlcp-facts__label"><?php esc_html_e( 'Plan', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></dt>
									<dd class="rlcp-facts__value"><?php echo esc_html( $licence['plan'] ); ?></dd>
								</div>
							<?php endif; ?>
							<div class="rlcp-facts__row">
								<dt class="rlcp-facts__label"><?php esc_html_e( 'Licence expiry', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></dt>
								<dd class="rlcp-facts__value"><?php echo esc_html( '' !== $licence['expires'] ? $licence['expires'] : __( 'Lifetime licence', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ); ?></dd>
							</div>
						</dl>
					<?php endif; ?>

					<div class="rlcp-actions rlcp-licence__actions">
						<?php
						if ( ! empty( $licence['can_activate'] ) ) {
							$this->render_licence_trigger(
								$licence,
								$licence['licensed']
									? __( 'Change licence key', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
									: __( 'Enter licence key', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'button button-primary rlcp-btn rlcp-btn--primary'
							);
						} elseif ( '' !== $licence['upgrade_url'] ) {
							printf(
								'<a class="button button-primary rlcp-btn rlcp-btn--primary" href="%1$s">%2$s</a>',
								esc_url( $licence['upgrade_url'] ),
								esc_html( $this->premium_upgrade_label() )
							);
						}

						if ( '' !== $licence['account_url'] ) {
							printf(
								'<a class="button rlcp-btn" href="%1$s">%2$s</a>',
								esc_url( $licence['account_url'] ),
								esc_html__( 'Manage account', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
							);
						}

						if ( '' !== $licence['connect_url'] ) {
							printf(
								'<a class="button rlcp-btn" href="%1$s">%2$s</a>',
								esc_url( $licence['connect_url'] ),
								esc_html__( 'Connect account', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
							);
						}

						if ( ! empty( $licence['can_activate'] ) && ! $licence['licensed'] && '' !== $licence['upgrade_url'] ) {
							printf(
								'<a class="button rlcp-btn" href="%1$s">%2$s</a>',
								esc_url( $licence['upgrade_url'] ),
								esc_html__( 'Buy a licence', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
							);
						}
						?>
					</div>

					<h3 class="rlcp-licence__subtitle"><?php esc_html_e( 'Where to find your licence key', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h3>
					<ul class="rlcp-licence__notes">
						<li><?php esc_html_e( 'The key is in the purchase email from Freemius and in your Freemius account under Licences.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
						<li><?php esc_html_e( 'Entering a licence key or connecting an account sends this site address, the WordPress and PHP versions, the plugin version and your Freemius account email to Freemius. No cPanel credentials, page content or order data are sent.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
						<li><?php esc_html_e( 'Connecting is optional: all free features keep working without a Freemius account.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
					</ul>
				</div>
			</section>
			<?php
		}

		/**
		 * Register the option, sections, and fields.
		 *
		 * @return void
		 */
		public function register_settings() {
			register_setting(
				RLCP_Settings::OPTION_GROUP,
				RLCP_Settings::OPTION_NAME,
				array(
					'type'              => 'array',
					'sanitize_callback' => array( $this->settings, 'sanitize' ),
					'default'           => array(),
				)
			);

			add_settings_section(
				'rlcp_api_section',
				__( 'API Configuration', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				array( $this, 'render_api_section_intro' ),
				self::PAGE_SLUG
			);

			$api_fields = array(
				'rlcp_cpanel_url'         => array( __( 'cPanel URL', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_url_field' ),
				'rlcp_cpanel_username'    => array( __( 'cPanel account username', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_username_field' ),
				'rlcp_cpanel_auth_method' => array( __( 'Authentication Method', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_auth_method_field' ),
				'rlcp_cpanel_password'    => array( __( 'Password / API Token', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_secret_field' ),
				'rlcp_cpanel_verify_ssl'  => array( __( 'SSL Verification', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_verify_ssl_field' ),
				'rlcp_cpanel_allow_http'  => array( __( 'Allow insecure HTTP', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_allow_http_field' ),
			);

			foreach ( $api_fields as $id => $field ) {
				add_settings_field(
					$id,
					$field[0],
					array( $this, $field[1] ),
					self::PAGE_SLUG,
					'rlcp_api_section'
				);
			}

			add_settings_section(
				'rlcp_purge_section',
				__( 'Automatic Purge Settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				array( $this, 'render_purge_section_intro' ),
				self::PAGE_SLUG
			);

			$purge_fields = array(
				'rlcp_cpanel_auto_clear' => array( __( 'Enable Automatic Background Purge', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_auto_clear_field' ),
				'rlcp_purge_events'      => array( __( 'Trigger Events', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_triggers_field' ),
				'rlcp_queue_delay'       => array( __( 'Background Queue Delay', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_queue_delay_field' ),
			);

			foreach ( $purge_fields as $id => $field ) {
				add_settings_field(
					$id,
					$field[0],
					array( $this, $field[1] ),
					self::PAGE_SLUG,
					'rlcp_purge_section'
				);
			}

			add_settings_section(
				'rlcp_headers_section',
				__( 'Front-End Cache Headers', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				array( $this, 'render_headers_section_intro' ),
				self::PAGE_SLUG
			);

			$header_fields = array(
				'rlcp_cache_headers_enabled' => array( __( 'Manage Cache Headers', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_cache_headers_enabled_field' ),
				'rlcp_excluded_paths'        => array( __( 'Excluded Paths', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_cache_excluded_paths_field' ),
				'rlcp_excluded_page_ids'     => array( __( 'Excluded Page IDs', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_cache_excluded_page_ids_field' ),
				'rlcp_cache_max_age'         => array( __( 'Public Max-Age', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_cache_max_age_field' ),
			);

			foreach ( $header_fields as $id => $field ) {
				add_settings_field(
					$id,
					$field[0],
					array( $this, $field[1] ),
					self::PAGE_SLUG,
					'rlcp_headers_section'
				);
			}

			add_settings_section(
				'rlcp_scripts_section',
				__( 'Script Defer & Delay', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				array( $this, 'render_scripts_section_intro' ),
				self::PAGE_SLUG
			);

			$script_fields = array(
				'rlcp_defer_scripts_enabled'          => array( __( 'Defer Scripts', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_defer_scripts_enabled_field' ),
				'rlcp_defer_script_handles'           => array( __( 'Script Handles', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_defer_script_handles_field' ),
				'rlcp_defer_script_urls'              => array( __( 'Script URL Fragments', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_defer_script_urls_field' ),
				'rlcp_delay_scripts_enabled'          => array( __( 'Delay Scripts', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_delay_scripts_enabled_field' ),
				'rlcp_delay_script_handles'           => array( __( 'Delay Script Handles', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_delay_script_handles_field' ),
				'rlcp_delay_script_urls'              => array( __( 'Delay Script URL Fragments', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_delay_script_urls_field' ),
				'rlcp_delay_scripts_interaction_only' => array( __( 'Delay Until Interaction Only', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_delay_scripts_interaction_only_field' ),
				'rlcp_delay_inline_snippets_enabled'  => array( __( 'Delay Inline Snippets', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_delay_inline_snippets_enabled_field' ),
			);

			foreach ( $script_fields as $id => $field ) {
				add_settings_field(
					$id,
					$field[0],
					array( $this, $field[1] ),
					self::PAGE_SLUG,
					'rlcp_scripts_section'
				);
			}

			add_settings_section(
				'rlcp_async_css_section',
				__( 'Async CSS', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				array( $this, 'render_async_css_section_intro' ),
				self::PAGE_SLUG
			);

			$async_css_fields = array(
				'rlcp_async_css_enabled'   => array( __( 'Async CSS', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_async_css_enabled_field' ),
				'rlcp_async_style_handles' => array( __( 'Style Handles', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_async_style_handles_field' ),
				'rlcp_async_style_urls'    => array( __( 'Style URL Fragments', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), 'render_async_style_urls_field' ),
			);

			foreach ( $async_css_fields as $id => $field ) {
				add_settings_field(
					$id,
					$field[0],
					array( $this, $field[1] ),
					self::PAGE_SLUG,
					'rlcp_async_css_section'
				);
			}
		}

		/**
		 * Load the screen assets, only on this settings page.
		 *
		 * @param string $hook_suffix Current admin page hook.
		 * @return void
		 */
		public function enqueue_assets( $hook_suffix ) {
			$is_plugin_screen = ( 'toplevel_page_' . self::PAGE_SLUG === $hook_suffix );
			$screen           = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

			if ( ! $is_plugin_screen && $screen && ! empty( $screen->id ) && false !== strpos( (string) $screen->id, self::RECOMMENDED_SLUG ) ) {
				$is_plugin_screen = true;
			}

			$dir = defined( 'RLCP_DIR' ) ? RLCP_DIR : get_stylesheet_directory();
			$uri = defined( 'RLCP_URL' ) ? RLCP_URL : get_stylesheet_directory_uri();

			$css = '/assets/css/rlcp-admin.css';
			$js  = '/assets/js/rlcp-admin.js';

			wp_enqueue_style(
				'rlcp-admin',
				$uri . $css,
				array(),
				file_exists( $dir . $css ) ? (string) filemtime( $dir . $css ) : '1.0.0'
			);

			$brand_css = '/assets/css/rl-brand.css';
			wp_enqueue_style(
				'rlcp-brand',
				$uri . $brand_css,
				array( 'rlcp-admin' ),
				file_exists( $dir . $brand_css ) ? (string) filemtime( $dir . $brand_css ) : RLCP_VERSION
			);

			if ( ! $is_plugin_screen ) {
				return;
			}

			wp_enqueue_script(
				'rlcp-admin',
				$uri . $js,
				array(),
				file_exists( $dir . $js ) ? (string) filemtime( $dir . $js ) : '1.0.0',
				true
			);

			wp_localize_script(
				'rlcp-admin',
				'rlcpAdminI18n',
				array(
					/* translators: 1: number of selected trigger events, 2: total number of trigger events. */
					'selectedCount' => __( '%1$d of %2$d selected', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'show'          => __( 'Show', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'hide'          => __( 'Hide', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'showSecret'    => __( 'Show secret', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'hideSecret'    => __( 'Hide secret', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'working'       => __( 'Working…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'live'          => array(
						'progressLabel'        => __( 'Action progress', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'done'                 => __( 'Done', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'errorTitle'           => __( 'Action failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'networkError'         => __( 'Network error while processing the request. Please try again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'partialError'         => __( 'The action finished with errors. Check the notice above.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'scanTitle'            => __( 'Local scan', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'scanMessages'         => array(
							__( 'Scanning local pages…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Fetching public HTML…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Reading styles and scripts…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						'applyTitle'           => __( 'Applying profile', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'applyMessages'        => array(
							__( 'Saving snapshot…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Applying optimisation settings…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Warming pages…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						'restoreTitle'         => __( 'Restoring snapshot', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'restoreMessages'      => array(
							__( 'Restoring optimisation settings…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Clearing cache…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						'aiTitle'              => __( 'AI assistant', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'aiSendMessages'       => array(
							__( 'Sending preview to the AI provider…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Waiting for the AI response…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						'aiPrepareMessage'     => __( 'Preparing request preview…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'aiOptimiseTitle'      => __( 'Let AI optimise', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'aiOptimiseMessages'   => array(
							__( 'Sending scan to the AI provider…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Waiting for AI recommendations…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Validating recommendations…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						'rescanTitle'          => __( 'Page re-test', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'rescanMessages'       => array(
							__( 'Re-testing page…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Reading styles and scripts…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						'exclusionsTitle'      => __( 'Exclusions', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'savingExclusions'     => __( 'Saving exclusions…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'pagespeedTitle'       => __( 'PageSpeed verification', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'savingMetrics'        => __( 'Saving metrics…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'pagespeedKeyTitle'    => __( 'PageSpeed API key', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'savingPagespeedKey'   => __( 'Saving PageSpeed API key…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'pagespeedRunTitle'    => __( 'Running PageSpeed test', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'pagespeedRunMessages' => array(
							__( 'Sending public URL to Google PageSpeed Insights…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Waiting for Google analysis…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Saving PageSpeed metrics…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						'updating'             => __( 'Updating…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					),
				)
			);
		}

		// ------------------------------------------------------------------
		// Field renderers
		// ------------------------------------------------------------------

		/**
		 * API section intro text.
		 *
		 * @return void
		 */
		public function render_api_section_intro() {
			$text = sprintf(
				/* translators: 1: cPanel UAPI module name, 2: opening strong tag, 3: closing strong tag. */
				esc_html__( 'Credentials for the cPanel %1$s UAPI. That module only supports enable, disable, clear, and configuration reset — there is no status endpoint and no per-URL purge, so this screen tracks the state it applied itself. An API token is preferred over a password. %2$sThese credentials are only needed for cache purges:%3$s Script defer, Delay scripts and CSS optimisation work without cPanel or NGINX.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>NginxCaching</code>',
				'<strong>',
				'</strong>'
			);

			echo wp_kses_post( '<p class="rlcp-field__hint">' . $text . '</p>' );
		}

		/**
		 * Purge section intro text.
		 *
		 * @return void
		 */
		public function render_purge_section_intro() {
			$text = sprintf(
				/* translators: %s: cPanel UAPI module name. */
				esc_html__( 'Automatic purges are queued and executed in the background through WP-Cron. Multiple changes inside the queue delay window are batched into one purge request. Purge controls require the cPanel %s module; the front-end features work without it.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>NginxCaching</code>'
			);

			echo wp_kses_post( '<p>' . $text . '</p>' );

			$this->render_nginx_requirements_note();
		}

		/**
		 * Cache headers section intro text.
		 *
		 * @return void
		 */
		public function render_headers_section_intro() {
			$text = sprintf(
				/* translators: %s: Cache-Control header value. */
				esc_html__( 'Anonymous public pages receive cache-friendly headers so cPanel NGINX can serve them. Login, account, checkout, search, preview and form pages receive %s so they are never cached. Only useful when a shared cache reads these headers (cPanel NGINX, a CDN or another reverse proxy); without one, leave this off.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>no-store</code>'
			);

			echo wp_kses_post( '<p>' . $text . '</p>' );
		}

		/**
		 * Renders the cPanel URL field.
		 *
		 * @return void
		 */
		public function render_url_field() {
			echo '<label class="screen-reader-text" for="rlcp_cpanel_url">' . esc_html__( 'cPanel URL', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . '</label>';
			printf(
				'<input form="rlcp-settings-form" type="text" id="rlcp_cpanel_url" name="%1$s[rlcp_cpanel_url]" value="%2$s" class="regular-text" placeholder="https://server.hostname.com:2083" />',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				esc_attr( (string) $this->settings->get( 'rlcp_cpanel_url' ) )
			);
			echo '<p class="rlcp-field__hint">' . wp_kses( __( 'Include the scheme, host, and cPanel port — for example <code>https://server.hostname.com:2083</code>.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), array( 'code' => array() ) ) . '</p>';
		}

		/**
		 * Renders the cPanel account username field.
		 *
		 * @return void
		 */
		public function render_username_field() {
			echo '<label class="screen-reader-text" for="rlcp_cpanel_username">' . esc_html__( 'cPanel account username', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . '</label>';
			printf(
				'<input form="rlcp-settings-form" type="text" id="rlcp_cpanel_username" name="%1$s[rlcp_cpanel_username]" value="%2$s" class="regular-text" autocomplete="off" />',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				esc_attr( (string) $this->settings->get( 'rlcp_cpanel_username' ) )
			);
			echo '<p class="rlcp-field__hint">' . esc_html__( 'The cPanel account that owns this site.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . '</p>';
		}

		/**
		 * Authentication method radios.
		 *
		 * @return void
		 */
		public function render_auth_method_field() {
			$current         = $this->settings->auth_method();
			$name            = RLCP_Settings::OPTION_NAME . '[rlcp_cpanel_auth_method]';
			$rlcp_cpanel_url = (string) $this->settings->get( 'rlcp_cpanel_url' );
			$tokens_url      = '' !== $rlcp_cpanel_url ? untrailingslashit( $rlcp_cpanel_url ) . '/frontend/jupiter/security/tokens.html' : '';
			?>
			<fieldset class="rlcp-radio-group">
				<legend class="screen-reader-text"><?php esc_html_e( 'Authentication method', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></legend>
				<label>
					<input form="rlcp-settings-form" type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( RLCP_Settings::AUTH_API_TOKEN ); ?>" <?php checked( $current, RLCP_Settings::AUTH_API_TOKEN ); ?> />
					<span>
						<strong><?php esc_html_e( 'API token', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong> — <?php esc_html_e( 'recommended', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
						<span class="rlcp-field__hint"><?php esc_html_e( 'Create one in cPanel → Security → Manage API Tokens and give it the Nginx Caching feature.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
					</span>
				</label>
				<label>
					<input form="rlcp-settings-form" type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( RLCP_Settings::AUTH_PASSWORD ); ?>" <?php checked( $current, RLCP_Settings::AUTH_PASSWORD ); ?> />
					<span>
						<strong><?php esc_html_e( 'Password', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong> — <?php esc_html_e( 'legacy fallback', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
						<span class="rlcp-field__hint"><?php esc_html_e( 'Basic authentication, for cPanel accounts without API token support.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
					</span>
				</label>
			</fieldset>
			<?php if ( '' !== $tokens_url ) : ?>
				<p class="rlcp-field__hint">
					<a href="<?php echo esc_url( $tokens_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open cPanel API Tokens', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?> &nearr;</a>
				</p>
			<?php endif; ?>
			<?php
		}

		/**
		 * Secret field. The stored value is never rendered back to the browser.
		 *
		 * @return void
		 */
		public function render_secret_field() {
			$name   = RLCP_Settings::OPTION_NAME;
			$source = $this->settings->secret_source();

			if ( 'constant' === $source ) {
				?>
				<p class="rlcp-secret-state">
					<span class="rlcp-pill rlcp-pill--ok">wp-config</span>
					<?php echo wp_kses( __( 'Defined as <code>RLCP_API_TOKEN</code> — never stored in the database.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), array( 'code' => array() ) ); ?>
				</p>
				<?php
				$rotate_hint = sprintf(
					/* translators: %s: wp-config.php file name. */
					esc_html__( 'Change the constant in %s to rotate the token. Nothing to edit here.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'<code>wp-config.php</code>'
				);
				echo wp_kses_post( '<p class="rlcp-field__hint">' . $rotate_hint . '</p>' );
				?>
				<?php
				return;
			}
			?>
			<div class="rlcp-input-row">
				<label class="screen-reader-text" for="rlcp_cpanel_password"><?php esc_html_e( 'Password / API Token', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
				<input
					form="rlcp-settings-form"
					type="password"
					id="rlcp_cpanel_password"
					name="<?php echo esc_attr( $name ); ?>[rlcp_cpanel_password]"
					value=""
					class="regular-text"
					autocomplete="new-password"
					placeholder="<?php echo $this->settings->has_stored_secret() ? esc_attr__( 'Leave blank to keep the stored secret', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : esc_attr__( 'Paste the API token or password', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>"
				/>
				<button type="button" class="rlcp-toggle-secret" data-rlcp-secret-toggle aria-pressed="false" aria-label="<?php esc_attr_e( 'Show secret', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>"><?php esc_html_e( 'Show', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
			</div>
			<?php

			$badges = array(
				'encrypted'       => array( 'ok', __( 'Encrypted', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
				'encrypted_salts' => array( 'ok', __( 'Encrypted', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
				'plaintext'       => array( 'warn', __( 'Plain text', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
				'broken'          => array( 'bad', __( 'Cannot decrypt', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
			);

			if ( isset( $badges[ $source ] ) ) {
				?>
				<p class="rlcp-secret-state">
					<span class="rlcp-pill rlcp-pill--<?php echo esc_attr( $badges[ $source ][0] ); ?>"><?php echo esc_html( $badges[ $source ][1] ); ?></span>
					<label class="rlcp-check">
						<input form="rlcp-settings-form" type="checkbox" name="<?php echo esc_attr( $name ); ?>[rlcp_cpanel_clear_secret]" value="1" />
						<?php esc_html_e( 'Remove the stored secret', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
					</label>
				</p>
				<?php

				if ( 'encrypted' === $source ) {
					$crypto = new RLCP_Crypto();
					$stored = sprintf(
						/* translators: 1: cipher name, 2: key file path. */
						esc_html__( 'Stored with %1$s. The key lives in %2$s (permissions 0600), outside the database and the web root, so database dumps, backups, and staging clones only ever contain the ciphertext.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						esc_html( $crypto->cipher_label() ),
						'<code>' . esc_html( $crypto->key_file_path() ) . '</code>'
					);
					echo wp_kses_post( '<p class="rlcp-field__hint">' . $stored . '</p>' );
				} elseif ( 'encrypted_salts' === $source ) {
					?>
					<p class="rlcp-field__hint">
						<?php echo esc_html__( 'Encrypted with a key derived from the WordPress salts. That protects database dumps, but rotating the salts would make this value unreadable. Save the token again once the account home is writable to move it to a standalone key file.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
					</p>
					<?php
				} elseif ( 'plaintext' === $source ) {
					?>
					<p class="rlcp-field__hint">
						<?php
						$plain_warning = sprintf(
						/* translators: 1: opening strong tag, 2: closing strong tag, 3: constant name, 4: wp-config.php file name. */
							esc_html__( '%1$sThis token is stored in plain text%2$s because the plugin could not create its key file. Saving it again will encrypt it automatically as soon as the account home directory is writable; otherwise define %3$s in %4$s.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							'<strong>',
							'</strong>',
							'<code>RLCP_KEY</code>',
							'<code>wp-config.php</code>'
						);
						echo wp_kses_post( $plain_warning );
						?>
					</p>
					<?php
				} else {
					?>
					<p class="rlcp-field__hint">
						<?php esc_html_e( 'The stored secret cannot be decrypted — the encryption key changed. Paste the token again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
					</p>
					<?php
				}
			} else {
				?>
				<p class="rlcp-field__hint"><?php echo esc_html__( 'No secret stored yet.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
				<?php
			}
			?>
			<?php
		}

		/**
		 * SSL verification checkbox.
		 *
		 * @return void
		 */
		public function render_verify_ssl_field() {
			printf(
				'<label class="rlcp-check"><input form="rlcp-settings-form" type="checkbox" id="rlcp_cpanel_verify_ssl" name="%1$s[rlcp_cpanel_verify_ssl]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_cpanel_verify_ssl' ) ), true, false ),
				esc_html__( 'Verify the cPanel SSL certificate during purge requests.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				esc_html__( 'Keep this on when the cPanel URL has a valid certificate. Turn it off only for self-signed or mismatched certificates.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Allow plain HTTP checkbox.
		 *
		 * @return void
		 */
		public function render_allow_http_field() {
			printf(
				'<label class="rlcp-check"><input form="rlcp-settings-form" type="checkbox" id="rlcp_cpanel_allow_http" name="%1$s[rlcp_cpanel_allow_http]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_cpanel_allow_http' ) ), true, false ),
				esc_html__( 'Allow an http:// cPanel URL. Not recommended.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				esc_html__( 'Off by default. When off, the plugin refuses to contact a plain HTTP cPanel endpoint because credentials would travel in clear text.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Automatic purge checkbox.
		 *
		 * @return void
		 */
		public function render_auto_clear_field() {
			printf(
				'<label class="rlcp-check"><input type="checkbox" id="rlcp_cpanel_auto_clear" name="%1$s[rlcp_cpanel_auto_clear]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_cpanel_auto_clear' ) ), true, false ),
				esc_html__( 'Queue a purge automatically when the selected events occur.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				esc_html__( 'Events are batched and run in the background through WP-Cron.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Trigger checkboxes, driven by the trigger map.
		 *
		 * @return void
		 */
		public function render_triggers_field() {
			$map      = RLCP_Triggers::map();
			$selected = (array) $this->settings->get( 'rlcp_purge_events', array() );
			$count    = count( array_intersect( array_keys( $map ), $selected ) );
			?>
			<fieldset class="rlcp-triggers">
				<legend class="screen-reader-text"><?php esc_html_e( 'Trigger events', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></legend>
				<div class="rlcp-triggers__toolbar">
					<span class="rlcp-triggers__count" data-rlcp-trigger-count>
						<?php
						printf(
							/* translators: 1: number of selected trigger events, 2: total number of trigger events. */
							esc_html__( '%1$d of %2$d selected', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							(int) $count,
							(int) count( $map )
						);
						?>
					</span>
					<span class="rlcp-triggers__tools">
						<button type="button" class="button-link" data-rlcp-select="all"><?php esc_html_e( 'Select all', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
						<span aria-hidden="true">·</span>
						<button type="button" class="button-link" data-rlcp-select="none"><?php esc_html_e( 'Clear', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
					</span>
				</div>

				<?php foreach ( RLCP_Triggers::groups() as $group_key => $group_label ) : ?>
					<?php
					$group_items = array();
					foreach ( $map as $key => $trigger ) {
						if ( isset( $trigger['group'] ) && $group_key === $trigger['group'] ) {
							$group_items[ $key ] = $trigger;
						}
					}
					if ( empty( $group_items ) ) {
						continue;
					}
					?>
					<div class="rlcp-triggers__section">
						<p class="rlcp-triggers__legend"><?php echo esc_html( $group_label ); ?></p>
						<div class="rlcp-triggers__grid">
							<?php foreach ( $group_items as $key => $trigger ) : ?>
								<label class="rlcp-trigger">
									<input type="checkbox" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_purge_events][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $selected, true ), true ); ?> />
									<span class="rlcp-trigger__text">
										<span class="rlcp-trigger__label"><?php echo esc_html( $trigger['label'] ); ?></span>
										<span class="rlcp-trigger__desc"><?php echo esc_html( $trigger['description'] ); ?></span>
									</span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</fieldset>
			<?php echo wp_kses( __( 'Triggers only fire while <strong>Automatic background purge</strong> is switched on.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), array( 'strong' => array() ) ); ?>
			<?php
		}

		/**
		 * Queue delay field.
		 *
		 * @return void
		 */
		public function render_queue_delay_field() {
			?>
			<div class="rlcp-input-row">
				<label class="screen-reader-text" for="rlcp_queue_delay"><?php esc_html_e( 'Background Queue Delay', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
				<input type="number" id="rlcp_queue_delay" min="5" max="300" step="1" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_queue_delay]" value="<?php echo esc_attr( (string) (int) $this->settings->get( 'rlcp_queue_delay', 15 ) ); ?>" class="small-text" />
				<span class="rlcp-field__hint"><?php esc_html_e( 'seconds — changes inside this window are batched into a single purge request.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
			</div>
			<?php
		}

		/**
		 * Cache headers enable checkbox.
		 *
		 * @return void
		 */
		public function render_cache_headers_enabled_field() {
			printf(
				'<label class="rlcp-check"><input type="checkbox" id="rlcp_cache_headers_enabled" name="%1$s[rlcp_cache_headers_enabled]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_cache_headers_enabled' ) ), true, false ),
				esc_html__( 'Allow cPanel NGINX to cache anonymous public pages by clearing restrictive cache headers.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				wp_kses( __( 'Production only. Logged-in users and the URLs below always receive <code>no-store</code>.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), array( 'code' => array() ) )
			);
		}

		/**
		 * Excluded path patterns textarea.
		 *
		 * @return void
		 */
		public function render_cache_excluded_paths_field() {
			?>
			<label class="screen-reader-text" for="rlcp_excluded_paths"><?php esc_html_e( 'Excluded Paths', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_excluded_paths" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_excluded_paths]" rows="10" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_excluded_paths', '' ) ); ?></textarea>
			<p class="rlcp-field__hint">
				<?php
				echo wp_kses(
					__( 'One path or URL per line. Lines starting with <code>#</code> are ignored; use <code>(.*)</code> as a wildcard. Matching pages always receive <code>no-store</code>.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					array( 'code' => array() )
				);
				?>
			</p>
			<?php
		}

		/**
		 * Excluded page IDs textarea.
		 *
		 * @return void
		 */
		public function render_cache_excluded_page_ids_field() {
			?>
			<label class="screen-reader-text" for="rlcp_excluded_page_ids"><?php esc_html_e( 'Excluded Page IDs', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_excluded_page_ids" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_excluded_page_ids]" rows="6" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_excluded_page_ids', '' ) ); ?></textarea>
			<p class="rlcp-field__hint"><?php echo esc_html__( 'One page ID per line (commas are accepted too). Matching singular pages always receive no-store.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
			<?php
		}

		/**
		 * Optional explicit max-age for cacheable pages.
		 *
		 * @return void
		 */
		public function render_cache_max_age_field() {
			?>
			<div class="rlcp-input-row">
				<label class="screen-reader-text" for="rlcp_cache_max_age"><?php esc_html_e( 'Public Max-Age', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
				<input type="number" id="rlcp_cache_max_age" min="0" max="86400" step="1" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_cache_max_age]" value="<?php echo esc_attr( (string) (int) $this->settings->get( 'rlcp_cache_max_age', 0 ) ); ?>" class="small-text" />
				<span class="rlcp-field__hint"><?php echo wp_kses( __( 'seconds — <code>0</code> lets cPanel use its configured TTL (normally 60 minutes). Set a value only if you need an explicit <code>Cache-Control: public, max-age</code> header.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), array( 'code' => array() ) ); ?></span>
			</div>
			<?php
		}

		/**
		 * Script defer section intro text.
		 *
		 * @return void
		 */
		public function render_scripts_section_intro() {
			$text = sprintf(
				/* translators: %s: HTML attribute name. */
				esc_html__( 'Add the %s attribute to selected front-end scripts so they stop blocking HTML parsing. Off by default. jQuery core handles are protected and cannot be deferred through the handle list. These features run inside WordPress and work on any host, with or without cPanel or NGINX.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>defer</code>'
			);

			echo wp_kses_post( '<p>' . $text . '</p>' );
		}

		/**
		 * Defer scripts enable checkbox.
		 *
		 * @return void
		 */
		public function render_defer_scripts_enabled_field() {
			printf(
				'<label class="rlcp-check"><input type="checkbox" id="rlcp_defer_scripts_enabled" name="%1$s[rlcp_defer_scripts_enabled]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_defer_scripts_enabled' ) ), true, false ),
				wp_kses( __( 'Add <code>defer</code> to matching front-end scripts.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), array( 'code' => array() ) ),
				esc_html__( 'Scripts run after the HTML is parsed. Do not list a script that inline code expects to have run before it.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Script handles textarea.
		 *
		 * @return void
		 */
		public function render_defer_script_handles_field() {
			?>
			<label class="screen-reader-text" for="rlcp_defer_script_handles"><?php esc_html_e( 'Script Handles', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_defer_script_handles" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_defer_script_handles]" rows="6" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_defer_script_handles', '' ) ); ?></textarea>
			<?php
			$hint = sprintf(
				/* translators: 1: example script handle, 2: comment marker. */
				esc_html__( 'One WordPress script handle per line, e.g. %1$s. Lines starting with %2$s are ignored.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>ecs-ajax-pagination</code>',
				'<code>#</code>'
			);
			echo wp_kses_post( '<p class="rlcp-field__hint">' . $hint . '</p>' );
			?>
			<?php
		}

		/**
		 * Script URL fragments textarea.
		 *
		 * @return void
		 */
		public function render_defer_script_urls_field() {
			?>
			<label class="screen-reader-text" for="rlcp_defer_script_urls"><?php esc_html_e( 'Script URL Fragments', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_defer_script_urls" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_defer_script_urls]" rows="6" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_defer_script_urls', '' ) ); ?></textarea>
			<?php
			$hint = sprintf(
				/* translators: 1: example script file name, 2: another example script file name. */
				esc_html__( 'One URL fragment per line. Any script whose URL contains the fragment is deferred, e.g. %1$s or %2$s.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>tweenjs.min.js</code>',
				'<code>sbi-scripts.min.js</code>'
			);
			echo wp_kses_post( '<p class="rlcp-field__hint">' . $hint . '</p>' );
			?>
			<?php
		}

		/**
		 * Delay scripts enable checkbox.
		 *
		 * @return void
		 */
		public function render_delay_scripts_enabled_field() {
			printf(
				'<label class="rlcp-check"><input type="checkbox" id="rlcp_delay_scripts_enabled" name="%1$s[rlcp_delay_scripts_enabled]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_delay_scripts_enabled' ) ), true, false ),
				esc_html__( 'Delay matching scripts until the first user interaction or until after load.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				esc_html__( 'Scripts are not fetched during initial load. They load on the first key, mouse, touch or scroll event, or 2.5 s after page load. Only use for analytics/tracking scripts that are not needed for rendering.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Delay script handles textarea.
		 *
		 * @return void
		 */
		public function render_delay_script_handles_field() {
			?>
			<label class="screen-reader-text" for="rlcp_delay_script_handles"><?php esc_html_e( 'Delay Script Handles', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_delay_script_handles" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_delay_script_handles]" rows="5" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_delay_script_handles', '' ) ); ?></textarea>
			<?php
			$hint = sprintf(
				/* translators: 1: example script handle, 2: comment marker. */
				esc_html__( 'One WordPress script handle per line, e.g. %1$s. Lines starting with %2$s are ignored.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>google_gtagjs</code>',
				'<code>#</code>'
			);
			echo wp_kses_post( '<p class="rlcp-field__hint">' . $hint . '</p>' );
			?>
			<?php
		}

		/**
		 * Delay script URL fragments textarea.
		 *
		 * @return void
		 */
		public function render_delay_script_urls_field() {
			?>
			<label class="screen-reader-text" for="rlcp_delay_script_urls"><?php esc_html_e( 'Delay Script URL Fragments', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_delay_script_urls" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_delay_script_urls]" rows="5" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_delay_script_urls', '' ) ); ?></textarea>
			<?php
			$hint = sprintf(
				/* translators: %s: example script URL fragment. */
				esc_html__( 'One URL fragment per line. Any script whose URL contains the fragment is delayed, e.g. %s.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>googletagmanager.com/gtag/js</code>'
			);
			echo wp_kses_post( '<p class="rlcp-field__hint">' . $hint . '</p>' );
			?>
			<?php
		}

		/**
		 * Delay until interaction only checkbox.
		 *
		 * @return void
		 */
		public function render_delay_scripts_interaction_only_field() {
			printf(
				'<label class="rlcp-check"><input type="checkbox" id="rlcp_delay_scripts_interaction_only" name="%1$s[rlcp_delay_scripts_interaction_only]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_delay_scripts_interaction_only' ) ), true, false ),
				esc_html__( 'Load delayed scripts only after a real user interaction.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				esc_html__( 'When enabled there is no 2.5 s fallback timer: delayed scripts are fetched on the first key, mouse, touch or scroll event only. Pages without interaction never load analytics/tracking scripts.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Delay inline snippets checkbox.
		 *
		 * @return void
		 */
		public function render_delay_inline_snippets_enabled_field() {
			printf(
				'<label class="rlcp-check"><input type="checkbox" id="rlcp_delay_inline_snippets_enabled" name="%1$s[rlcp_delay_inline_snippets_enabled]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_delay_inline_snippets_enabled' ) ), true, false ),
				esc_html__( 'Delay inline third-party snippets printed outside the WordPress script queue.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				wp_kses( __( 'Rewrites the Google Tag Manager inline loader and the Google Sign-In client tag into inert placeholders that the delay loader restores. Requires "Delay Scripts" to be enabled. Filter: <code>rlcp_delay_inline_fragments</code>.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), array( 'code' => array() ) )
			);
		}

		/**
		 * Async CSS section intro text.
		 *
		 * @return void
		 */
		public function render_async_css_section_intro() {
			$text = sprintf(
				/* translators: 1: preload attribute value, 2: noscript tag name. */
				esc_html__( 'Load selected stylesheets non-blocking: they become %1$s with an onload swap and a %2$s fallback. Off by default — keep the styles that paint the above-the-fold content render-blocking. Like script defer and delay, this works on any host without cPanel or NGINX.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>rel=preload as=style</code>',
				'<code>noscript</code>'
			);

			echo wp_kses_post( '<p>' . $text . '</p>' );
		}

		/**
		 * Async CSS enable checkbox.
		 *
		 * @return void
		 */
		public function render_async_css_enabled_field() {
			printf(
				'<label class="rlcp-check"><input type="checkbox" id="rlcp_async_css_enabled" name="%1$s[rlcp_async_css_enabled]" value="1" %2$s /> <span>%3$s</span></label><p class="rlcp-field__hint">%4$s</p>',
				esc_attr( RLCP_Settings::OPTION_NAME ),
				checked( ! empty( $this->settings->get( 'rlcp_async_css_enabled' ) ), true, false ),
				esc_html__( 'Load matching stylesheets asynchronously.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				esc_html__( 'Only list CSS that is not required for the first paint (below-the-fold widgets, cookie banners, popups, animations, feed styles). Never list the theme/Elementor frontend or page CSS.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
			);
		}

		/**
		 * Async CSS handles textarea.
		 *
		 * @return void
		 */
		public function render_async_style_handles_field() {
			?>
			<label class="screen-reader-text" for="rlcp_async_style_handles"><?php esc_html_e( 'Style Handles', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_async_style_handles" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_async_style_handles]" rows="8" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_async_style_handles', '' ) ); ?></textarea>
			<?php
			$hint = sprintf(
				/* translators: 1: example style handle, 2: comment marker. */
				esc_html__( 'One WordPress style handle per line, e.g. %1$s. Lines starting with %2$s are ignored.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>sbistyles-css</code>',
				'<code>#</code>'
			);
			echo wp_kses_post( '<p class="rlcp-field__hint">' . $hint . '</p>' );
			?>
			<?php
		}

		/**
		 * Async CSS URL fragments textarea.
		 *
		 * @return void
		 */
		public function render_async_style_urls_field() {
			?>
			<label class="screen-reader-text" for="rlcp_async_style_urls"><?php esc_html_e( 'Style URL Fragments', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
			<textarea id="rlcp_async_style_urls" name="<?php echo esc_attr( RLCP_Settings::OPTION_NAME ); ?>[rlcp_async_style_urls]" rows="5" cols="60" class="large-text code"><?php echo esc_textarea( (string) $this->settings->get( 'rlcp_async_style_urls', '' ) ); ?></textarea>
			<?php
			$hint = sprintf(
				/* translators: %s: example stylesheet URL fragment. */
				esc_html__( 'One URL fragment per line. Any stylesheet whose URL contains the fragment is loaded asynchronously, e.g. %s.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'<code>/instagram-feed-pro/css/</code>'
			);
			echo wp_kses_post( '<p class="rlcp-field__hint">' . $hint . '</p>' );
			?>
			<?php
		}

		// ------------------------------------------------------------------
		// Page
		// ------------------------------------------------------------------

		/**
		 * Render the settings page.
		 *
		 * @return void
		 */
		public function render_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$status              = $this->status->last();
			$test                = $this->status->last_test();
			$state               = $this->status_state( $status );
			$show_premium_badges = ! $this->is_premium_active();
			$settings_sections   = array(
				'purge'     => array(
					'label'   => __( 'Purge Rules', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'section' => 'rlcp_purge_section',
				),
				'headers'   => array(
					'label'   => __( 'Cache Headers', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'section' => 'rlcp_headers_section',
				),
				'scripts'   => array(
					'label'   => __( 'Scripts', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'section' => 'rlcp_scripts_section',
				),
				'async_css' => array(
					'label'   => __( 'CSS', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'section' => 'rlcp_async_css_section',
				),
			);
			$tabs                = array(
				'overview'       => array(
					'label' => __( 'Overview', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				),
				'cache_group'    => array(
					'type'     => 'group',
					'label'    => __( 'Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'children' => array(
						array(
							'type'  => 'tab',
							'key'   => 'page_cache',
							'label' => __( 'Page Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						array(
							'type'  => 'settings',
							'key'   => 'purge',
							'label' => __( 'Purge Rules', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						array(
							'type'  => 'settings',
							'key'   => 'headers',
							'label' => __( 'Cache Headers', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
					),
				),
				'optimize_group' => array(
					'type'     => 'group',
					'label'    => __( 'Optimize', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'children' => array(
						array(
							'type'  => 'settings',
							'key'   => 'scripts',
							'label' => __( 'Scripts', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						array(
							'type'  => 'settings',
							'key'   => 'async_css',
							'label' => __( 'CSS', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
					),
				),
				'premium_group'  => array(
					'type'          => 'group',
					'label'         => __( 'Premium', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'premium_group' => true,
					'children'      => array(
						array(
							'type'    => 'tab',
							'key'     => 'recommended',
							'label'   => __( 'Recommended Settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							'premium' => true,
						),
						array(
							'type'    => 'tab',
							'key'     => 'preload',
							'label'   => __( 'Preload', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							'premium' => true,
						),
						array(
							'type'    => 'tab',
							'key'     => 'lcp_lazy',
							'label'   => __( 'LCP & Lazy Load', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							'premium' => true,
						),
					),
				),
				'setup_group'    => array(
					'type'     => 'group',
					'label'    => __( 'Setup', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'children' => array(
						array(
							'type'  => 'tab',
							'key'   => 'connection',
							'label' => __( 'Connection', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						array(
							'type'  => 'tab',
							'key'   => 'licence',
							'label' => __( 'Licence', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						array(
							'type'  => 'tab',
							'key'   => 'transfer',
							'label' => __( 'Import / Export', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
						array(
							'type'  => 'tab',
							'key'   => 'activity',
							'label' => __( 'Activity', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						),
					),
				),
			);
			?>
			<div class="wrap rlcp-admin">
				<header class="rlcp-admin__header">
					<div>
						<div class="rlcp-admin__brand">
							<picture>
								<source srcset="<?php echo esc_url( RLCP_URL . 'assets/images/rl-logo-inverse.svg' ); ?>" type="image/svg+xml" />
								<img
									class="rlcp-admin__logo"
									src="<?php echo esc_url( RLCP_URL . 'assets/images/rl-logo-inverse.png' ); ?>"
									srcset="<?php echo esc_url( RLCP_URL . 'assets/images/rl-logo-inverse.png' ); ?> 1x, <?php echo esc_url( RLCP_URL . 'assets/images/rl-logo-inverse-2x.png' ); ?> 2x"
									width="202"
									height="20"
									alt="RosendoLabs"
								/>
							</picture>
						</div>
						<h1 class="rlcp-admin__title"><?php esc_html_e( 'RL Cache Performance', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h1>
						<p class="rlcp-admin__subtitle"><?php esc_html_e( 'Clear the NGINX cache cPanel serves for this account — on demand, or automatically when content changes. Script defer, delay scripts and async CSS work on any host, with or without NGINX.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					</div>
					<div class="rlcp-admin__header-status">
						<span class="rlcp-pill rlcp-pill--<?php echo esc_attr( $state['tone'] ); ?>"><?php echo esc_html( $state['label'] ); ?></span>
						<?php if ( $this->settings->is_configured() || ( $this->disk_cache && $this->disk_cache->is_active() ) ) : ?>
							<form method="post" data-rlcp-busy="<?php esc_attr_e( 'Purging…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">
								<input type="hidden" name="rlcp_manual_clear" value="1">
								<?php wp_nonce_field( 'rlcp_manual', 'rlcp_manual_nonce' ); ?>
								<button type="submit" class="button rlcp-btn rlcp-btn--primary">
									<span class="rlcp-spinner" aria-hidden="true"></span>
									<span data-rlcp-label><?php esc_html_e( 'Clear cache now', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
								</button>
							</form>
						<?php endif; ?>
					</div>
				</header>

				<hr class="wp-header-end">

				<?php settings_errors(); ?>
				<?php do_action( 'rlcp_after_header' ); ?>

				<div class="rlcp-tabs rlcp-tabs--workspace" data-rlcp-tabs data-rlcp-tab-memory="rlcp_active_page_tab">
					<nav class="rlcp-tabs__list" role="tablist" aria-orientation="vertical" aria-label="<?php esc_attr_e( 'RL Cache Performance sections', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>" data-rlcp-tablist>
						<?php foreach ( $tabs as $key => $conf ) : ?>
							<?php if ( isset( $conf['type'] ) && 'group' === $conf['type'] ) : ?>
								<div class="rlcp-vmenu__label<?php echo ( ! empty( $conf['premium_group'] ) && $show_premium_badges ) ? ' rlcp-vmenu__label--premium' : ''; ?>" role="presentation"><?php echo esc_html( (string) $conf['label'] ); ?></div>
								<?php foreach ( (array) $conf['children'] as $child ) : ?>
									<?php
									$child_key   = isset( $child['key'] ) ? (string) $child['key'] : '';
									$is_settings = isset( $child['type'] ) && 'settings' === $child['type'];
									$button_id   = ( $is_settings ? 'rlcp-menu-btn-' : 'rlcp-tab-btn-' ) . $child_key;
									$controls    = ( $is_settings ? 'rlcp-settings-' : 'rlcp-tab-' ) . $child_key;
									?>
									<button type="button" class="rlcp-tab rlcp-vmenu__sub" id="<?php echo esc_attr( $button_id ); ?>" role="tab" aria-controls="<?php echo esc_attr( $controls ); ?>" aria-selected="false" tabindex="-1" data-rlcp-tab="<?php echo esc_attr( $child_key ); ?>">
										<?php echo wp_kses_post( (string) $child['label'] ); ?>
										<?php if ( ! empty( $child['premium'] ) && $show_premium_badges ) : ?>
											<span class="rlcp-premium-badge"><?php esc_html_e( 'Premium', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
										<?php endif; ?>
									</button>
								<?php endforeach; ?>
							<?php else : ?>
								<?php $active = ( 'overview' === $key ); ?>
								<button type="button" class="rlcp-tab<?php echo $active ? ' is-active' : ''; ?>" id="rlcp-tab-btn-<?php echo esc_attr( $key ); ?>" role="tab" aria-controls="rlcp-tab-<?php echo esc_attr( $key ); ?>" aria-selected="<?php echo $active ? 'true' : 'false'; ?>" tabindex="<?php echo $active ? '0' : '-1'; ?>" data-rlcp-tab="<?php echo esc_attr( $key ); ?>">
									<?php echo wp_kses_post( (string) $conf['label'] ); ?>
									<?php if ( ! empty( $conf['premium'] ) && $show_premium_badges ) : ?>
										<span class="rlcp-premium-badge"><?php esc_html_e( 'Premium', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
									<?php endif; ?>
								</button>
							<?php endif; ?>
						<?php endforeach; ?>
					</nav>
					<div class="rlcp-tab-panels" data-rlcp-tab-panels>
						<section class="rlcp-tab-panel" id="rlcp-tab-overview" role="tabpanel" aria-labelledby="rlcp-tab-btn-overview" data-rlcp-tab-panel="overview">
							<?php $disk_active = $this->disk_cache && $this->disk_cache->is_active(); ?>
							<?php if ( ! $this->settings->is_configured() && ! $disk_active ) : ?>
								<div class="notice notice-warning inline rlcp-connection-notice">
									<p><strong><?php esc_html_e( 'cPanel / NGINX connection is not configured.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong> <?php esc_html_e( 'Add your cPanel URL, username and API token to enable cache purges and NGINX controls. Without a cPanel NGINX cache, Disk Cache can cache pages instead.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
									<p><a class="button button-primary rlcp-btn rlcp-btn--primary" href="#rlcp-tab-connection"><?php esc_html_e( 'Go to Connection', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a> <a class="button rlcp-btn" href="#rlcp-tab-page_cache"><?php esc_html_e( 'Open Page Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a></p>
								</div>
							<?php elseif ( $disk_active ) : ?>
								<div class="notice notice-info inline rlcp-connection-notice">
									<p><strong><?php esc_html_e( 'Disk Cache is active.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong> <?php esc_html_e( 'cPanel NGINX is not configured, so RL Cache is caching pages with its own disk cache. Automatic purges follow the triggers selected under Cache → Purge Rules.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
									<p><a class="button rlcp-btn" href="#rlcp-tab-page_cache"><?php esc_html_e( 'Open Page Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a></p>
								</div>
							<?php endif; ?>
							<div class="rlcp-admin__layout">
								<div class="rlcp-admin__main">
									<?php $this->render_feature_layers(); ?>
									<?php if ( ! has_action( 'rlcp_premium_page_section_preload' ) ) : ?>
										<?php $this->render_premium_overview_card(); ?>
									<?php endif; ?>
									<?php $this->render_setup_checklist( $test ); ?>
									<?php $this->render_status_panel( $status ); ?>
								</div>
								<aside class="rlcp-admin__rail">
									<?php $this->render_cache_state(); ?>
									<?php $this->render_disk_cache_usage(); ?>
									<?php $this->render_diagnostics(); ?>
								</aside>
							</div>
						</section>

						<section class="rlcp-tab-panel" id="rlcp-tab-page_cache" role="tabpanel" aria-labelledby="rlcp-tab-btn-page_cache" data-rlcp-tab-panel="page_cache">
							<?php $this->render_page_cache_panel(); ?>
						</section>

						<section class="rlcp-tab-panel" id="rlcp-tab-recommended" role="tabpanel" aria-labelledby="rlcp-tab-btn-recommended" data-rlcp-tab-panel="recommended">
							<?php
							if ( has_action( 'rlcp_recommended_render_content' ) ) {
								do_action( 'rlcp_recommended_render_content' );
							} else {
								$this->render_premium_info_panel( 'recommended' );
							}
							?>
						</section>

						<section class="rlcp-tab-panel" id="rlcp-tab-preload" role="tabpanel" aria-labelledby="rlcp-tab-btn-preload" data-rlcp-tab-panel="preload">
							<?php
							if ( has_action( 'rlcp_premium_page_section_preload' ) ) {
								do_action( 'rlcp_premium_page_section_preload' );
							} else {
								$this->render_premium_info_panel( 'preload' );
							}
							?>
						</section>

						<section class="rlcp-tab-panel" id="rlcp-tab-lcp_lazy" role="tabpanel" aria-labelledby="rlcp-tab-btn-lcp_lazy" data-rlcp-tab-panel="lcp_lazy">
							<?php
							if ( has_action( 'rlcp_premium_page_section_lcp_lazy' ) ) {
								do_action( 'rlcp_premium_page_section_lcp_lazy' );
							} else {
								$this->render_premium_info_panel( 'lcp_lazy' );
							}
							?>
						</section>

						<?php $this->render_settings_panels( $settings_sections ); ?>

						<section class="rlcp-tab-panel" id="rlcp-tab-connection" role="tabpanel" aria-labelledby="rlcp-tab-btn-connection" data-rlcp-tab-panel="connection">
							<?php $this->render_nginx_requirements_note(); ?>
							<section class="rlcp-card" id="rlcp-connection-credentials">
								<div class="rlcp-card__head">
									<h2 class="rlcp-card__title"><?php esc_html_e( 'API & Credentials', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
								</div>
								<div class="rlcp-card__body">
									<div id="rlcp-settings-api" class="rlcp-connection-credentials">
										<?php $this->render_settings_section( 'rlcp_api_section' ); ?>
									</div>
									<div class="rlcp-settings-actions">
										<button type="submit" form="rlcp-settings-form" class="button button-primary rlcp-btn rlcp-btn--primary"><?php esc_html_e( 'Save settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
									</div>
								</div>
							</section>

							<section class="rlcp-card" id="rlcp-connection">
								<div class="rlcp-card__head">
									<h2 class="rlcp-card__title"><?php esc_html_e( 'Connection', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
									<form method="post" data-rlcp-busy="<?php esc_attr_e( 'Testing…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">
										<input type="hidden" name="rlcp_test_connection" value="1">
										<?php wp_nonce_field( self::ACTION_TEST, 'rlcp_test_nonce' ); ?>
										<button type="submit" class="button rlcp-btn rlcp-btn--secondary">
											<span class="rlcp-spinner" aria-hidden="true"></span>
											<span data-rlcp-label><?php esc_html_e( 'Test connection', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
										</button>
									</form>
								</div>
								<div class="rlcp-card__body">
									<p class="rlcp-field__hint" style="margin-top:0;"><?php esc_html_e( 'Checks reachability, credentials, and that the module answers — without purging anything.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
									<?php $this->render_test_result( $test ); ?>
									<div class="rlcp-actions">
										<a class="button rlcp-btn" href="<?php echo esc_url( $this->get_purge_url() ); ?>"><?php esc_html_e( 'Purge from action URL', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a>
										<span class="rlcp-field__hint" style="margin:0;"><?php esc_html_e( 'Token-protected; expires after 12–24 hours.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
									</div>
								</div>
							</section>
						</section>

						<section class="rlcp-tab-panel" id="rlcp-tab-licence" role="tabpanel" aria-labelledby="rlcp-tab-btn-licence" data-rlcp-tab-panel="licence">
							<?php $this->render_licence_panel(); ?>
						</section>

						<section class="rlcp-tab-panel" id="rlcp-tab-activity" role="tabpanel" aria-labelledby="rlcp-tab-btn-activity" data-rlcp-tab-panel="activity">
							<?php $this->render_history(); ?>
						</section>

						<section class="rlcp-tab-panel" id="rlcp-tab-transfer" role="tabpanel" aria-labelledby="rlcp-tab-btn-transfer" data-rlcp-tab-panel="transfer">
							<?php $this->render_transfer_panel(); ?>
						</section>
					</div>
				</div>

				<?php do_action( 'rlcp_after_settings_form' ); ?>

				<footer class="rlcp-admin__footer">
					<a class="rlcp-admin__badge-link" href="<?php echo esc_url( 'https://rosendolabs.com/' ); ?>" target="_blank" rel="noopener">
						<img
							class="rlcp-admin__badge"
							src="<?php echo esc_url( RLCP_URL . 'assets/images/by-rosendolabs.svg' ); ?>"
							width="255"
							height="40"
							alt="by RosendoLabs"
						/>
					</a>
					<p>
						<?php
						echo wp_kses(
							sprintf(
								/* translators: %s: link to RosendoLabs. */
								__( 'RL Cache Performance by %s. Released under GPL-2.0-or-later.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'<a href="' . esc_url( 'https://rosendolabs.com/' ) . '" target="_blank" rel="noopener">RosendoLabs</a>'
							),
							array(
								'a' => array(
									'href'   => array(),
									'target' => array(),
									'rel'    => array(),
								),
							)
						);
						?>
					</p>
				</footer>
			</div>
			<?php
		}

		/**
		 * Render the small "Requires cPanel NGINX caching" note on NGINX-only screens.
		 *
		 * @return void
		 */
		private function render_nginx_requirements_note() {
			if ( ! $this->disk_cache ) {
				return;
			}

			$mode = $this->disk_cache->mode();

			if ( RLCP_Cache_Mode::MODE_NGINX === $mode['mode'] ) {
				return;
			}

			$extra = '';

			if ( RLCP_Cache_Mode::MODE_DISK === $mode['mode'] ) {
				$extra = __( 'This site does not have cPanel NGINX caching configured; page caching uses Disk Cache instead and these fields are optional.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( RLCP_Cache_Mode::MODE_EXTERNAL === $mode['mode'] ) {
				/* translators: %s: other cache name. */
				$extra = sprintf( __( 'Another page cache is active (%s); Disk Cache stays off.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), (string) $mode['external_name'] );
			} elseif ( RLCP_Cache_Mode::MODE_MULTISITE === $mode['mode'] ) {
				$extra = __( 'Disk Cache is disabled on multisite in this version.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			?>
			<p class="rlcp-nginx-required-note">
				<strong><?php esc_html_e( 'Requires cPanel NGINX caching.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong>
				<?php echo esc_html( $extra ); ?>
				<a href="#rlcp-tab-page_cache"><?php esc_html_e( 'Open Page Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a>
			</p>
			<?php
		}

		/**
		 * Render the free Page Cache screen.
		 *
		 * @return void
		 */
		private function render_page_cache_panel() {
			if ( ! $this->disk_cache ) {
				return;
			}

			$mode       = $this->disk_cache->mode( true );
			$settings   = $this->disk_cache->get_settings();
			$stats      = $this->disk_stats();
			$active     = ! empty( $stats['active'] );
			$disk_mode  = RLCP_Cache_Mode::MODE_DISK === $mode['mode'];
			$htaccess   = $this->disk_cache->serve_without_php_allowed();
			$ht_ok      = true === $htaccess;
			$wp_config  = $this->disk_cache->wp_config_info();
			$last_test  = $this->disk_cache->last_test();
			$last_purge = $this->disk_cache->last_purge();
			$limit      = ! empty( $stats['limit'] ) ? $stats['limit'] : null;

			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list controls (search, sort, pagination) of the Page Cache screen.
			$cached_per_page = isset( $_GET['rlcp_cached_per_page'] ) ? absint( $_GET['rlcp_cached_per_page'] ) : 25;
			$cached_results  = $this->disk_cache->query_cached_pages(
				array(
					'page'     => isset( $_GET['rlcp_cached_page'] ) ? absint( $_GET['rlcp_cached_page'] ) : 1,
					'per_page' => in_array( $cached_per_page, array( 25, 50, 100 ), true ) ? $cached_per_page : 25,
					'orderby'  => isset( $_GET['rlcp_cached_orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['rlcp_cached_orderby'] ) ) : 'cached_at',
					'order'    => isset( $_GET['rlcp_cached_order'] ) ? sanitize_key( wp_unslash( (string) $_GET['rlcp_cached_order'] ) ) : 'desc',
					'search'   => isset( $_GET['rlcp_cached_search'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['rlcp_cached_search'] ) ) : '',
				)
			);
			// phpcs:enable

			$cached_pages = $cached_results['items'];
			$cached_link  = function ( $overrides = array() ) use ( $cached_results ) {
				$query = array_merge(
					array(
						'page'                 => self::PAGE_SLUG,
						'rlcp_cached_page'     => (int) $cached_results['page'],
						'rlcp_cached_per_page' => (int) $cached_results['per_page'],
						'rlcp_cached_orderby'  => (string) $cached_results['orderby'],
						'rlcp_cached_order'    => (string) $cached_results['order'],
						'rlcp_cached_search'   => (string) $cached_results['search'],
					),
					$overrides
				);

				foreach ( $query as $rlcp_key => $rlcp_value ) {
					if ( '' === $rlcp_value || null === $rlcp_value ) {
						unset( $query[ $rlcp_key ] );
					}
				}

				return add_query_arg( $query, admin_url( 'admin.php' ) ) . '#rlcp-tab-page_cache';
			};

			$cached_sort = function ( $key ) use ( $cached_results, $cached_link ) {
				$is_current = $cached_results['orderby'] === $key;
				$next_order = ( $is_current && 'asc' === $cached_results['order'] ) ? 'desc' : 'asc';
				$indicator  = '↕';

				if ( $is_current ) {
					$indicator = 'asc' === $cached_results['order'] ? '▲' : '▼';
				}

				return array(
					'url'       => $cached_link(
						array(
							'rlcp_cached_orderby' => $key,
							'rlcp_cached_order'   => $next_order,
							'rlcp_cached_page'    => 1,
						)
					),
					'sorted'    => $is_current,
					'indicator' => $indicator,
				);
			};

			$cached_sort_page = $cached_sort( 'path' );
			$cached_sort_time = $cached_sort( 'cached_at' );
			$cached_sort_size = $cached_sort( 'size' );

			$cached_clear_search_url = $cached_link(
				array(
					'rlcp_cached_search' => '',
					'rlcp_cached_page'   => 1,
				)
			);

			$tone  = 'idle';
			$label = __( 'Available', 'rl-cache-performance-for-cpanel-with-nginx-caching' );

			if ( RLCP_Cache_Mode::MODE_NGINX === $mode['mode'] ) {
				$tone  = 'ok';
				$label = __( 'Server cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( RLCP_Cache_Mode::MODE_DISK === $mode['mode'] ) {
				$tone  = $active ? 'ok' : 'idle';
				$label = $active ? __( 'Enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Available', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( RLCP_Cache_Mode::MODE_EXTERNAL === $mode['mode'] || RLCP_Cache_Mode::MODE_MULTISITE === $mode['mode'] ) {
				$tone  = 'warn';
				$label = __( 'Disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}
			?>
			<div class="rlcp-page-cache">
				<section class="rlcp-card rlcp-page-cache-status" id="rlcp-page-cache-status">
					<div class="rlcp-card__head">
						<h2 class="rlcp-card__title"><?php esc_html_e( 'Page Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
						<span class="rlcp-pill rlcp-pill--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span>
					</div>
					<div class="rlcp-card__body">
						<p class="rlcp-page-cache-status__mode"><strong><?php echo esc_html( (string) $mode['label'] ); ?></strong></p>
						<p class="rlcp-page-cache-status__sentence"><?php echo esc_html( RLCP_Cache_Mode::mode_sentence( $mode ) ); ?></p>
						<p class="rlcp-field__hint">
							<?php
							printf(
								/* translators: 1: server label, 2: .htaccess writable state, 3: wp-config writable state. */
								esc_html__( 'Server: %1$s · .htaccess writable: %2$s · wp-config.php writable: %3$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								esc_html( (string) $mode['server_label'] ),
								esc_html( $mode['htaccess_writable'] ? __( 'yes', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'no', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
								esc_html( $mode['wp_config_writable'] ? __( 'yes', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'no', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) )
							);
							?>
						</p>
						<?php if ( $limit ) : ?>
							<div class="notice notice-warning inline rlcp-page-cache-limit-notice">
								<p><?php esc_html_e( 'The Disk Cache limit was reached, so new pages are no longer cached. Clear the cache or increase the maximum size or file count.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
							</div>
						<?php endif; ?>
					</div>
				</section>

				<section class="rlcp-card rlcp-how-it-works" id="rlcp-page-cache-how">
					<div class="rlcp-card__head">
						<h2 class="rlcp-card__title"><?php esc_html_e( 'How it works', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					</div>
					<div class="rlcp-card__body">
						<ul class="rlcp-how-it-works__list">
							<li><?php esc_html_e( 'Disk Cache saves a ready-made HTML copy of public pages under wp-content/cache/rl-cache and serves it before WordPress builds the page again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
							<li><?php esc_html_e( 'Logged-in users, recently commented users, WooCommerce cart, checkout and account pages, POST requests, REST/AJAX/feeds and pages sending no-cache headers always get live pages.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
							<li><?php esc_html_e( 'The cache is cleared automatically when content changes (using the triggers selected under Cache → Purge Rules) and when you click Clear all.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
							<li><?php esc_html_e( 'Check the X-RL-Cache response header: HIT means served from cache, MISS means freshly generated, BYPASS means this request was not cached.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></li>
						</ul>
					</div>
				</section>

				<?php if ( $disk_mode ) : ?>
					<section class="rlcp-card rlcp-page-cache-actions" id="rlcp-page-cache-actions">
						<div class="rlcp-card__head">
							<h2 class="rlcp-card__title"><?php esc_html_e( 'Disk Cache controls', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
						</div>
						<div class="rlcp-card__body">
							<div class="rlcp-page-cache-stats">
								<div class="rlcp-page-cache-stat">
									<span class="rlcp-overview-stat__label"><?php esc_html_e( 'Cached pages', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
									<strong><?php echo esc_html( (string) (int) $stats['pages'] ); ?></strong>
								</div>
								<div class="rlcp-page-cache-stat">
									<span class="rlcp-overview-stat__label"><?php esc_html_e( 'Cache size', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
									<strong><?php echo esc_html( (string) $stats['size_human'] ); ?></strong>
									<span class="rlcp-field__hint"><?php echo esc_html( sprintf( /* translators: %s: max size. */ __( 'Max: %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), size_format( (int) $stats['max_size_bytes'] ) ) ); ?></span>
								</div>
								<div class="rlcp-page-cache-stat">
									<span class="rlcp-overview-stat__label"><?php esc_html_e( 'Last purge', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
									<strong><?php echo esc_html( ! empty( $last_purge['timestamp'] ) ? date_i18n( 'j M Y H:i', (int) $last_purge['timestamp'] ) : __( 'Never', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ); ?></strong>
									<?php if ( ! empty( $last_purge['reason'] ) ) : ?>
										<span class="rlcp-field__hint"><?php echo esc_html( sprintf( /* translators: %s: purge reason. */ __( 'Reason: %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), (string) $last_purge['reason'] ) ); ?></span>
									<?php endif; ?>
								</div>
								<div class="rlcp-page-cache-stat">
									<span class="rlcp-overview-stat__label"><?php esc_html_e( 'Last self-test', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
									<?php if ( ! empty( $last_test['checked_at'] ) ) : ?>
										<strong><?php echo esc_html( ! empty( $last_test['pass'] ) ? __( 'Passed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ); ?></strong>
										<span class="rlcp-field__hint"><?php echo esc_html( date_i18n( 'j M Y H:i', (int) $last_test['checked_at'] ) . ' · ' . $last_test['first'] . ' → ' . $last_test['second'] ); ?></span>
									<?php else : ?>
										<strong><?php esc_html_e( 'Not run', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></strong>
									<?php endif; ?>
								</div>
							</div>

							<div class="rlcp-page-cache-buttons">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_PAGE_CACHE ); ?>" />
									<input type="hidden" name="rlcp_page_cache_action" value="enable" />
									<?php wp_nonce_field( self::ACTION_PAGE_CACHE, 'rlcp_page_cache_nonce' ); ?>
									<button type="submit" class="button button-primary rlcp-btn rlcp-btn--primary" <?php disabled( $active || ! $disk_mode ); ?>><?php esc_html_e( 'Enable Disk Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-rlcp-confirm="<?php esc_attr_e( 'Disable Disk Cache, remove the drop-in and delete all cached files?', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">
									<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_PAGE_CACHE ); ?>" />
									<input type="hidden" name="rlcp_page_cache_action" value="disable" />
									<?php wp_nonce_field( self::ACTION_PAGE_CACHE, 'rlcp_page_cache_nonce' ); ?>
									<button type="submit" class="button rlcp-btn" <?php disabled( ! $active ); ?>><?php esc_html_e( 'Disable Disk Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-rlcp-confirm="<?php esc_attr_e( 'Clear all cached pages?', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">
									<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_PAGE_CACHE ); ?>" />
									<input type="hidden" name="rlcp_page_cache_action" value="purge" />
									<?php wp_nonce_field( self::ACTION_PAGE_CACHE, 'rlcp_page_cache_nonce' ); ?>
									<button type="submit" class="button rlcp-btn" <?php disabled( ! $active ); ?>><?php esc_html_e( 'Clear all', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_PAGE_CACHE ); ?>" />
									<input type="hidden" name="rlcp_page_cache_action" value="selftest" />
									<?php wp_nonce_field( self::ACTION_PAGE_CACHE, 'rlcp_page_cache_nonce' ); ?>
									<button type="submit" class="button rlcp-btn" <?php disabled( ! $active ); ?>><?php esc_html_e( 'Run self-test', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
								</form>
							</div>

							<?php if ( ! empty( $last_test['message'] ) ) : ?>
								<p class="rlcp-field__hint rlcp-page-cache-last-test"><?php echo esc_html( (string) $last_test['message'] ); ?></p>
							<?php endif; ?>

							<?php if ( empty( $wp_config['writable'] ) && ( empty( $wp_config['has_define'] ) || true !== $wp_config['value'] ) ) : ?>
								<div class="notice notice-warning inline rlcp-page-cache-manual">
									<p><?php esc_html_e( 'wp-config.php is not writable. Add this line to wp-config.php manually, then enable Disk Cache again:', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
									<p><code><?php echo esc_html( (string) $wp_config['manual_line'] ); ?></code></p>
								</div>
							<?php endif; ?>

							<?php if ( $this->disk_cache->has_foreign_dropin() ) : ?>
								<div class="notice notice-warning inline"><p><?php esc_html_e( 'Another plugin owns wp-content/advanced-cache.php. Disk Cache will not overwrite it.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p></div>
							<?php endif; ?>
						</div>
					</section>

					<section class="rlcp-card rlcp-page-cache-cached" id="rlcp-page-cache-cached">
						<div class="rlcp-card__head">
							<h2 class="rlcp-card__title"><?php esc_html_e( 'Cached pages', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
							<span class="rlcp-facts__label">
								<?php
								printf(
									/* translators: %d: number of cached pages. */
									esc_html__( '%d cached', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
									(int) $stats['pages']
								);
								?>
							</span>
						</div>
						<div class="rlcp-card__body">
							<?php if ( 0 === (int) $cached_results['total'] ) : ?>
								<p class="rlcp-field__hint" style="margin:0;"><?php esc_html_e( 'No pages are cached yet. Each public page is cached the first time a visitor loads it while Disk Cache is enabled.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
							<?php else : ?>
								<div class="rlcp-page-cache-cached__toolbar">
									<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) . '#rlcp-tab-page_cache' ); ?>" class="rlcp-page-cache-cached__filter">
										<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
										<input type="hidden" name="rlcp_cached_orderby" value="<?php echo esc_attr( (string) $cached_results['orderby'] ); ?>" />
										<input type="hidden" name="rlcp_cached_order" value="<?php echo esc_attr( (string) $cached_results['order'] ); ?>" />
										<label class="screen-reader-text" for="rlcp-cached-search"><?php esc_html_e( 'Search cached pages', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
										<input type="search" id="rlcp-cached-search" name="rlcp_cached_search" value="<?php echo esc_attr( (string) $cached_results['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search cached pages…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>" />
										<label class="screen-reader-text" for="rlcp-cached-per-page"><?php esc_html_e( 'Per page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
										<select id="rlcp-cached-per-page" name="rlcp_cached_per_page">
											<?php foreach ( array( 25, 50, 100 ) as $rlcp_per_page_choice ) : ?>
												<option value="<?php echo esc_attr( (string) $rlcp_per_page_choice ); ?>" <?php selected( (int) $cached_results['per_page'], (int) $rlcp_per_page_choice ); ?>>
													<?php
													printf(
														/* translators: %d: number of cached pages shown per page. */
														esc_html__( '%d per page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
														(int) $rlcp_per_page_choice
													);
													?>
												</option>
											<?php endforeach; ?>
										</select>
										<button type="submit" class="button"><?php esc_html_e( 'Filter', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
										<?php if ( '' !== (string) $cached_results['search'] ) : ?>
											<a class="button-link" href="<?php echo esc_url( $cached_clear_search_url ); ?>"><?php esc_html_e( 'Clear search', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a>
										<?php endif; ?>
									</form>
									<?php if ( (int) $cached_results['pages'] > 1 ) : ?>
										<div class="tablenav-pages rlcp-page-cache-cached__pagination">
											<a class="button rlcp-cached-page-link" href="<?php echo esc_url( $cached_link( array( 'rlcp_cached_page' => 1 ) ) ); ?>" aria-label="<?php esc_attr_e( 'First page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">&laquo;</a>
											<a class="button rlcp-cached-page-link" href="<?php echo esc_url( $cached_link( array( 'rlcp_cached_page' => max( 1, (int) $cached_results['page'] - 1 ) ) ) ); ?>" aria-label="<?php esc_attr_e( 'Previous page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">&lsaquo;</a>
											<span class="rlcp-page-cache-cached__page-of">
												<?php
												printf(
													/* translators: 1: current page, 2: total number of pages. */
													esc_html__( 'Page %1$d of %2$d', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
													(int) $cached_results['page'],
													(int) $cached_results['pages']
												);
												?>
											</span>
											<a class="button rlcp-cached-page-link" href="<?php echo esc_url( $cached_link( array( 'rlcp_cached_page' => min( (int) $cached_results['pages'], (int) $cached_results['page'] + 1 ) ) ) ); ?>" aria-label="<?php esc_attr_e( 'Next page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">&rsaquo;</a>
											<a class="button rlcp-cached-page-link" href="<?php echo esc_url( $cached_link( array( 'rlcp_cached_page' => (int) $cached_results['pages'] ) ) ); ?>" aria-label="<?php esc_attr_e( 'Last page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">&raquo;</a>
										</div>
									<?php endif; ?>
								</div>
								<?php if ( empty( $cached_pages ) ) : ?>
									<p class="rlcp-field__hint">
										<?php esc_html_e( 'No cached pages match your search.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
										<a href="<?php echo esc_url( $cached_clear_search_url ); ?>"><?php esc_html_e( 'Clear search', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a>
									</p>
								<?php else : ?>
									<table class="rlcp-table rlcp-page-cache-cached__table">
										<thead>
											<tr>
												<th scope="col">
													<a class="rlcp-sort<?php echo $cached_sort_page['sorted'] ? esc_attr( ' is-sorted' ) : ''; ?>" href="<?php echo esc_url( $cached_sort_page['url'] ); ?>">
														<?php esc_html_e( 'Page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
														<span class="rlcp-sort__indicator" aria-hidden="true"><?php echo esc_html( (string) $cached_sort_page['indicator'] ); ?></span>
													</a>
												</th>
												<th scope="col">
													<a class="rlcp-sort<?php echo $cached_sort_time['sorted'] ? esc_attr( ' is-sorted' ) : ''; ?>" href="<?php echo esc_url( $cached_sort_time['url'] ); ?>">
														<?php esc_html_e( 'Cached', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
														<span class="rlcp-sort__indicator" aria-hidden="true"><?php echo esc_html( (string) $cached_sort_time['indicator'] ); ?></span>
													</a>
												</th>
												<th scope="col">
													<a class="rlcp-sort<?php echo $cached_sort_size['sorted'] ? esc_attr( ' is-sorted' ) : ''; ?>" href="<?php echo esc_url( $cached_sort_size['url'] ); ?>">
														<?php esc_html_e( 'Size', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
														<span class="rlcp-sort__indicator" aria-hidden="true"><?php echo esc_html( (string) $cached_sort_size['indicator'] ); ?></span>
													</a>
												</th>
												<th scope="col"><?php esc_html_e( 'Action', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ( $cached_pages as $entry ) : ?>
												<tr>
													<td>
														<a href="<?php echo esc_url( (string) $entry['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( (string) $entry['path'] ); ?></a>
														<?php if ( ! empty( $entry['mobile'] ) ) : ?>
															<span class="rlcp-pill rlcp-pill--idle"><?php esc_html_e( 'Mobile', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
														<?php endif; ?>
														<?php if ( ! empty( $entry['expired'] ) ) : ?>
															<span class="rlcp-pill rlcp-pill--warn"><?php esc_html_e( 'Expired', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
														<?php endif; ?>
														<span class="rlcp-field__hint"><?php echo esc_html( (string) $entry['host'] ); ?></span>
													</td>
													<td title="<?php echo esc_attr( date_i18n( 'Y-m-d H:i:s', (int) $entry['cached_at'] ) ); ?>"><?php echo esc_html( date_i18n( 'j M Y H:i', (int) $entry['cached_at'] ) ); ?></td>
													<td><?php echo esc_html( (string) $entry['size_human'] ); ?></td>
													<td>
														<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rlcp-page-cache-cached__purge">
															<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_PAGE_CACHE ); ?>" />
															<input type="hidden" name="rlcp_page_cache_action" value="purge_page" />
															<input type="hidden" name="rlcp_cache_entry" value="<?php echo esc_attr( (string) $entry['relative'] ); ?>" />
															<?php wp_nonce_field( self::ACTION_PAGE_CACHE, 'rlcp_page_cache_nonce' ); ?>
															<button type="submit" class="button rlcp-btn"><?php esc_html_e( 'Clear this page', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
														</form>
													</td>
												</tr>
											<?php endforeach; ?>
										</tbody>
									</table>
								<?php endif; ?>
								<p class="rlcp-field__hint rlcp-page-cache-cached__count">
									<?php
									if ( '' !== (string) $cached_results['search'] ) {
										printf(
											/* translators: 1: number of cached pages matching the search, 2: total number of cached pages. */
											esc_html__( '%1$s of %2$s cached pages match the search.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
											esc_html( number_format_i18n( (int) $cached_results['filtered'] ) ),
											esc_html( number_format_i18n( (int) $cached_results['total'] ) )
										);
									} else {
										printf(
											/* translators: %s: number of cached pages. */
											esc_html( _n( '%s cached page', '%s cached pages', (int) $cached_results['filtered'], 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside _n before number formatting.
											esc_html( number_format_i18n( (int) $cached_results['filtered'] ) )
										);
									}
									?>
								</p>
							<?php endif; ?>
						</div>
					</section>

					<section class="rlcp-card rlcp-page-cache-settings" id="rlcp-page-cache-settings">
						<div class="rlcp-card__head">
							<h2 class="rlcp-card__title"><?php esc_html_e( 'Disk Cache settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
						</div>
						<div class="rlcp-card__body">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rlcp-page-cache-form">
								<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_PAGE_CACHE ); ?>" />
								<input type="hidden" name="rlcp_page_cache_action" value="save" />
								<?php wp_nonce_field( self::ACTION_PAGE_CACHE, 'rlcp_page_cache_nonce' ); ?>
								<table class="form-table rlcp-premium-settings" role="presentation">
									<tr>
										<th scope="row"><?php esc_html_e( 'Enable Disk Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></th>
										<td>
											<label for="rlcp-page-cache-enabled"><input type="checkbox" id="rlcp-page-cache-enabled" name="rlcp_disk_cache[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> /> <?php esc_html_e( 'Enable Disk Cache for this site.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
											<p class="rlcp-field__hint"><?php esc_html_e( 'Saves ready-made HTML copies of public pages for guests and serves them without rebuilding WordPress.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="rlcp-page-cache-lifespan"><?php esc_html_e( 'Cache lifespan', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label></th>
										<td>
											<input type="number" id="rlcp-page-cache-lifespan" name="rlcp_disk_cache[lifespan_hours]" value="<?php echo esc_attr( (string) (int) $settings['lifespan_hours'] ); ?>" min="<?php echo esc_attr( (string) RLCP_Disk_Cache::MIN_LIFESPAN ); ?>" max="<?php echo esc_attr( (string) RLCP_Disk_Cache::MAX_LIFESPAN ); ?>" step="1" class="small-text" /> <?php esc_html_e( 'hours', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
											<p class="rlcp-field__hint"><?php esc_html_e( 'Cached pages are rebuilt automatically after this many hours (default 10).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><?php esc_html_e( 'Mobile cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></th>
										<td>
											<label for="rlcp-page-cache-mobile"><input type="checkbox" id="rlcp-page-cache-mobile" name="rlcp_disk_cache[mobile_cache]" value="1" <?php checked( ! empty( $settings['mobile_cache'] ) ); ?> /> <?php esc_html_e( 'Save a separate mobile copy for mobile visitors.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
											<p class="rlcp-field__hint"><?php esc_html_e( 'Turn this on only if your theme serves different HTML for mobile visitors (off by default).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="rlcp-page-cache-excluded-urls"><?php esc_html_e( 'Excluded URLs', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label></th>
										<td>
											<textarea id="rlcp-page-cache-excluded-urls" name="rlcp_disk_cache[excluded_urls]" rows="4" class="large-text code" spellcheck="false"><?php echo esc_textarea( (string) $settings['excluded_urls'] ); ?></textarea>
											<p class="rlcp-field__hint"><?php esc_html_e( 'One path or URL per line; (.*) is a wildcard and # starts a comment. Cache Headers exclusions and excluded page IDs are always respected too.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="rlcp-page-cache-excluded-cookies"><?php esc_html_e( 'Excluded cookies', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label></th>
										<td>
											<textarea id="rlcp-page-cache-excluded-cookies" name="rlcp_disk_cache[excluded_cookies]" rows="3" class="large-text code" spellcheck="false"><?php echo esc_textarea( (string) $settings['excluded_cookies'] ); ?></textarea>
											<p class="rlcp-field__hint"><?php esc_html_e( 'One cookie name prefix per line. WordPress login, comment author and WooCommerce cart/session cookies are always excluded.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="rlcp-page-cache-excluded-agents"><?php esc_html_e( 'Excluded user agents', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label></th>
										<td>
											<textarea id="rlcp-page-cache-excluded-agents" name="rlcp_disk_cache[excluded_user_agents]" rows="3" class="large-text code" spellcheck="false"><?php echo esc_textarea( (string) $settings['excluded_user_agents'] ); ?></textarea>
											<p class="rlcp-field__hint"><?php esc_html_e( 'One user-agent fragment per line to bypass the cache (for example bots or monitoring tools).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><?php esc_html_e( 'Serve without PHP', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?> <span class="rlcp-advanced-badge"><?php esc_html_e( 'Advanced', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span></th>
										<td>
											<label for="rlcp-page-cache-htaccess"><input type="checkbox" id="rlcp-page-cache-htaccess" name="rlcp_disk_cache[serve_without_php]" value="1" <?php checked( ! empty( $settings['serve_without_php'] ) && ! empty( $settings['serve_without_php_verified'] ) ); ?> <?php disabled( ! $active || ! $ht_ok ); ?> /> <?php esc_html_e( 'Serve cached HTML directly with Apache/LiteSpeed (Apache/LiteSpeed only).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
											<p class="rlcp-field__hint"><?php esc_html_e( 'Adds a managed # BEGIN RL Cache block to the site .htaccess so Apache/LiteSpeed serves cached HTML without PHP. It is enabled only after a guest self-test passes and is removed when disabled.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
											<?php if ( ! $ht_ok ) : ?>
												<p class="rlcp-field__hint"><?php echo esc_html( is_wp_error( $htaccess ) ? $htaccess->get_error_message() : __( 'Requires Apache or LiteSpeed and a writable .htaccess.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ); ?></p>
											<?php endif; ?>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="rlcp-page-cache-max-size"><?php esc_html_e( 'Maximum cache size', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label></th>
										<td>
											<input type="number" id="rlcp-page-cache-max-size" name="rlcp_disk_cache[max_size_mb]" value="<?php echo esc_attr( (string) (int) $settings['max_size_mb'] ); ?>" min="<?php echo esc_attr( (string) RLCP_Disk_Cache::MIN_MAX_SIZE ); ?>" max="<?php echo esc_attr( (string) RLCP_Disk_Cache::MAX_MAX_SIZE ); ?>" step="10" class="small-text" /> <?php esc_html_e( 'MB', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>
											<p class="rlcp-field__hint"><?php esc_html_e( 'Stop caching and show a notice when the disk cache reaches this size (default 500 MB).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="rlcp-page-cache-max-files"><?php esc_html_e( 'Maximum cached files', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label></th>
										<td>
											<input type="number" id="rlcp-page-cache-max-files" name="rlcp_disk_cache[max_files]" value="<?php echo esc_attr( (string) (int) $settings['max_files'] ); ?>" min="<?php echo esc_attr( (string) RLCP_Disk_Cache::MIN_MAX_FILES ); ?>" max="<?php echo esc_attr( (string) RLCP_Disk_Cache::MAX_MAX_FILES ); ?>" step="100" class="small-text" />
											<p class="rlcp-field__hint"><?php esc_html_e( 'Stop caching when this many cached files exist (default 20,000).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
										</td>
									</tr>
								</table>
								<div class="rlcp-settings-actions">
									<button type="submit" class="button button-primary rlcp-btn rlcp-btn--primary"><?php esc_html_e( 'Save settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
								</div>
							</form>
						</div>
					</section>
				<?php endif; ?>
			</div>
			<?php
		}

		/**
		 * Handle Page Cache actions (admin-post).
		 *
		 * @return void
		 */
		public function handle_page_cache_action() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to manage the page cache.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), '', array( 'response' => 403 ) );
			}

			check_admin_referer( self::ACTION_PAGE_CACHE, 'rlcp_page_cache_nonce' );

			if ( ! $this->disk_cache ) {
				$this->flash( 'error', __( 'Disk Cache is not available.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				$this->redirect_to_page_cache();
			}

			$action = isset( $_POST['rlcp_page_cache_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['rlcp_page_cache_action'] ) ) : '';

			if ( 'enable' === $action ) {
				$result = $this->disk_cache->enable();
				$type   = ! empty( $result['ok'] ) ? 'success' : 'error';
				$this->flash( $type, (string) $result['message'], isset( $result['details'] ) ? (array) $result['details'] : array() );
				$this->redirect_to_page_cache();
			}

			if ( 'disable' === $action ) {
				$result = $this->disk_cache->disable();
				$this->flash( 'success', (string) $result['message'] );
				$this->redirect_to_page_cache();
			}

			if ( 'purge' === $action ) {
				if ( ! $this->disk_cache->is_active() ) {
					$this->flash( 'error', __( 'Disk Cache is not active, so nothing was purged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
					$this->redirect_to_page_cache();
				}

				$count = $this->disk_cache->purge_all( 'manual' );
				$this->flash(
					'success',
					sprintf(
						/* translators: %d: number of cached pages removed. */
						__( 'Disk Cache cleared (%d cached page(s) removed).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						(int) $count
					)
				);
				$this->redirect_to_page_cache();
			}

			if ( 'selftest' === $action ) {
				$test = $this->disk_cache->run_self_test();
				$this->flash(
					! empty( $test['pass'] ) ? 'success' : 'error',
					! empty( $test['pass'] )
						? __( 'Disk Cache self-test passed: guest request received MISS then HIT.', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
						: sprintf(
							/* translators: %s: self-test failure reason. */
							__( 'Disk Cache self-test failed: %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							(string) $test['message']
						),
					array(
						__( 'First request', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => (string) $test['first'],
						__( 'Second request', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $test['second'],
					)
				);
				$this->redirect_to_page_cache();
			}

			if ( 'purge_page' === $action ) {
				if ( ! $this->disk_cache->is_active() ) {
					$this->flash( 'error', __( 'Disk Cache is not active, so nothing was purged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
					$this->redirect_to_page_cache();
				}

				$entry  = isset( $_POST['rlcp_cache_entry'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['rlcp_cache_entry'] ) ) : '';
				$result = $this->disk_cache->purge_cached_page( $entry, 'manual' );

				if ( ! empty( $result['removed'] ) ) {
					$this->flash(
						'success',
						sprintf(
							/* translators: 1: page URL or path, 2: number of files removed. */
							__( 'Cached page cleared: %1$s (%2$d file(s)).', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							(string) $result['url'],
							(int) $result['removed']
						)
					);
				} else {
					$this->flash( 'error', __( 'That cached page was not found. Reload the page and try again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				}

				$this->redirect_to_page_cache();
			}

			if ( 'save' === $action ) {
				$raw   = isset( $_POST['rlcp_disk_cache'] ) && is_array( $_POST['rlcp_disk_cache'] ) ? wp_unslash( $_POST['rlcp_disk_cache'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by RLCP_Disk_Cache::sanitize_settings().
				$clean = $this->disk_cache->sanitize_settings( $raw );
				$mode  = $this->disk_cache->mode( true );
				$want  = ! empty( $clean['enabled'] );

				if ( $want && RLCP_Cache_Mode::MODE_DISK !== $mode['mode'] ) {
					$this->flash( 'error', RLCP_Cache_Mode::mode_sentence( $mode ) );
					$this->redirect_to_page_cache();
				}

				$serve_wanted = ! empty( $clean['serve_without_php'] );
				$active       = $this->disk_cache->is_active();

				if ( ! $want ) {
					$clean['enabled']                    = 0;
					$clean['serve_without_php']          = 0;
					$clean['serve_without_php_verified'] = 0;
					$this->disk_cache->save_settings( $clean );

					if ( $active ) {
						$result = $this->disk_cache->disable();
						$this->flash( 'success', (string) $result['message'] );
					} else {
						$this->flash( 'success', __( 'Page Cache settings saved. Disk Cache is off.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
					}

					$this->redirect_to_page_cache();
				}

				$clean['enabled']                    = 1;
				$clean['serve_without_php']          = 0;
				$clean['serve_without_php_verified'] = 0;
				$this->disk_cache->save_settings( $clean );

				if ( ! $active ) {
					$result = $this->disk_cache->enable();

					if ( empty( $result['ok'] ) ) {
						$this->flash( 'error', (string) $result['message'], isset( $result['details'] ) ? (array) $result['details'] : array() );
						$this->redirect_to_page_cache();
					}

					$details = isset( $result['details'] ) ? (array) $result['details'] : array();
					$message = (string) $result['message'];
					$type    = 'success';

					if ( $serve_wanted ) {
						$ht = $this->disk_cache->enable_serve_without_php();

						if ( empty( $ht['ok'] ) ) {
							$message = sprintf(
								/* translators: 1: enable message, 2: htaccess failure reason. */
								__( '%1$s Serve without PHP could not be enabled: %2$s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								$message,
								(string) $ht['message']
							);
							$type = 'warning';
						} else {
							$details = array_merge( $details, isset( $ht['details'] ) ? (array) $ht['details'] : array() );
							$message = $message . ' ' . (string) $ht['message'];
						}
					}

					$this->flash( $type, $message, $details );
					$this->redirect_to_page_cache();
				}

				$config = $this->disk_cache->write_config_file();

				if ( is_wp_error( $config ) ) {
					$this->flash( 'error', $config->get_error_message() );
					$this->redirect_to_page_cache();
				}

				$this->disk_cache->purge_all( 'settings' );

				if ( $serve_wanted ) {
					$ht = $this->disk_cache->enable_serve_without_php();

					if ( empty( $ht['ok'] ) ) {
						$settings                               = $this->disk_cache->get_settings();
						$settings['serve_without_php']          = 0;
						$settings['serve_without_php_verified'] = 0;
						update_option( RLCP_Disk_Cache::SETTINGS_OPTION, $settings, false );
						$this->flash(
							'warning',
							sprintf(
								/* translators: %s: htaccess failure reason. */
								__( 'Page Cache settings saved, but Serve without PHP could not be enabled: %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								(string) $ht['message']
							),
							isset( $ht['details'] ) ? (array) $ht['details'] : array()
						);
						$this->redirect_to_page_cache();
					}

					$this->flash( 'success', __( 'Page Cache settings saved and Serve without PHP enabled.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), isset( $ht['details'] ) ? (array) $ht['details'] : array() );
					$this->redirect_to_page_cache();
				}

				$off = $this->disk_cache->disable_serve_without_php();

				if ( empty( $off['ok'] ) ) {
					$this->flash( 'warning', (string) $off['message'] );
					$this->redirect_to_page_cache();
				}

				$this->flash( 'success', __( 'Page Cache settings saved and cached pages were cleared.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				$this->redirect_to_page_cache();
			}

			$this->flash( 'error', __( 'Unknown Page Cache action.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			$this->redirect_to_page_cache();
		}

		/**
		 * Redirect back to the Page Cache panel.
		 *
		 * @return void
		 */
		private function redirect_to_page_cache() {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#rlcp-tab-page_cache' ) );
			exit;
		}

		/**
		 * Render the Import / Export tab.
		 *
		 * @return void
		 */
		private function render_transfer_panel() {
			$max_size = size_format( RLCP_Transfer::MAX_IMPORT_BYTES );
			?>
			<div class="rlcp-transfer-grid">
				<section class="rlcp-card">
					<div class="rlcp-card__head">
						<h2 class="rlcp-card__title"><?php esc_html_e( 'Export settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					</div>
					<div class="rlcp-card__body">
						<p class="rlcp-transfer__lead"><?php esc_html_e( 'Download a JSON backup of the plugin settings.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
						<p class="rlcp-field__hint"><?php esc_html_e( 'The file includes the cPanel URL and username, connection options, cache headers, exclusions, script and CSS lists and automatic purge triggers. Passwords, API tokens and stored credentials are never included.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rlcp-transfer__form">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_EXPORT ); ?>" />
							<?php wp_nonce_field( self::ACTION_EXPORT, 'rlcp_export_nonce' ); ?>
							<button type="submit" class="button rlcp-btn rlcp-btn--primary"><?php esc_html_e( 'Export settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
						</form>
						<p class="rlcp-transfer__note"><?php esc_html_e( 'Keep the exported file private: it contains your cPanel URL and username.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					</div>
				</section>

				<section class="rlcp-card">
					<div class="rlcp-card__head">
						<h2 class="rlcp-card__title"><?php esc_html_e( 'Import settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					</div>
					<div class="rlcp-card__body">
						<p class="rlcp-transfer__lead"><?php esc_html_e( 'Upload a JSON settings file exported by this plugin to replace the current settings.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
						<p class="rlcp-field__hint"><?php esc_html_e( 'Imported values are validated and sanitized before they are applied. Passwords and API tokens are never imported: credential fields in the file are ignored and your existing stored credential is kept unchanged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="rlcp-transfer__form">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_IMPORT ); ?>" />
							<?php wp_nonce_field( self::ACTION_IMPORT, 'rlcp_import_nonce' ); ?>
							<label class="rlcp-field__label" for="rlcp_import_file"><?php esc_html_e( 'Settings JSON file', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></label>
							<input type="file" id="rlcp_import_file" name="rlcp_import_file" accept=".json,application/json" />
							<p class="rlcp-field__hint">
								<?php
								printf(
									/* translators: %s: maximum upload size, for example 256 KB. */
									esc_html__( 'Maximum size: %s. Only files exported by this plugin are accepted.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
									esc_html( $max_size )
								);
								?>
							</p>
							<button type="submit" class="button rlcp-btn"><?php esc_html_e( 'Import settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
						</form>
						<p class="rlcp-transfer__note"><?php esc_html_e( 'Importing replaces the current settings. Export a backup first. Status, history, cached state and queued events are not imported.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					</div>
				</section>
			</div>
			<?php
		}

		/**
		 * Render the settings sections inside one options.php form.
		 *
		 * Each section is its own panel controlled by the vertical menu.
		 *
		 * @param array $sections Settings section definitions.
		 * @return void
		 */
		private function render_settings_panels( array $sections ) {
			?>
			<form method="post" action="options.php" id="rlcp-settings-form" class="rlcp-settings-form">
				<?php settings_fields( RLCP_Settings::OPTION_GROUP ); ?>
				<?php foreach ( $sections as $key => $conf ) : ?>
					<section class="rlcp-tab-panel" id="rlcp-settings-<?php echo esc_attr( $key ); ?>" role="tabpanel" aria-labelledby="rlcp-menu-btn-<?php echo esc_attr( $key ); ?>" data-rlcp-tab-panel="<?php echo esc_attr( $key ); ?>">
						<section class="rlcp-card" id="rlcp-settings-card-<?php echo esc_attr( $key ); ?>">
							<div class="rlcp-card__head">
								<h2 class="rlcp-card__title"><?php echo wp_kses_post( (string) $conf['label'] ); ?></h2>
							</div>
							<div class="rlcp-card__body">
								<?php $this->render_settings_section( $conf['section'] ); ?>
								<div class="rlcp-settings-actions">
									<button type="submit" class="button button-primary rlcp-btn rlcp-btn--primary"><?php esc_html_e( 'Save settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
								</div>
							</div>
						</section>
					</section>
				<?php endforeach; ?>
			</form>
			<?php
		}

		/**
		 * Render one registered settings section and its fields.
		 *
		 * Mirrors do_settings_sections() for a single section so the form can
		 * be split into tabs while still submitting as one form.
		 *
		 * @param string $section_id Section ID.
		 * @return void
		 */
		private function render_settings_section( $section_id ) {
			global $wp_settings_sections, $wp_settings_fields;

			if ( empty( $wp_settings_sections[ self::PAGE_SLUG ][ $section_id ] ) ) {
				return;
			}

			$section = $wp_settings_sections[ self::PAGE_SLUG ][ $section_id ];

			if ( ! empty( $section['callback'] ) ) {
				call_user_func( $section['callback'], $section );
			}

			if ( empty( $wp_settings_fields[ self::PAGE_SLUG ][ $section_id ] ) ) {
				return;
			}
			?>
			<table class="form-table" role="presentation">
				<?php do_settings_fields( self::PAGE_SLUG, $section_id ); ?>
			</table>
			<?php
		}

		/**
		 * Diagnostics block.
		 *
		 * @return void
		 */
		private function render_diagnostics() {
			$is_production = function_exists( 'rlcp_is_production_environment' ) && rlcp_is_production_environment();
			$configured    = $this->settings->is_configured();
			$auto          = $this->settings->is_auto_clear_enabled();
			$next_run      = wp_next_scheduled( RLCP_Purger::CRON_HOOK );
			$pending       = $this->purger->pending_count();

			$cache_snapshot = $this->cache_state_snapshot();
			$state_label    = ! $cache_snapshot['known']
				? __( 'Unknown', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
				: ( ! empty( $cache_snapshot['enabled'] ) ? __( 'On', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Off', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );

			$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
			$stuck         = $pending > 0 && ! $next_run;

						$cache_mode = $this->disk_cache ? $this->disk_cache->mode() : array();

						$rows = array(
							__( 'Environment', 'rl-cache-performance-for-cpanel-with-nginx-caching' )     => $is_production ? __( 'Production', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Not production', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Page cache mode', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => ! empty( $cache_mode['label'] ) ? (string) $cache_mode['label'] : '—',
							__( 'NGINX caching', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => $state_label,
							__( 'Credentials', 'rl-cache-performance-for-cpanel-with-nginx-caching' )     => $configured ? __( 'Configured', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Incomplete', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Token storage', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => $this->secret_storage_label(),
							__( 'Authentication', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => RLCP_Settings::AUTH_API_TOKEN === $this->settings->auth_method() ? __( 'API token', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Password', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Automatic purge', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => $auto ? __( 'On', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Off', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Cache headers', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => ! $this->settings->is_cache_headers_enabled()
								? __( 'Off', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
								: ( $is_production ? __( 'Managed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Production only', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
							__( 'Script defer', 'rl-cache-performance-for-cpanel-with-nginx-caching' )    => $this->settings->is_script_defer_enabled() ? __( 'On', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Off', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Script delay', 'rl-cache-performance-for-cpanel-with-nginx-caching' )    => $this->settings->is_script_delay_enabled()
								? ( $this->settings->is_delay_interaction_only() ? __( 'On (interaction only)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'On (interaction or +2.5 s)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) )
								: __( 'Off', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Inline snippets', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => $this->settings->is_delay_inline_enabled() ? __( 'Delayed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Untouched', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Async CSS', 'rl-cache-performance-for-cpanel-with-nginx-caching' )       => $this->settings->is_async_css_enabled() ? __( 'On', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Off', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							__( 'Queue delay', 'rl-cache-performance-for-cpanel-with-nginx-caching' )     => sprintf(
								/* translators: %d: queue delay in seconds. */
								__( '%d s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								(int) $this->settings->get( 'rlcp_queue_delay', 15 )
							),
							__( 'Queued events', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => (string) $pending,
							__( 'Next run', 'rl-cache-performance-for-cpanel-with-nginx-caching' )        => $next_run
							? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next_run )
							: '—',
						);

						if ( $cron_disabled || $stuck ) {
							$rows[ __( 'Queue health', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ] = $cron_disabled
								? __( 'WP-Cron is disabled in wp-config', 'rl-cache-performance-for-cpanel-with-nginx-caching' )
								: __( 'Queued but unscheduled — check WP-Cron', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
						}

						?>
			<section class="rlcp-card">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title"><?php esc_html_e( 'At a glance', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<?php if ( ! $is_production ) : ?>
						<span class="rlcp-pill rlcp-pill--warn"><?php esc_html_e( 'Purging blocked', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
					<?php elseif ( ! $configured ) : ?>
						<span class="rlcp-pill rlcp-pill--warn"><?php esc_html_e( 'Needs setup', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="rlcp-card__body">
					<dl class="rlcp-facts">
						<?php foreach ( $rows as $label => $value ) : ?>
							<div class="rlcp-facts__row">
								<dt class="rlcp-facts__label"><?php echo esc_html( $label ); ?></dt>
								<dd class="rlcp-facts__value"><?php echo esc_html( $value ); ?></dd>
							</div>
						<?php endforeach; ?>
					</dl>
				</div>
			</section>
			<?php
		}

		/**
		 * Last purge result panel.
		 *
		 * @param array $status Stored status.
		 * @return void
		 */
		/**
		 * Actionable guidance for a failed purge.
		 *
		 * @param string $error_class Error class from the client.
		 * @return array|null { title, hint, action, href }
		 */
		private function remediation( $error_class ) {
						$map = array(
							'config'              => array(
								'title'  => __( 'Credentials are incomplete', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'Add the cPanel URL, username, and API token, then save.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => __( 'Open the settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'href'   => '#rlcp-tab-connection',
							),
							'auth'                => array(
								'title'  => __( 'cPanel rejected the credentials', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'Create a fresh API token in cPanel and paste it into the secret field. Password mode needs the cPanel account password, not the WordPress one.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => __( 'Update the secret', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'href'   => '#rlcp_cpanel_password',
							),
							'module_missing'      => array(
								'title'  => __( 'The NginxCaching module is missing', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'This cPanel server does not expose the NginxCaching UAPI module. Ask the host to enable ea-nginx caching for this account.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => '',
								'href'   => '',
							),
							'function_missing'    => array(
								'title'  => __( 'This cPanel build lacks that function', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'The NginxCaching module exists but does not expose the requested function. Ask the host to update ea-nginx.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => '',
								'href'   => '',
							),
							'not_enabled'         => array(
								'title'  => __( 'NGINX caching is off for this account', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'Turn on NGINX caching for the domain in cPanel, then purge again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => '',
								'href'   => '',
							),
							'network'             => array(
								'title'  => __( 'cPanel could not be reached', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'Check the URL and port (usually 2083) and confirm the server can make outbound HTTPS requests to itself.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => __( 'Check the URL', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'href'   => '#rlcp_cpanel_url',
							),
							'invalid_response'    => array(
								'title'  => __( 'Unexpected response from cPanel', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'The endpoint answered with something that is not JSON. Make sure the URL points at the cPanel service and not at the website.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => __( 'Check the URL', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'href'   => '#rlcp_cpanel_url',
							),
							'environment_blocked' => array(
								'title'  => __( 'Purging is blocked on this install', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'This is not the production site, so purges are refused to protect the live cache.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => '',
								'href'   => '',
							),
							'lock_busy'           => array(
								'title'  => __( 'A purge is already running', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'   => __( 'Wait a few seconds and try again.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'action' => '',
								'href'   => '',
							),
						);

						return isset( $map[ $error_class ] ) ? $map[ $error_class ] : null;
		}

		/**
		 * Explain that purge controls and front-end features are independent.
		 *
		 * @return void
		 */
		private function render_feature_layers() {
			$layers = array(
				array(
					'tone'  => 'host',
					'tag'   => __( 'Needs cPanel NGINX', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'title' => __( 'Cache purges and NGINX controls', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'text'  => __( 'Clear cache now, automatic purges, the admin bar link and WP-CLI purge need a cPanel account with the NginxCaching module (ea-nginx) enabled and valid API credentials. Without it those actions are unavailable, but the rest of the plugin keeps working.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				),
				array(
					'tone'  => 'any',
					'tag'   => __( 'Works on any host', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'title' => __( 'Script defer, delay scripts and async CSS', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'text'  => __( 'These are WordPress output filters and work on any WordPress host, with or without NGINX or cPanel. Configure them in the Optimize group under Scripts and CSS. None of them requires cPanel credentials.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				),
				array(
					'tone'  => 'cache',
					'tag'   => __( 'Only with a shared cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'title' => __( 'Front-end cache headers', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'text'  => __( 'Only useful when a shared cache reads these headers: cPanel NGINX, a CDN or another reverse proxy. Without one, leave it off in the Cache group under Cache Headers.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				),
			);
			?>
			<section class="rlcp-card rlcp-card--layers" aria-labelledby="rlcp-layers-title">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title" id="rlcp-layers-title"><?php esc_html_e( 'Two independent feature sets', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
				</div>
				<div class="rlcp-card__body">
					<p class="rlcp-layers__lead"><?php esc_html_e( 'You can use the front-end features without cPanel or NGINX. Each group below works on its own.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					<ul class="rlcp-layers">
						<?php foreach ( $layers as $layer ) : ?>
							<li class="rlcp-layers__item">
								<div class="rlcp-layers__head">
									<span class="rlcp-layers__tag rlcp-layers__tag--<?php echo esc_attr( $layer['tone'] ); ?>"><?php echo esc_html( $layer['tag'] ); ?></span>
									<strong class="rlcp-layers__title"><?php echo esc_html( $layer['title'] ); ?></strong>
								</div>
								<p class="rlcp-layers__desc"><?php echo esc_html( $layer['text'] ); ?></p>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			</section>
			<?php
		}

		/**
		 * Three-step setup checklist.
		 *
		 * @param array $test Last connection test.
		 * @return void
		 */
		private function render_setup_checklist( array $test ) {
			$selected  = (array) $this->settings->get( 'rlcp_purge_events', array() );
			$automated = $this->settings->is_auto_clear_enabled() && ! empty( $selected );

						$steps = array(
							array(
								'label' => __( 'Save cPanel credentials', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'  => __( 'URL, username, and API token', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'done'  => $this->settings->is_configured(),
								'href'  => '#rlcp-tab-connection',
							),
							array(
								'label' => __( 'Verify the connection', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'  => ! empty( $test['ok'] )
								? sprintf(
									/* translators: %s: time ago */
									esc_html__( 'Checked %s ago — credentials and module confirmed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
									human_time_diff( (int) ( isset( $test['timestamp'] ) ? $test['timestamp'] : time() ), time() )
								)
								: __( 'Runs automatically when you save; re-check it any time', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'done'  => ! empty( $test['ok'] ),
								'href'  => '#rlcp-tab-connection',
							),
							array(
								'label' => __( 'Enable automatic purges', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'hint'  => __( 'Choose which events flush the cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								'done'  => $automated,
								'href'  => '#rlcp-settings-purge',
							),
						);

						$complete = 0;
						foreach ( $steps as $step ) {
							if ( $step['done'] ) {
								++$complete;
							}
						}

						if ( count( $steps ) === $complete ) {
							?>
				<p class="rlcp-setup-done">
					<span class="rlcp-setup-done__icon" aria-hidden="true">✓</span>
								<?php
								printf(
									/* translators: %d: number of enabled triggers */
									esc_html__( 'Purge setup complete — %d events will queue a purge automatically.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
									(int) count( $selected )
								);
								?>
				</p>
							<?php
							return;
						}
						?>
			<section class="rlcp-card rlcp-card--setup" aria-labelledby="rlcp-setup-title">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title" id="rlcp-setup-title"><?php esc_html_e( 'Finish setup for cache purges', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<span class="rlcp-card__counter">
					<?php
					echo esc_html(
						sprintf(
						/* translators: 1: completed checklist steps, 2: total checklist steps. */
							__( '%1$d of %2$d', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							(int) $complete,
							(int) count( $steps )
						)
					);
					?>
					</span>
				</div>
				<div class="rlcp-card__body">
					<p class="rlcp-field__hint rlcp-setup__note"><?php esc_html_e( 'This checklist only applies to cache purges. Script defer, Delay scripts and CSS optimisation can be used without cPanel credentials.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					<ol class="rlcp-steps">
						<?php foreach ( $steps as $index => $step ) : ?>
							<li class="rlcp-step<?php echo $step['done'] ? ' is-done' : ''; ?>">
								<span class="rlcp-step__marker" aria-hidden="true"><?php echo $step['done'] ? '✓' : esc_html( (string) ( $index + 1 ) ); ?></span>
								<span class="rlcp-step__text">
									<span class="rlcp-step__label"><?php echo esc_html( $step['label'] ); ?></span>
									<span class="rlcp-step__hint"><?php echo esc_html( $step['hint'] ); ?></span>
								</span>
								<?php if ( ! $step['done'] ) : ?>
									<a class="rlcp-step__link" href="<?php echo esc_url( $step['href'] ); ?>"><?php esc_html_e( 'Do it', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				</div>
			</section>
			<?php
		}

		/**
		 * Human label for how the token is stored.
		 *
		 * @return string
		 */
		private function secret_storage_label() {
			$labels = array(
				'constant'        => __( 'wp-config constant', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'encrypted'       => __( 'Encrypted', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'encrypted_salts' => __( 'Encrypted (salts)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'plaintext'       => __( 'Plain text', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'broken'          => __( 'Unreadable', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'none'            => '—',
			);

			$source = $this->settings->secret_source();

			return isset( $labels[ $source ] ) ? $labels[ $source ] : '—';
		}

		/**
		 * Best-effort NGINX caching state.
		 *
		 * Uses the last state applied from WordPress, then tries the local
		 * ea-nginx configuration. Returns known=false when neither is available.
		 *
		 * @return array { known, enabled, source, reason, state }
		 */
		private function cache_state_snapshot() {
			$stored = $this->status->cache_state();

			if ( ! empty( $stored ) ) {
				return array(
					'known'   => true,
					'enabled' => ! empty( $stored['enabled'] ),
					'source'  => 'stored',
					'reason'  => isset( $stored['source'] ) ? (string) $stored['source'] : 'admin',
					'state'   => $stored,
				);
			}

			$local = $this->status->detect_local_cache_state( (string) $this->settings->get( 'rlcp_cpanel_username' ) );

			if ( ! empty( $local['known'] ) ) {
				return array(
					'known'   => true,
					'enabled' => ! empty( $local['enabled'] ),
					'source'  => 'local',
					'reason'  => isset( $local['reason'] ) ? (string) $local['reason'] : '',
					'state'   => array(),
				);
			}

			return array(
				'known'   => false,
				'enabled' => null,
				'source'  => '',
				'reason'  => isset( $local['reason'] ) ? (string) $local['reason'] : 'not_detected',
				'state'   => array(),
			);
		}

		/**
		 * NGINX caching on/off control.
		 *
		 * The UAPI module exposes enable_cache, disable_cache, clear_cache, and
		 * reset_cache_config only. There is no read endpoint, so the pill reflects
		 * the last action applied from WordPress or a best-effort read of the
		 * local ea-nginx configuration.
		 *
		 * @return void
		 */
		private function render_cache_state() {
			$snapshot   = $this->cache_state_snapshot();
			$state      = $snapshot['state'];
			$known      = ! empty( $snapshot['known'] );
			$enabled    = $known ? ! empty( $snapshot['enabled'] ) : null;
			$configured = $this->settings->is_configured();

			if ( ! $known ) {
				$tone  = 'idle';
				$label = __( 'Unknown', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} elseif ( $enabled ) {
				$tone  = 'ok';
				$label = __( 'On', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			} else {
				$tone  = 'warn';
				$label = __( 'Off', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}
			?>
			<section class="rlcp-card">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title"><?php esc_html_e( 'NGINX caching', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<span class="rlcp-pill rlcp-pill--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span>
				</div>
				<div class="rlcp-card__body">
					<p class="rlcp-field__hint" style="margin-top:0;"><?php esc_html_e( 'cPanel exposes only enable, disable, and clear for this module — there is no status endpoint, so this shows the last action applied from WordPress or a best-effort read of the local ea-nginx configuration.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>

					<?php if ( $known && 'stored' === $snapshot['source'] && ! empty( $state['timestamp'] ) ) : ?>
						<p class="rlcp-state-line">
							<?php
							printf(
								/* translators: 1: enabled|disabled, 2: time ago */
								esc_html__( 'Last set to %1$s %2$s ago.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
								esc_html( $enabled ? __( 'enabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'disabled', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
								esc_html( human_time_diff( (int) $state['timestamp'], time() ) )
							);
							?>
						</p>
					<?php elseif ( $known && 'local' === $snapshot['source'] ) : ?>
						<p class="rlcp-state-line"><?php esc_html_e( 'Detected from the local ea-nginx configuration. This is a best-effort read; cPanel has no status endpoint.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					<?php elseif ( ! $known ) : ?>
						<p class="rlcp-state-line"><?php esc_html_e( 'Unknown: cPanel has no status endpoint for this module and the local ea-nginx configuration could not be read on this server. Use Enable or Disable above to record the state applied from WordPress.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					<?php endif; ?>

					<?php if ( $configured ) : ?>
						<form method="post" data-rlcp-busy="<?php esc_attr_e( 'Applying…', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">
							<?php wp_nonce_field( self::ACTION_STATE, 'rlcp_state_nonce' ); ?>
							<div class="rlcp-segmented" role="group" aria-label="<?php esc_attr_e( 'NGINX caching state', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?>">
								<button type="submit" name="rlcp_state" value="enable" class="rlcp-seg<?php echo $enabled ? ' is-active' : ''; ?>" aria-pressed="<?php echo $enabled ? 'true' : 'false'; ?>"><?php esc_html_e( 'Enable', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
								<button type="submit" name="rlcp_state" value="disable" class="rlcp-seg<?php echo ( false === $enabled ) ? ' is-active' : ''; ?>" aria-pressed="<?php echo ( false === $enabled ) ? 'true' : 'false'; ?>"><?php esc_html_e( 'Disable', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></button>
							</div>
						</form>
					<?php else : ?>
						<p class="rlcp-field__hint" style="margin-bottom:0;"><?php esc_html_e( 'Save the cPanel credentials to control caching from here.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					<?php endif; ?>
				</div>
			</section>
			<?php
		}

		/**
		 * Disk Cache usage card shown on Overview while Disk Cache is active.
		 *
		 * @return void
		 */
		private function render_disk_cache_usage() {
			if ( ! $this->disk_cache || ! $this->disk_cache->is_active() ) {
				return;
			}

			$stats = $this->disk_stats();

			if ( ! is_array( $stats ) ) {
				return;
			}

			$max_bytes = (int) $stats['max_size_bytes'];
			$used      = (int) $stats['size_bytes'];
			$percent   = $max_bytes > 0 ? min( 100, ( $used / $max_bytes ) * 100 ) : 0;
			?>
			<section class="rlcp-card">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title"><?php esc_html_e( 'Disk Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<span class="rlcp-pill rlcp-pill--ok"><?php esc_html_e( 'Active', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
				</div>
				<div class="rlcp-card__body">
					<dl class="rlcp-facts">
						<div class="rlcp-facts__row">
							<dt class="rlcp-facts__label"><?php esc_html_e( 'Disk space used', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></dt>
							<dd class="rlcp-facts__value">
								<?php
								printf(
									/* translators: 1: used cache size, 2: maximum cache size, 3: percentage of the limit used. */
									esc_html__( '%1$s of %2$s (%3$s%%)', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
									esc_html( (string) $stats['size_human'] ),
									esc_html( size_format( $max_bytes ) ),
									esc_html( number_format_i18n( $percent, 1 ) )
								);
								?>
							</dd>
						</div>
						<div class="rlcp-facts__row">
							<dt class="rlcp-facts__label"><?php esc_html_e( 'Cached pages', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></dt>
							<dd class="rlcp-facts__value"><?php echo esc_html( (string) (int) $stats['pages'] ); ?></dd>
						</div>
						<div class="rlcp-facts__row">
							<dt class="rlcp-facts__label"><?php esc_html_e( 'Max files', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></dt>
							<dd class="rlcp-facts__value"><?php echo esc_html( number_format_i18n( (int) $stats['max_files'] ) ); ?></dd>
						</div>
					</dl>
					<p class="rlcp-field__hint" style="margin-bottom:0;">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#rlcp-tab-page_cache' ) ); ?>"><?php esc_html_e( 'Manage Page Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></a>
					</p>
				</div>
			</section>
			<?php
		}

		/**
		 * Last connection test breakdown.
		 *
		 * @param array $test Stored test result.
		 * @return void
		 */
		private function render_test_result( array $test ) {
			if ( empty( $test['timestamp'] ) ) {
				echo '<p class="rlcp-field__hint">' . esc_html__( 'No connection test has been run yet.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . '</p>';

				return;
			}

			$authenticated = ! empty( $test['auth_ok'] );
			$http_code     = isset( $test['http_code'] ) ? (int) $test['http_code'] : 0;
			$duration      = isset( $test['duration_ms'] ) ? (int) $test['duration_ms'] : 0;
			$endpoint      = isset( $test['url'] ) ? (string) $test['url'] : '';
			$message       = isset( $test['message'] ) ? (string) $test['message'] : '';
			$detail        = isset( $test['detail'] ) ? (string) $test['detail'] : '';

			// A successful purge afterwards proves the module answers, even when
			// this older check failed. Never contradict the newer evidence.
			$last_purge  = $this->status->last();
			$purge_after = ! empty( $last_purge['success'] )
				&& (int) $last_purge['timestamp'] > (int) $test['timestamp'];
			$stale_fail  = empty( $test['ok'] ) && $purge_after;

			$rows = array(
				__( 'Reachable', 'rl-cache-performance-for-cpanel-with-nginx-caching' )            => $http_code > 0 ? 'ok' : 'bad',
				__( 'Credentials accepted', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => $authenticated ? 'ok' : 'bad',
				__( 'NginxCaching module', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => $purge_after
					? 'ok'
					: ( $authenticated ? ( ! empty( $test['module_present'] ) ? 'ok' : 'bad' ) : 'unknown' ),
			);
			?>
			<ul class="rlcp-checks">
				<?php foreach ( $rows as $label => $state ) : ?>
					<?php
					$icons = array(
						'ok'      => '✓',
						'bad'     => '✕',
						'unknown' => '–',
					);
					$meta  = array(
						'ok'      => __( 'pass', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'bad'     => __( 'fail', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'unknown' => __( 'unknown', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					);
					?>
					<li class="rlcp-check-row is-<?php echo esc_attr( $state ); ?>">
						<span class="rlcp-check-row__icon" aria-hidden="true"><?php echo esc_html( $icons[ $state ] ); ?></span>
						<span class="rlcp-check-row__label"><?php echo esc_html( $label ); ?></span>
						<span class="rlcp-check-row__meta"><?php echo esc_html( $meta[ $state ] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php if ( '' !== $message && empty( $test['ok'] ) ) : ?>
				<p class="rlcp-field__hint"><strong><?php echo esc_html( $message ); ?></strong></p>
			<?php endif; ?>

			<?php if ( $stale_fail ) : ?>
				<p class="rlcp-field__hint">
					<?php
					printf(
						/* translators: %s: time ago */
						esc_html__( 'This check failed, but a purge succeeded %s ago — the module is working. Re-run the check to refresh it.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						esc_html( (string) human_time_diff( (int) $last_purge['timestamp'], time() ) )
					);
					?>
				</p>
			<?php endif; ?>

			<p class="rlcp-field__hint">
				<?php
				printf(
					/* translators: 1: time ago, 2: HTTP code, 3: duration in ms */
					esc_html__( 'Checked %1$s ago · HTTP %2$s · %3$s ms', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					esc_html( human_time_diff( (int) $test['timestamp'], time() ) ),
					esc_html( (string) $http_code ),
					esc_html( (string) $duration )
				);
				?>
			</p>

			<?php if ( '' !== $endpoint ) : ?>
				<details class="rlcp-details">
					<summary><?php esc_html_e( 'Endpoint and response', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></summary>
					<div class="rlcp-details__body"><?php echo esc_html( trim( $endpoint . "\n\n" . $message . "\n\n" . $detail ) ); ?></div>
				</details>
			<?php endif; ?>
			<?php
		}

		/**
		 * Overall health label for the header pill.
		 *
		 * @param array $status Last recorded status.
		 * @return array { tone, label }
		 */
		private function status_state( array $status ) {
			if ( ! $this->settings->is_configured() ) {
				if ( $this->disk_cache && $this->disk_cache->is_active() ) {
					return array(
						'tone'  => 'ok',
						'label' => __( 'Disk cache active', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					);
				}

				return array(
					'tone'  => 'warn',
					'label' => __( 'Not configured', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				);
			}

			$snapshot = $this->cache_state_snapshot();

			if ( ! empty( $snapshot['known'] ) && empty( $snapshot['enabled'] ) ) {
				return array(
					'tone'  => 'warn',
					'label' => __( 'Caching off', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				);
			}

			$test     = $this->status->last_test();
			$last     = $this->status->last();
			$purge_ok = ! empty( $last['success'] ) && (int) $last['timestamp'] > (int) ( isset( $test['timestamp'] ) ? $test['timestamp'] : 0 );

			if ( ! empty( $test['timestamp'] ) && empty( $test['ok'] ) && ! $purge_ok ) {
				return array(
					'tone'  => 'bad',
					'label' => __( 'Check failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				);
			}

			if ( empty( $status['timestamp'] ) ) {
				if ( empty( $snapshot['known'] ) ) {
					return array(
						'tone'  => 'idle',
						'label' => __( 'Unknown', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					);
				}

				return array(
					'tone'  => 'idle',
					'label' => __( 'Ready', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				);
			}

			if ( ! empty( $status['success'] ) ) {
				return array(
					'tone'  => 'ok',
					'label' => __( 'Healthy', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				);
			}

			return array(
				'tone'  => 'bad',
				'label' => __( 'Needs attention', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
			);
		}

		/**
		 * Render the last purge status panel.
		 *
		 * @param array $status Last recorded status.
		 * @return void
		 */
		private function render_status_panel( array $status ) {
			$has_status  = ! empty( $status['timestamp'] );
			$is_success  = ! empty( $status['success'] );
			$icon_tone   = ! $has_status ? 'idle' : ( $is_success ? 'ok' : 'bad' );
			$title       = $has_status
				? ( $is_success ? __( 'Succeeded', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'Failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) )
				: __( 'Not run yet', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			$message     = ! empty( $status['message'] )
				? $status['message']
				: __( 'Run a purge to confirm the cPanel connection end to end.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			$http_code   = isset( $status['http_code'] ) ? (int) $status['http_code'] : 0;
			$duration    = isset( $status['duration_ms'] ) ? (int) $status['duration_ms'] : 0;
			$error       = ! empty( $status['error_class'] ) ? $status['error_class'] : '';
			$remediation = $this->remediation( $error );
			?>
			<section class="rlcp-card rlcp-card--status">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title"><?php esc_html_e( 'Last purge', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<?php if ( $has_status ) : ?>
						<span class="rlcp-pill rlcp-pill--<?php echo $is_success ? 'ok' : 'bad'; ?>"><?php echo $is_success ? esc_html__( 'OK', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : esc_html__( 'Failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="rlcp-card__body">
					<div class="rlcp-status__headline">
						<span class="rlcp-status__icon rlcp-status__icon--<?php echo esc_attr( $icon_tone ); ?>" aria-hidden="true"><?php echo esc_html( $has_status && $is_success ? '✓' : ( $has_status ? '!' : '–' ) ); ?></span>
						<div>
							<p class="rlcp-status__title"><?php echo esc_html( $title ); ?></p>
							<p class="rlcp-status__message"><?php echo esc_html( $message ); ?></p>
						</div>
					</div>

					<?php if ( $remediation ) : ?>
						<div class="rlcp-remediation">
							<p class="rlcp-remediation__title"><?php echo esc_html( $remediation['title'] ); ?></p>
							<p class="rlcp-remediation__hint"><?php echo esc_html( $remediation['hint'] ); ?></p>
							<?php if ( ! empty( $remediation['href'] ) ) : ?>
								<a class="rlcp-remediation__link" href="<?php echo esc_url( $remediation['href'] ); ?>"><?php echo esc_html( $remediation['action'] ); ?> &rarr;</a>
							<?php endif; ?>
						</div>
					<?php endif; ?>

					<?php if ( $has_status ) : ?>
						<div class="rlcp-tiles">
							<div class="rlcp-tile">
								<span class="rlcp-tile__label"><?php esc_html_e( 'When', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
								<span class="rlcp-tile__value" title="<?php echo esc_attr( date_i18n( 'Y-m-d H:i:s', (int) $status['timestamp'] ) ); ?>"><?php echo esc_html( date_i18n( 'j M H:i', (int) $status['timestamp'] ) ); ?></span>
								<span class="rlcp-tile__meta">
								<?php
								printf(
									/* translators: %s: human-readable time difference. */
									esc_html__( '%s ago', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
									esc_html( (string) human_time_diff( (int) $status['timestamp'], time() ) )
								);
								?>
								</span>
							</div>
							<div class="rlcp-tile">
								<span class="rlcp-tile__label"><?php esc_html_e( 'HTTP', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
								<span class="rlcp-tile__value"><?php echo esc_html( (string) $http_code ); ?></span>
							</div>
							<div class="rlcp-tile">
								<span class="rlcp-tile__label"><?php esc_html_e( 'Duration', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
								<span class="rlcp-tile__value"><?php echo $duration > 0 ? esc_html( (string) $duration ) : '—'; ?><span class="rlcp-tile__unit"><?php echo $duration > 0 ? ' ms' : ''; ?></span></span>
							</div>
							<div class="rlcp-tile">
								<span class="rlcp-tile__label"><?php esc_html_e( 'Source', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
								<span class="rlcp-tile__value rlcp-tile__value--small"><?php echo esc_html( ! empty( $status['reason'] ) ? $status['reason'] : __( 'unknown', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ); ?></span>
							</div>
						</div>

						<details class="rlcp-details">
							<summary><?php esc_html_e( 'Technical details', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></summary>
							<div class="rlcp-details__body">
							<?php
								echo esc_html(
									trim(
										( ! empty( $status['context_summary'] ) ? $status['context_summary'] : __( 'No trigger context recorded.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) )
										. "\n\n"
										. ( ! empty( $status['response_body'] ) ? $status['response_body'] : __( 'No response body recorded.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) )
									)
								);
							?>
							</div>
						</details>
					<?php endif; ?>
				</div>
			</section>
			<?php
		}

		/**
		 * Rolling history list.
		 *
		 * @return void
		 */
		private function render_history() {
			$history = $this->status->history();
			?>
			<section class="rlcp-card">
				<div class="rlcp-card__head">
					<h2 class="rlcp-card__title"><?php esc_html_e( 'Recent attempts', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></h2>
					<span class="rlcp-facts__label">
						<?php
						printf(
							/* translators: %d: number of recorded attempts */
							esc_html__( '%d recorded', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
							(int) count( $history )
						);
						?>
					</span>
				</div>
				<div class="rlcp-card__body">
					<?php if ( empty( $history ) ) : ?>
						<p class="rlcp-field__hint" style="margin:0;"><?php esc_html_e( 'Nothing recorded yet. Manual and automatic purges will appear here.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></p>
					<?php else : ?>
						<table class="rlcp-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'When', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Source', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></th>
									<th scope="col"><?php esc_html_e( 'HTTP', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Result', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $history as $entry ) : ?>
									<tr>
										<td title="<?php echo esc_attr( date_i18n( 'Y-m-d H:i:s', (int) $entry['timestamp'] ) ); ?>"><?php echo esc_html( date_i18n( 'j M H:i', (int) $entry['timestamp'] ) ); ?></td>
										<td><?php echo esc_html( $entry['reason'] ); ?></td>
										<td><span class="rlcp-code"><?php echo esc_html( (string) $entry['http_code'] ); ?></span></td>
										<td>
											<span class="rlcp-table__result--<?php echo $entry['success'] ? 'ok' : 'bad'; ?>"><?php echo $entry['success'] ? esc_html__( 'OK', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : esc_html__( 'Failed', 'rl-cache-performance-for-cpanel-with-nginx-caching' ); ?></span>
											— <?php echo esc_html( $entry['message'] ); ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</section>
			<?php
			/**
			 * Fires after the purge history on the Activity tab.
			 *
			 * @since 1.1.0
			 */
			do_action( 'rlcp_activity_after_history' );
		}

		// ------------------------------------------------------------------
		// Actions
		// ------------------------------------------------------------------

		/**
		 * Handle the manual clear and connection test forms.
		 *
		 * Runs before output so the result can be flashed and the page
		 * redirected to, which keeps refreshes from re-submitting.
		 *
		 * @return void
		 */
		public function maybe_handle_form_post() {
			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			if ( self::PAGE_SLUG !== $page ) {
				return;
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			if ( isset( $_POST['rlcp_manual_clear'] ) ) {
				check_admin_referer( 'rlcp_manual', 'rlcp_manual_nonce' );

				$result = $this->purger->purge_now( 'manual' );

				$this->flash(
					! empty( $result['ok'] ) ? 'success' : 'error',
					$result['message'],
					array(
						__( 'HTTP code', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => (string) $result['http_code'],
						__( 'Error class', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $result['error_class'],
						__( 'Duration', 'rl-cache-performance-for-cpanel-with-nginx-caching' )    => (int) $result['duration_ms'] . ' ms',
					)
				);

				$this->redirect_back();
			}

			if ( isset( $_POST['rlcp_state'] ) ) {
				check_admin_referer( self::ACTION_STATE, 'rlcp_state_nonce' );

				$enable = 'enable' === sanitize_key( wp_unslash( $_POST['rlcp_state'] ) );
				$result = $this->purger->set_cache_state( $enable, 'admin' );

				$this->flash(
					! empty( $result['ok'] ) ? 'success' : 'error',
					$result['message'],
					array(
						__( 'HTTP code', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => (string) $result['http_code'],
						__( 'Error class', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $result['error_class'],
					)
				);

				$this->redirect_back();
			}

			if ( isset( $_POST['rlcp_test_connection'] ) ) {
				check_admin_referer( self::ACTION_TEST, 'rlcp_test_nonce' );

				$check = $this->client->test_connection();
				$this->status->record_test( $check );

				$this->flash(
					! empty( $check['ok'] ) ? 'success' : 'error',
					$check['message'],
					array(
						__( 'Endpoint', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => (string) $check['url'],
						__( 'HTTP code', 'rl-cache-performance-for-cpanel-with-nginx-caching' )  => (string) $check['http_code'],
						__( 'Auth', 'rl-cache-performance-for-cpanel-with-nginx-caching' )       => $check['auth_ok'] ? __( 'accepted', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'rejected', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Module', 'rl-cache-performance-for-cpanel-with-nginx-caching' )     => $check['module_present'] ? __( 'available', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'missing', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						__( 'Duration', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => (int) $check['duration_ms'] . ' ms',
						__( 'Response', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => (string) $check['detail'],
					)
				);

				$this->redirect_back();
			}
		}

		/**
		 * Admin bar menu with status, page cache, clear cache and settings links.
		 *
		 * @param WP_Admin_Bar $admin_bar Admin bar instance.
		 * @return void
		 */
		public function add_admin_bar_node( $admin_bar ) {
			if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$parent_id = self::PAGE_SLUG;

			$admin_bar->add_node(
				array(
					'id'    => $parent_id,
					'title' => $this->admin_bar_icon() . '<span class="ab-label">' . esc_html__( 'RL Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) . '</span>',
					'href'  => admin_url( 'admin.php?page=' . self::PAGE_SLUG ),
					'meta'  => array( 'title' => esc_html__( 'RL Cache Performance', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
				)
			);

			$admin_bar->add_node(
				array(
					'id'     => $parent_id . '-status',
					'parent' => $parent_id,
					'title'  => esc_html__( 'Status', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'href'   => admin_url( 'admin.php?page=' . self::PAGE_SLUG ),
				)
			);

			$admin_bar->add_node(
				array(
					'id'     => $parent_id . '-page-cache',
					'parent' => $parent_id,
					'title'  => esc_html__( 'Page Cache', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'href'   => admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#rlcp-tab-page_cache' ),
				)
			);

			$clear_label = $this->clear_cache_menu_label();

			if ( '' !== $clear_label ) {
				$admin_bar->add_node(
					array(
						'id'     => $parent_id . '-purge',
						'parent' => $parent_id,
						'title'  => esc_html( $clear_label ),
						'href'   => $this->get_purge_url(),
						'meta'   => array( 'title' => esc_html__( 'Clear the available page cache now', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ),
					)
				);
			}

			$admin_bar->add_node(
				array(
					'id'     => $parent_id . '-settings',
					'parent' => $parent_id,
					'title'  => esc_html__( 'Settings', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'href'   => admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#rlcp-tab-connection' ),
				)
			);
		}

		/**
		 * Handle the nonce-protected admin bar / action URL purge.
		 *
		 * @return void
		 */
		public function handle_admin_bar_purge() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to purge the cache.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			check_admin_referer( self::ACTION_PURGE );

			$result = $this->purger->purge_now( 'admin_bar' );

			$this->flash(
				! empty( $result['ok'] ) ? 'success' : 'error',
				$result['message'],
				array(
					__( 'HTTP code', 'rl-cache-performance-for-cpanel-with-nginx-caching' )   => (string) $result['http_code'],
					__( 'Error class', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $result['error_class'],
					__( 'Duration', 'rl-cache-performance-for-cpanel-with-nginx-caching' )    => (int) $result['duration_ms'] . ' ms',
				)
			);

			$redirect = wp_get_referer();

			if ( ! $redirect ) {
				$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
			}

			wp_safe_redirect( $redirect );
			exit;
		}

		/**
		 * Stream a non-sensitive JSON export of the plugin settings.
		 *
		 * @return void
		 */
		public function handle_export_settings() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to export these settings.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), '', array( 'response' => 403 ) );
			}

			check_admin_referer( self::ACTION_EXPORT, 'rlcp_export_nonce' );

			$transfer = new RLCP_Transfer( $this->settings );
			$json     = $transfer->encode_export();

			if ( ! is_string( $json ) || '' === $json ) {
				wp_die( esc_html__( 'The settings could not be exported.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), '', array( 'response' => 500 ) );
			}

			$filename = 'rl-cache-performance-settings-' . gmdate( 'Ymd-His' ) . '.json';

			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'X-Content-Type-Options: nosniff' );
			echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file download.
			exit;
		}

		/**
		 * Validate and import an uploaded JSON settings file.
		 *
		 * Existing credentials are never changed by an import.
		 *
		 * @return void
		 */
		public function handle_import_settings() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to import settings.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), '', array( 'response' => 403 ) );
			}

			check_admin_referer( self::ACTION_IMPORT, 'rlcp_import_nonce' );

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload fields are validated below.
			$file       = isset( $_FILES['rlcp_import_file'] ) && is_array( $_FILES['rlcp_import_file'] ) ? $_FILES['rlcp_import_file'] : null;
			$error_code = is_array( $file ) && isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

			if ( UPLOAD_ERR_NO_FILE === $error_code ) {
				$this->flash( 'error', __( 'Please choose a JSON settings file to import.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				$this->redirect_back();
			}

			if ( UPLOAD_ERR_OK !== $error_code ) {
				$this->flash( 'error', __( 'The uploaded settings file could not be read.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				$this->redirect_back();
			}

			$tmp_name = isset( $file['tmp_name'] ) ? sanitize_text_field( wp_unslash( (string) $file['tmp_name'] ) ) : '';
			$size     = isset( $file['size'] ) ? (int) $file['size'] : 0;

			if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) || ! is_readable( $tmp_name ) ) {
				$this->flash( 'error', __( 'The uploaded settings file could not be read.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				$this->redirect_back();
			}

			if ( $size > RLCP_Transfer::MAX_IMPORT_BYTES ) {
				$this->flash(
					'error',
					sprintf(
						/* translators: %s: maximum file size, for example 256 KB. */
						__( 'The uploaded settings file is too large. Maximum size: %s.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						size_format( RLCP_Transfer::MAX_IMPORT_BYTES )
					)
				);
				$this->redirect_back();
			}

			$raw = file_get_contents( $tmp_name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the validated PHP upload temporary file.

			if ( false === $raw ) {
				$this->flash( 'error', __( 'The uploaded settings file could not be read.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
				$this->redirect_back();
			}

			$transfer = new RLCP_Transfer( $this->settings );
			$result   = $transfer->import_json( $raw );

			if ( is_wp_error( $result ) ) {
				$this->flash( 'error', $result->get_error_message() );
				$this->redirect_back();
			}

			$details  = array();
			$warnings = isset( $result['warnings'] ) && is_array( $result['warnings'] ) ? $result['warnings'] : array();

			foreach ( $warnings as $index => $warning ) {
				$details[ sprintf( /* translators: %d: warning number. */ __( 'Warning %d', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), (int) $index + 1 ) ] = (string) $warning;
			}

			if ( ! empty( $result['credentials_ignored'] ) ) {
				$details[ __( 'Credentials', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) ] = __( 'Credential fields in the file were ignored; your existing stored credential was kept.', 'rl-cache-performance-for-cpanel-with-nginx-caching' );
			}

			if ( ! empty( $details ) ) {
				$this->flash( 'warning', __( 'Settings imported. Review the notes below; existing credentials were kept unchanged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ), $details );
			} else {
				$this->flash( 'success', __( 'Settings imported successfully. Existing credentials were kept unchanged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$this->redirect_back();
		}

		/**
		 * Re-verify the connection when connection settings change.
		 *
		 * @param mixed $old_value Previous option value.
		 * @param mixed $value     New option value.
		 * @return void
		 */
		public function on_option_updated( $old_value, $value ) {
			$this->maybe_auto_verify( is_array( $old_value ) ? $old_value : array(), is_array( $value ) ? $value : array() );
		}

		/**
		 * Re-verify the connection on first save.
		 *
		 * @param string $option Option name.
		 * @param mixed  $value  New value.
		 * @return void
		 */
		public function on_option_added( $option = '', $value = array() ) {
			$this->maybe_auto_verify( array(), is_array( $value ) ? $value : array() );
		}

		/**
		 * Run the connection test automatically when the credentials changed.
		 *
		 * Saves that only touch triggers or the queue delay do not trigger a
		 * network call, so saving settings stays fast.
		 *
		 * @param array $old_value Previous settings.
		 * @param array $new_value New settings.
		 * @return void
		 */
		private function maybe_auto_verify( array $old_value, array $new_value ) {
			// Only the settings form should cause a network call. This keeps the
			// automatic secret migration and programmatic saves side-effect free.
			if ( ! isset( $GLOBALS['pagenow'] ) || 'options.php' !== $GLOBALS['pagenow'] ) {
				return;
			}

			$watched = array( 'rlcp_cpanel_url', 'rlcp_cpanel_username', 'rlcp_cpanel_password', 'rlcp_cpanel_auth_method', 'rlcp_cpanel_verify_ssl' );
			$changed = false;

			foreach ( $watched as $key ) {
				if ( ( isset( $old_value[ $key ] ) ? $old_value[ $key ] : null ) !== ( isset( $new_value[ $key ] ) ? $new_value[ $key ] : null ) ) {
					$changed = true;
					break;
				}
			}

			if ( ! $changed ) {
				return;
			}

			$this->settings->reset();

			if ( ! $this->settings->is_configured() ) {
				return;
			}

			$check = $this->client->test_connection();
			$this->status->record_test( $check );

			if ( empty( $check['ok'] ) ) {
				$this->flash(
					'error',
					sprintf(
						/* translators: %s: connection check error message. */
						__( 'Settings saved, but the connection check failed: %s', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						$check['message']
					),
					array(
						__( 'Endpoint', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) => (string) $check['url'],
						__( 'HTTP', 'rl-cache-performance-for-cpanel-with-nginx-caching' )     => (string) (int) $check['http_code'],
					)
				);
			}
		}

		/**
		 * Nonce protected admin-post URL for a manual purge.
		 *
		 * @return string
		 */
		public function get_purge_url() {
			return wp_nonce_url(
				admin_url( 'admin-post.php?action=' . self::ACTION_PURGE ),
				self::ACTION_PURGE
			);
		}

		// ------------------------------------------------------------------
		// Flash messages
		// ------------------------------------------------------------------

		/**
		 * Store a one-shot notice for the current user.
		 *
		 * @param string $type    success|error|warning|info.
		 * @param string $message Main message.
		 * @param array  $details Label => value pairs.
		 * @return void
		 */
		private function flash( $type, $message, array $details = array() ) {
			set_transient(
				self::FLASH_KEY . get_current_user_id(),
				array(
					'type'    => sanitize_key( (string) $type ),
					'message' => (string) $message,
					'details' => $details,
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		/**
		 * Print and clear the stored notice.
		 *
		 * Also understands the legacy `rlcp_purge_result` query arg.
		 *
		 * @return void
		 */
		public function render_flash_notice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$key   = self::FLASH_KEY . get_current_user_id();
			$flash = get_transient( $key );

			if ( is_array( $flash ) ) {
				delete_transient( $key );
			} elseif ( isset( $_GET['rlcp_purge_result'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$succeeded = 'success' === sanitize_key( wp_unslash( $_GET['rlcp_purge_result'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only result flag used to render a notice.
				$flash     = array(
					'type'    => $succeeded ? 'success' : 'error',
					'message' => $succeeded ? __( 'NGINX cache purged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) : __( 'NGINX purge failed.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'details' => array(),
				);
			} else {
				return;
			}

			$classes = array(
				'success' => 'notice notice-success',
				'error'   => 'notice notice-error',
				'warning' => 'notice notice-warning',
				'info'    => 'notice notice-info',
			);
			$class   = isset( $classes[ $flash['type'] ] ) ? $classes[ $flash['type'] ] : $classes['info'];
			?>
			<div class="<?php echo esc_attr( $class ); ?> is-dismissible">
				<p><strong><?php echo esc_html( (string) $flash['message'] ); ?></strong></p>
				<?php if ( ! empty( $flash['details'] ) ) : ?>
					<ul style="margin:0 0 8px 18px;list-style:disc;">
						<?php foreach ( $flash['details'] as $label => $value ) : ?>
							<?php
							if ( '' === (string) $value ) {
								continue; }
							?>
							<li><?php echo esc_html( $label . ': ' . $value ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
			<?php
		}

		/**
		 * Redirect back to the settings page.
		 *
		 * @return void
		 */
		private function redirect_back() {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
			exit;
		}
	}
}
