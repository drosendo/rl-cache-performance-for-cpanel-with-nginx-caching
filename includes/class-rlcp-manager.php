<?php

/**
 * RL Cache Performance Manager — bootstrap facade.
 *
 * The implementation lives in includes/cache/: settings, status store, API
 * client, purger (queue + locking), trigger registry, admin UI, and WP-CLI
 * commands.
 *
 * @package RLCP
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
if ( !class_exists( 'RLCP_Manager' ) ) {
    /**
     * Wires the plugin components together.
     */
    final class RLCP_Manager {
        /**
         * Whether the plugin has booted.
         *
         * @var bool
         */
        private static $booted = false;

        /**
         * Settings store.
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
         * Disk cache engine.
         *
         * @var RLCP_Disk_Cache
         */
        private $disk_cache;

        /**
         * The cPanel API client.
         *
         * @var RLCP_Client
         */
        private $client;

        /**
         * Purge queue runner.
         *
         * @var RLCP_Purger
         */
        private $purger;

        /**
         * Trigger registry.
         *
         * @var RLCP_Triggers
         */
        private $triggers;

        /**
         * Admin screen controller.
         *
         * @var RLCP_Admin
         */
        private $admin;

        /**
         * Front-end cache header policy.
         *
         * @var RLCP_Headers
         */
        private $headers;

        /**
         * Front-end script defer and delay handler.
         *
         * @var RLCP_Scripts
         */
        private $scripts;

        /**
         * Front-end async CSS handler.
         *
         * @var RLCP_Styles
         */
        private $styles;

        /**
         * Load dependencies and initialise the plugin components.
         */
        public function __construct() {
            if ( self::$booted ) {
                return;
            }
            self::$booted = true;
            $this->load_dependencies();
            $migrator = new RLCP_Migrator();
            if ( rlcp_is_legacy_plugin_active() ) {
                // The old plugin owns the purge hooks and cron while it is active.
                // Keep settings in sync but do not register a second set of hooks.
                add_action( 'admin_init', array($migrator, 'maybe_migrate'), 0 );
                return;
            }
            $migrator->maybe_migrate();
            $this->settings = new RLCP_Settings();
            $this->status = new RLCP_Status();
            $this->disk_cache = new RLCP_Disk_Cache($this->settings, $this->status);
            $this->client = new RLCP_Client($this->settings);
            $this->purger = new RLCP_Purger(
                $this->settings,
                $this->client,
                $this->status,
                $this->disk_cache
            );
            $this->triggers = new RLCP_Triggers($this->purger, $this->settings);
            $this->admin = new RLCP_Admin(
                $this->settings,
                $this->purger,
                $this->client,
                $this->status,
                $this->disk_cache
            );
            $this->headers = new RLCP_Headers($this->settings);
            $this->scripts = new RLCP_Scripts($this->settings);
            $this->styles = new RLCP_Styles($this->settings);
            add_action(
                RLCP_Purger::CRON_HOOK,
                array($this->purger, 'run'),
                10,
                2
            );
            // Upgrade a legacy plain-text secret to a ciphertext once a key exists.
            add_action( 'admin_init', array($this->settings, 'maybe_migrate_stored_secret'), 20 );
            // Trigger labels are translated: register after the init textdomain load.
            add_action( 'init', array($this->triggers, 'register'), 2 );
            $this->headers->register();
            $this->scripts->register();
            $this->styles->register();
            $this->disk_cache->register();
            RLCP_Premium_Guard::register();
            RLCP_Premium_Guard::maybe_revert( $this->settings );
            RLCP_CLI::register(
                $this->settings,
                $this->purger,
                $this->client,
                $this->status
            );
            RLCP_Disk_Cache_CLI::register( $this->disk_cache );
        }

        /**
         * Load the module files.
         *
         * @return void
         */
        private function load_dependencies() {
            $path = __DIR__ . '/cache/';
            require_once $path . 'class-rlcp-crypto.php';
            require_once $path . 'class-rlcp-status.php';
            require_once $path . 'class-rlcp-triggers.php';
            require_once $path . 'class-rlcp-headers.php';
            require_once $path . 'class-rlcp-scripts.php';
            require_once $path . 'class-rlcp-styles.php';
            require_once $path . 'class-rlcp-settings.php';
            require_once $path . 'class-rlcp-cache-mode.php';
            require_once $path . 'class-rlcp-disk-cache.php';
            require_once $path . 'class-rlcp-premium-guard.php';
            require_once $path . 'class-rlcp-transfer.php';
            require_once $path . 'class-rlcp-migrator.php';
            require_once $path . 'class-rlcp-client.php';
            require_once $path . 'class-rlcp-purger.php';
            require_once $path . 'class-rlcp-license.php';
            require_once $path . 'class-rlcp-admin.php';
            require_once $path . 'class-rlcp-cli.php';
            require_once $path . 'class-rlcp-disk-cache-cli.php';
        }

        /**
         * Purge now.
         *
         * @param bool   $manual   Unused, retained for signature compatibility.
         * @param string $reason   Reason slug.
         * @param array  $contexts Unused, retained for signature compatibility.
         * @return bool Whether the purge succeeded.
         */
        public function clear_cache( $manual = false, $reason = 'manual', $contexts = array() ) {
            // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Parameters are kept for signature compatibility.
            $result = $this->purger->purge_now( $reason );
            return !empty( $result['ok'] );
        }

        /**
         * Sanitise settings.
         *
         * @param mixed $input Raw input.
         * @return array
         */
        public function sanitize( $input ) {
            return $this->settings->sanitize( $input );
        }

        /**
         * Remove scheduled purges and transient state.
         *
         * @return void
         */
        public function unschedule() {
            $this->purger->unschedule();
        }

    }

}