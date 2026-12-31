<?php
/**
 * Purge queue, locking, and execution for the cPanel NGINX cache manager.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Purger' ) ) {

	/**
	 * Queues, locks and executes cPanel NGINX cache purges.
	 */
	final class RLCP_Purger {

		const CRON_HOOK = 'rlcp_background_purge';
		const LOCK_KEY  = 'rlcp_purge_lock';
		const QUEUE_KEY = 'rlcp_pending_contexts';
		const QUEUE_TTL = 900;
		const QUEUE_MAX = 25;
		const LOCK_TTL  = 180;

		/**
		 * Settings store.
		 *
		 * @var RLCP_Settings
		 */
		private $settings;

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
		 * Initialise the purger.
		 *
		 * @param RLCP_Settings        $settings   Settings store.
		 * @param RLCP_Client          $client     cPanel API client.
		 * @param RLCP_Status          $status     Status store.
		 * @param RLCP_Disk_Cache|null $disk_cache Disk cache engine.
		 */
		public function __construct(
			RLCP_Settings $settings,
			RLCP_Client $client,
			RLCP_Status $status,
			$disk_cache = null
		) {
			$this->settings   = $settings;
			$this->client     = $client;
			$this->status     = $status;
			$this->disk_cache = $disk_cache instanceof RLCP_Disk_Cache ? $disk_cache : null;
		}

		// ------------------------------------------------------------------
		// Queueing
		// ------------------------------------------------------------------

		/**
		 * Queue a purge for the next scheduled run.
		 *
		 * @param string $trigger_key Enabled trigger key.
		 * @param string $reason      Reason slug.
		 * @param array  $context     Context payload.
		 * @return bool Whether the event was queued.
		 */
		public function queue( $trigger_key, $reason, array $context = array() ) {
			if ( ! $this->settings->is_auto_clear_enabled() ) {
				return false;
			}

			$mode      = RLCP_Cache_Mode::detect( $this->settings, $this->status );
			$disk_mode = RLCP_Cache_Mode::MODE_DISK === $mode['mode'];

			if ( $disk_mode ) {
				if ( ! $this->disk_cache || ! $this->disk_cache->is_active() ) {
					return false;
				}
			} elseif ( ! $this->settings->is_configured() ) {
				$this->report_missing_credentials( $trigger_key );

				return false;
			}

			$this->append(
				array(
					'trigger'     => sanitize_key( (string) $trigger_key ),
					'reason'      => sanitize_key( (string) $reason ),
					'timestamp'   => time(),
					'user_id'     => (int) get_current_user_id(),
					'user_login'  => $this->current_user_login(),
					'request_uri' => isset( $_SERVER['REQUEST_URI'] )
						? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
						: '',
					'context'     => $context,
				)
			);

			$this->schedule();

			return true;
		}

		/**
		 * Add an entry to the pending queue.
		 *
		 * @param array $entry Queue entry.
		 * @return void
		 */
		private function append( array $entry ) {
			$queue   = $this->pending();
			$queue[] = $entry;

			if ( count( $queue ) > self::QUEUE_MAX ) {
				$queue = array_slice( $queue, -self::QUEUE_MAX );
			}

			set_transient( self::QUEUE_KEY, $queue, self::QUEUE_TTL );
		}

		/**
		 * Pending queue entries.
		 *
		 * @return array
		 */
		public function pending() {
			$queue = get_transient( self::QUEUE_KEY );

			return is_array( $queue ) ? $queue : array();
		}

		/**
		 * Number of queued purge events.
		 *
		 * @return int
		 */
		public function pending_count() {
			return count( $this->pending() );
		}

		/**
		 * Schedule the background run if one is not already pending.
		 *
		 * @return void
		 */
		private function schedule() {
			if ( $this->has_pending_event() ) {
				return;
			}

			$scheduled_at = time() + $this->rlcp_queue_delay();
			wp_schedule_single_event( $scheduled_at, self::CRON_HOOK );

			$spawn = (bool) apply_filters( 'rlcp_spawn_cron', true );

			if ( $spawn && function_exists( 'spawn_cron' ) ) {
				spawn_cron( $scheduled_at );
			}
		}

		/**
		 * Whether a purge event is already scheduled, whatever its arguments.
		 *
		 * Events scheduled by earlier versions carried the reason as an argument,
		 * so wp_next_scheduled() with the default empty arguments would miss them.
		 *
		 * @return bool
		 */
		private function has_pending_event() {
			$crons = _get_cron_array();

			if ( ! is_array( $crons ) ) {
				return false;
			}

			foreach ( $crons as $hooks ) {
				if ( ! empty( $hooks[ self::CRON_HOOK ] ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Configured queue delay in seconds.
		 *
		 * @return int
		 */
		private function rlcp_queue_delay() {
			$delay = absint( $this->settings->get( 'rlcp_queue_delay', 15 ) );

			return max( 5, min( 300, $delay ) );
		}

		/**
		 * Record a status when a scheduled purge cannot run for lack of credentials.
		 *
		 * Throttled so a busy site does not fill the history.
		 *
		 * @param string $trigger_key Trigger key.
		 * @return void
		 */
		private function report_missing_credentials( $trigger_key ) {
			if ( get_transient( 'rlcp_missing_creds_notice' ) ) {
				return;
			}

			set_transient( 'rlcp_missing_creds_notice', 1, 5 * MINUTE_IN_SECONDS );

			$this->status->record(
				array(
					'success'         => false,
					'reason'          => 'skipped_config',
					'trigger'         => $trigger_key,
					'error_class'     => 'config',
					'message'         => __( 'Automatic purge is enabled, but the cPanel credentials are incomplete. Nothing was purged.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'context_summary' => 'reason=skipped_config | trigger=' . sanitize_key( (string) $trigger_key ),
				)
			);

			rlcp_log( 'RL Cache Performance skipped: missing credentials | trigger=' . sanitize_key( (string) $trigger_key ) );
		}

		// ------------------------------------------------------------------
		// Execution
		// ------------------------------------------------------------------

		/**
		 * Enable or disable the account's NGINX cache.
		 *
		 * Uses the only two state-changing endpoints cPanel exposes. There is no
		 * status endpoint, so the applied state is recorded locally.
		 *
		 * @param bool   $enable Whether to enable caching.
		 * @param string $source Where the request came from (admin, wp_cli).
		 * @return array Client result.
		 */
		public function set_cache_state( $enable, $source = 'admin' ) {
			$function = $enable ? 'enable_cache' : 'disable_cache';
			$owner    = $this->acquire_lock( $function, 2 );

			if ( false === $owner ) {
				return $this->lock_busy_result();
			}

			try {
				$result = $this->run_action( $function, $function );

				if ( ! empty( $result['ok'] ) ) {
					$this->status->record_cache_state( (bool) $enable, sanitize_key( (string) $source ) );
				}

				return $result;
			} finally {
				$this->release_lock( $owner );
			}
		}

		/**
		 * Reset the account's NGINX caching configuration.
		 *
		 * @return array Client result.
		 */
		public function reset_cache_config() {
			$owner = $this->acquire_lock( 'reset_cache_config', 2 );

			if ( false === $owner ) {
				return $this->lock_busy_result();
			}

			try {
				return $this->run_action( 'reset_cache_config', 'reset_config' );
			} finally {
				$this->release_lock( $owner );
			}
		}

		/**
		 * Result returned when another cache operation holds the lock.
		 *
		 * @return array Client result.
		 */
		private function lock_busy_result() {
			return array(
				'ok'          => false,
				'error_class' => 'lock_busy',
				'http_code'   => 0,
				'message'     => __( 'Another cache operation is running. Try again in a few seconds.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
				'body'        => '',
				'duration_ms' => 0,
			);
		}

		/**
		 * Execute a state-changing UAPI call and record the outcome.
		 *
		 * @param string $uapi_function UAPI function.
		 * @param string $reason        Reason slug.
		 * @return array Client result.
		 */
		private function run_action( $uapi_function, $reason ) {
			$context_summary = $this->build_context_summary( $reason, array() );

			if ( ! $this->environment_allows_purge() ) {
				$result = array(
					'ok'          => false,
					'error_class' => 'environment_blocked',
					'http_code'   => 0,
					'message'     => __( 'Refused to change caching: this is not the production environment.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'body'        => '',
					'duration_ms' => 0,
				);

				$this->status->record(
					array(
						'success'         => false,
						'reason'          => $reason,
						'error_class'     => $result['error_class'],
						'message'         => $result['message'],
						'context_summary' => $context_summary,
					)
				);

				return $result;
			}

			$result = $this->client->call( $uapi_function );

			$this->status->record(
				array(
					'success'         => ! empty( $result['ok'] ),
					'reason'          => $reason,
					'message'         => $result['message'],
					'http_code'       => $result['http_code'],
					'response_body'   => $result['body'],
					'context_summary' => $context_summary,
					'error_class'     => $result['error_class'],
					'duration_ms'     => $result['duration_ms'],
				)
			);

			if ( empty( $result['ok'] ) ) {
				rlcp_log(
					sprintf(
						'RL Cache Performance %s failed [%s]: %s',
						$uapi_function,
						$result['error_class'],
						$result['message']
					)
				);
			}

			return $result;
		}

		/**
		 * Run a purge immediately.
		 *
		 * @param string $reason Reason slug.
		 * @return array Client result.
		 */
		public function purge_now( $reason = 'manual' ) {
			$owner = $this->acquire_lock( $reason, 2 );

			if ( false === $owner ) {
				$result = array(
					'ok'          => false,
					'error_class' => 'lock_busy',
					'http_code'   => 0,
					'message'     => __( 'A purge is already running. Try again in a few seconds.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'body'        => '',
					'duration_ms' => 0,
				);

				$this->status->record(
					array(
						'success'         => false,
						'reason'          => $reason,
						'error_class'     => 'lock_busy',
						'message'         => $result['message'],
						'context_summary' => $this->build_context_summary( $reason, array() ),
					)
				);

				return $result;
			}

			try {
				return $this->purge( $reason, array() );
			} finally {
				$this->release_lock( $owner );
			}
		}

		/**
		 * Cron callback.
		 *
		 * @param string $reason         Reason slug.
		 * @param array  $queued_context Fallback context.
		 * @return bool Whether the purge succeeded.
		 */
		public function run( $reason = 'scheduled', $queued_context = array() ) {
			$owner = $this->acquire_lock( $reason );

			if ( false === $owner ) {
				$this->status->record(
					array(
						'success'         => false,
						'reason'          => 'skipped_lock',
						'error_class'     => 'lock_busy',
						'message'         => __( 'Another purge was still running, so this scheduled run was skipped.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						'context_summary' => $this->build_context_summary( 'skipped_lock', array() ),
					)
				);

				return false;
			}

			try {
				$contexts = $this->consume_queue();

				if ( empty( $contexts ) && ! empty( $queued_context ) && is_array( $queued_context ) ) {
					$contexts = array( $queued_context );
				}

				if ( ! empty( $contexts ) ) {
					$latest = end( $contexts );

					if ( ! empty( $latest['reason'] ) ) {
						$reason = sanitize_key( (string) $latest['reason'] );
					}
				}

				$result = $this->purge( $reason, $contexts );

				return ! empty( $result['ok'] );
			} finally {
				$this->release_lock( $owner );
			}
		}

		/**
		 * Execute the purge and store the outcome.
		 *
		 * @param string $reason   Reason slug.
		 * @param array  $contexts Batched contexts.
		 * @return array Client result.
		 */
		private function purge( $reason, array $contexts ) {
			$context_summary = $this->build_context_summary( $reason, $contexts );
			$mode            = RLCP_Cache_Mode::detect( $this->settings, $this->status );

			if ( RLCP_Cache_Mode::MODE_DISK === $mode['mode'] && $this->disk_cache && $this->disk_cache->is_active() ) {
				$result = $this->disk_cache->purge_for_contexts( $reason, $contexts );

				$this->status->record(
					array(
						'success'         => ! empty( $result['ok'] ),
						'reason'          => $reason,
						'message'         => $result['message'],
						'http_code'       => isset( $result['http_code'] ) ? (int) $result['http_code'] : 0,
						'response_body'   => '',
						'context_summary' => $context_summary,
						'error_class'     => isset( $result['error_class'] ) ? $result['error_class'] : '',
						'trigger'         => $this->last_trigger( $contexts ),
						'duration_ms'     => isset( $result['duration_ms'] ) ? (int) $result['duration_ms'] : 0,
					)
				);

				/**
				 * Fires after a purge attempt.
				 *
				 * @param string $reason   Purge reason slug.
				 * @param array  $contexts Batched purge contexts.
				 * @param array  $result   Client result.
				 */
				do_action( 'rlcp_after_purge', $reason, $contexts, $result );

				return $result;
			}

			if ( ! $this->environment_allows_purge() ) {
				$result = array(
					'ok'          => false,
					'error_class' => 'environment_blocked',
					'http_code'   => 0,
					'message'     => __( 'Refused to purge: this is not the production environment.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
					'body'        => '',
					'duration_ms' => 0,
				);

				$this->status->record(
					array(
						'success'         => false,
						'reason'          => $reason,
						'error_class'     => $result['error_class'],
						'message'         => $result['message'],
						'context_summary' => $context_summary,
					)
				);

				return $result;
			}

			$result = $this->client->clear_cache();

			$this->status->record(
				array(
					'success'         => ! empty( $result['ok'] ),
					'reason'          => $reason,
					'message'         => $result['message'],
					'http_code'       => $result['http_code'],
					'response_body'   => $result['body'],
					'context_summary' => $context_summary,
					'error_class'     => $result['error_class'],
					'trigger'         => $this->last_trigger( $contexts ),
					'duration_ms'     => $result['duration_ms'],
				)
			);

			if ( empty( $result['ok'] ) ) {
				rlcp_log(
					sprintf(
						'RL Cache Performance Failed [%s]: %s | %s',
						$result['error_class'],
						$result['message'],
						$context_summary
					)
				);
			} else {
				rlcp_log( 'RL Cache Performance Cleared | ' . $context_summary );
			}

			/**
			 * Fires after a purge attempt.
			 *
			 * @param string $reason   Purge reason slug.
			 * @param array  $contexts Batched purge contexts.
			 * @param array  $result   Client result.
			 */
			do_action( 'rlcp_after_purge', $reason, $contexts, $result );

			return $result;
		}

		/**
		 * Whether purging is permitted in this environment.
		 *
		 * Staging shares the cPanel account (and therefore the NGINX cache) with
		 * production, so a purge from staging flushes live pages.
		 *
		 * @return bool
		 */
		private function environment_allows_purge() {
			if ( function_exists( 'rlcp_is_production_environment' ) && rlcp_is_production_environment() ) {
				return true;
			}

			$allowed = (bool) apply_filters( 'rlcp_allow_non_production', false );

			return $allowed;
		}

		/**
		 * Remove and return queued contexts.
		 *
		 * @return array
		 */
		private function consume_queue() {
			$queue = $this->pending();
			delete_transient( self::QUEUE_KEY );

			return $queue;
		}

		/**
		 * Trigger key of the most recent queued context.
		 *
		 * @param array $contexts Contexts.
		 * @return string
		 */
		private function last_trigger( array $contexts ) {
			if ( empty( $contexts ) ) {
				return '';
			}

			$last = end( $contexts );

			return ! empty( $last['trigger'] ) ? sanitize_key( (string) $last['trigger'] ) : '';
		}

		/**
		 * Human readable one line context summary.
		 *
		 * @param string $reason   Reason slug.
		 * @param array  $contexts Contexts.
		 * @return string
		 */
		public function build_context_summary( $reason, $contexts ) {
			$parts   = array();
			$parts[] = 'reason=' . sanitize_key( (string) $reason );

			if ( is_array( $contexts ) && ! empty( $contexts ) ) {
				$last = end( $contexts );

				if ( ! empty( $last['trigger'] ) ) {
					$parts[] = 'trigger=' . sanitize_key( (string) $last['trigger'] );
				}
				if ( isset( $last['user_id'] ) ) {
					$parts[] = 'user_id=' . (int) $last['user_id'];
				}
				if ( ! empty( $last['user_login'] ) ) {
					$parts[] = 'user=' . sanitize_user( (string) $last['user_login'], true );
				}
				if ( ! empty( $last['context']['post']['id'] ) ) {
					$parts[] = 'post_id=' . (int) $last['context']['post']['id'];
				}
				if ( ! empty( $last['context']['post']['type'] ) ) {
					$parts[] = 'post_type=' . sanitize_key( (string) $last['context']['post']['type'] );
				}
				if ( ! empty( $last['context']['option_name'] ) ) {
					$parts[] = 'option=' . sanitize_key( (string) $last['context']['option_name'] );
				}
				if ( ! empty( $last['request_uri'] ) ) {
					$parts[] = 'uri=' . sanitize_text_field( (string) $last['request_uri'] );
				}

				$parts[] = 'batched_events=' . count( $contexts );
			} else {
				$parts[] = 'batched_events=0';
			}

			return implode( ' | ', $parts );
		}

		// ------------------------------------------------------------------
		// Locking and lifecycle
		// ------------------------------------------------------------------

		/**
		 * Acquire the purge lock.
		 *
		 * @param string $reason Reason slug.
		 * @param int    $retries Number of extra attempts, 400 ms apart.
		 * @return string|false Owner token, or false when busy.
		 */
		private function acquire_lock( $reason, $retries = 0 ) {
			$owner = wp_generate_password( 16, false, false );

			for ( $attempt = 0; $attempt <= $retries; $attempt++ ) {
				if ( ! get_transient( self::LOCK_KEY ) ) {
					set_transient(
						self::LOCK_KEY,
						array(
							'owner'  => $owner,
							'reason' => sanitize_key( (string) $reason ),
							'since'  => time(),
						),
						self::LOCK_TTL
					);

					return $owner;
				}

				if ( $attempt < $retries ) {
					usleep( 400000 );
				}
			}

			return false;
		}

		/**
		 * Release the purge lock if this request still owns it.
		 *
		 * @param string $owner Owner token.
		 * @return void
		 */
		private function release_lock( $owner ) {
			$lock = get_transient( self::LOCK_KEY );

			if ( is_array( $lock ) && isset( $lock['owner'] ) && $lock['owner'] === $owner ) {
				delete_transient( self::LOCK_KEY );
			}
		}

		/**
		 * Remove scheduled events and transient state.
		 *
		 * @return void
		 */
		public function unschedule() {
			$crons = _get_cron_array();

			if ( is_array( $crons ) ) {
				foreach ( $crons as $timestamp => $hooks ) {
					if ( empty( $hooks[ self::CRON_HOOK ] ) ) {
						continue;
					}

					foreach ( $hooks[ self::CRON_HOOK ] as $event ) {
						$args = ( isset( $event['args'] ) && is_array( $event['args'] ) ) ? $event['args'] : array();
						wp_unschedule_event( (int) $timestamp, self::CRON_HOOK, $args );
					}
				}
			}

			delete_transient( self::QUEUE_KEY );
			delete_transient( self::LOCK_KEY );
		}

		/**
		 * Display name of the current user.
		 *
		 * @return string
		 */
		private function current_user_login() {
			$user = wp_get_current_user();

			if ( $user && ! empty( $user->user_login ) ) {
				return sanitize_user( $user->user_login, true );
			}

			return 'guest';
		}
	}
}
