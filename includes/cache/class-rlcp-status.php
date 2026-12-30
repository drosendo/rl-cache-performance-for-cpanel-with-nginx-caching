<?php
/**
 * Purge result storage for the cPanel NGINX cache manager.
 *
 * Keeps the legacy single-status option (read by the settings page and any
 * external tooling) and adds a short rolling history for diagnostics.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Status' ) ) {

	/**
	 * Stores purge results, connection tests and the last applied cache state.
	 */
	final class RLCP_Status {

		const OPTION_NAME    = 'rlcp_last_status';
		const HISTORY_OPTION = 'rlcp_history';
		const TEST_OPTION    = 'rlcp_last_test';
		const STATE_OPTION   = 'rlcp_state';
		const HISTORY_LIMIT  = 10;

		/**
		 * Normalise a result entry.
		 *
		 * @param array $entry Raw entry.
		 * @return array
		 */
		private function normalize( array $entry ) {
			return array(
				'success'         => ! empty( $entry['success'] ),
				'timestamp'       => ! empty( $entry['timestamp'] ) ? (int) $entry['timestamp'] : time(),
				'reason'          => ! empty( $entry['reason'] ) ? sanitize_key( (string) $entry['reason'] ) : 'manual',
				'message'         => isset( $entry['message'] ) ? sanitize_text_field( (string) $entry['message'] ) : '',
				'http_code'       => isset( $entry['http_code'] ) ? (int) $entry['http_code'] : 0,
				'response_body'   => ! empty( $entry['response_body'] ) ? wp_kses_post( wp_trim_words( (string) $entry['response_body'], 60, '...' ) ) : '',
				'context_summary' => ! empty( $entry['context_summary'] ) ? sanitize_text_field( (string) $entry['context_summary'] ) : '',
				'error_class'     => ! empty( $entry['error_class'] ) ? sanitize_key( (string) $entry['error_class'] ) : '',
				'trigger'         => ! empty( $entry['trigger'] ) ? sanitize_key( (string) $entry['trigger'] ) : '',
				'duration_ms'     => isset( $entry['duration_ms'] ) ? (int) $entry['duration_ms'] : 0,
			);
		}

		/**
		 * Record a purge attempt.
		 *
		 * @param array $entry Result entry.
		 * @return array The stored entry.
		 */
		public function record( array $entry ) {
			$entry = $this->normalize( $entry );

			update_option( self::OPTION_NAME, $entry, false );

			$history = $this->history();
			array_unshift( $history, $entry );
			$history = array_slice( $history, 0, self::HISTORY_LIMIT );

			update_option( self::HISTORY_OPTION, $history, false );

			return $entry;
		}

		/**
		 * Last recorded purge attempt.
		 *
		 * @return array
		 */
		public function last() {
			$status = get_option( self::OPTION_NAME, array() );

			return is_array( $status ) ? $status : array();
		}

		/**
		 * Rolling history, newest first.
		 *
		 * @return array
		 */
		public function history() {
			$history = get_option( self::HISTORY_OPTION, array() );

			return is_array( $history ) ? $history : array();
		}

		/**
		 * Store the outcome of the last connection test.
		 *
		 * @param array $check Client test result.
		 * @return array
		 */
		public function record_test( array $check ) {
			$entry = array(
				'ok'             => ! empty( $check['ok'] ),
				'auth_ok'        => ! empty( $check['auth_ok'] ),
				'module_present' => ! empty( $check['module_present'] ),
				'http_code'      => isset( $check['http_code'] ) ? (int) $check['http_code'] : 0,
				'duration_ms'    => isset( $check['duration_ms'] ) ? (int) $check['duration_ms'] : 0,
				'url'            => isset( $check['url'] ) ? esc_url_raw( (string) $check['url'] ) : '',
				'message'        => isset( $check['message'] ) ? sanitize_text_field( (string) $check['message'] ) : '',
				'detail'         => isset( $check['detail'] ) ? wp_kses_post( (string) $check['detail'] ) : '',
				'timestamp'      => time(),
			);

			update_option( self::TEST_OPTION, $entry, false );

			return $entry;
		}

		/**
		 * Last connection test result.
		 *
		 * @return array
		 */
		public function last_test() {
			$test = get_option( self::TEST_OPTION, array() );

			return is_array( $test ) ? $test : array();
		}

		/**
		 * Remember the caching state we last applied.
		 *
		 * The NginxCaching UAPI has no status endpoint, so this is a record of
		 * the last enable/disable action performed from WordPress, not a live
		 * reading of the server.
		 *
		 * @param bool   $enabled Whether caching was enabled or disabled.
		 * @param string $source  Where the change came from.
		 * @return array
		 */
		public function record_cache_state( $enabled, $source = 'admin' ) {
			$state = array(
				'enabled'   => (bool) $enabled,
				'timestamp' => time(),
				'source'    => sanitize_key( (string) $source ),
				'user_id'   => (int) get_current_user_id(),
			);

			update_option( self::STATE_OPTION, $state, false );

			return $state;
		}

		/**
		 * Last applied caching state, or an empty array when unknown.
		 *
		 * @return array { enabled, timestamp, source, user_id }
		 */
		public function cache_state() {
			$state = get_option( self::STATE_OPTION, array() );

			return is_array( $state ) ? $state : array();
		}

		/**
		 * Best-effort read of the local ea-nginx configuration.
		 *
		 * The cPanel NginxCaching UAPI has no read endpoint. The server does keep
		 * an on-disk configuration, so an administrator with filesystem access
		 * can use it to report the state without changing anything:
		 *
		 *   - /etc/nginx/ea-nginx/cache.json (global)
		 *   - /var/cpanel/userdata/<user>/nginx-cache.json (per account)
		 *   - /etc/nginx/ea-nginx/enable.standalone (standalone disables cache)
		 *
		 * @param string $username cPanel account username.
		 * @return array { known: bool, enabled: bool|null, source: string, reason: string }
		 */
		public function detect_local_cache_state( $username = '' ) {
			$username        = (string) $username;
			$global_path     = (string) apply_filters( 'rlcp_ea_nginx_global_config', '/etc/nginx/ea-nginx/cache.json', $username );
			$standalone_path = (string) apply_filters( 'rlcp_ea_nginx_standalone_flag', '/etc/nginx/ea-nginx/enable.standalone', $username );
			$user_path       = '';

			if ( '' !== $username && preg_match( '/^[A-Za-z0-9._-]+$/', $username ) ) {
				$default_user = '/var/cpanel/userdata/' . $username . '/nginx-cache.json';
				$user_path    = (string) apply_filters( 'rlcp_ea_nginx_user_config', $default_user, $username );
			}

			if ( '' !== $standalone_path && is_readable( $standalone_path ) ) {
				return array(
					'known'   => true,
					'enabled' => false,
					'source'  => $standalone_path,
					'reason'  => 'standalone',
				);
			}

			if ( '' !== $user_path && is_readable( $user_path ) ) {
				$data = $this->read_json_file( $user_path );

				if ( is_array( $data ) && array_key_exists( 'enabled', $data ) ) {
					$enabled = $this->normalise_config_bool( $data['enabled'] );

					if ( null !== $enabled ) {
						return array(
							'known'   => true,
							'enabled' => $enabled,
							'source'  => $user_path,
							'reason'  => 'user_config',
						);
					}
				}
			}

			if ( '' !== $global_path && is_readable( $global_path ) ) {
				$data = $this->read_json_file( $global_path );

				if ( is_array( $data ) ) {
					if ( array_key_exists( 'enabled', $data ) ) {
						$enabled = $this->normalise_config_bool( $data['enabled'] );

						if ( null !== $enabled ) {
							return array(
								'known'   => true,
								'enabled' => $enabled,
								'source'  => $global_path,
								'reason'  => 'global_config',
							);
						}
					}

					return array(
						'known'   => true,
						'enabled' => true,
						'source'  => $global_path,
						'reason'  => 'global_default',
					);
				}

				return array(
					'known'   => false,
					'enabled' => null,
					'source'  => $global_path,
					'reason'  => 'unreadable',
				);
			}

			return array(
				'known'   => false,
				'enabled' => null,
				'source'  => '',
				'reason'  => 'not_detected',
			);
		}

		/**
		 * Decode a JSON configuration file without emitting warnings.
		 *
		 * @param string $path File path.
		 * @return array|null
		 */
		private function read_json_file( $path ) {
			if ( '' === $path || ! is_readable( $path ) ) {
				return null;
			}

			$raw = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( false === $raw || '' === trim( (string) $raw ) ) {
				return null;
			}

			$data = json_decode( (string) $raw, true );

			return is_array( $data ) ? $data : null;
		}

		/**
		 * Interpret common JSON boolean representations.
		 *
		 * @param mixed $value Raw value.
		 * @return bool|null
		 */
		private function normalise_config_bool( $value ) {
			if ( is_bool( $value ) ) {
				return $value;
			}

			if ( is_int( $value ) || is_float( $value ) ) {
				return 0 !== (int) $value;
			}

			if ( is_string( $value ) ) {
				$normalised = strtolower( trim( $value ) );

				if ( in_array( $normalised, array( '1', 'true', 'on', 'yes', 'enabled' ), true ) ) {
					return true;
				}

				if ( in_array( $normalised, array( '0', 'false', 'off', 'no', 'disabled' ), true ) ) {
					return false;
				}
			}

			return null;
		}

		/**
		 * Remove all stored results.
		 *
		 * @return void
		 */
		public function clear() {
			delete_option( self::OPTION_NAME );
			delete_option( self::HISTORY_OPTION );
			delete_option( self::TEST_OPTION );
			delete_option( self::STATE_OPTION );
		}
	}
}
