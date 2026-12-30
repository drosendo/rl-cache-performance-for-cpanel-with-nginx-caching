<?php
/**
 * Settings import and export.
 *
 * Exports only non-sensitive configuration. Stored credentials are never
 * included in an export and are never changed by an import.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Transfer' ) ) {

	/**
	 * Builds settings export payloads and validates imported JSON files.
	 */
	final class RLCP_Transfer {

		/** Identifier written to and required from export files. */
		const FORMAT = 'rlcp-settings';

		/** Export schema version. */
		const FORMAT_VERSION = 1;

		/** Maximum import file size in bytes. */
		const MAX_IMPORT_BYTES = 262144;

		/**
		 * Settings store.
		 *
		 * @var RLCP_Settings
		 */
		private $settings;

		/**
		 * Initialise the transfer helper.
		 *
		 * @param RLCP_Settings $settings Settings store.
		 */
		public function __construct( RLCP_Settings $settings ) {
			$this->settings = $settings;
		}

		/**
		 * Whether a setting key looks like a credential and must never be transferred.
		 *
		 * @param string $key Setting key.
		 * @return bool
		 */
		public function is_sensitive_key( $key ) {
			return 1 === preg_match( '/(?:password|passwd|secret|token|credential|api[_-]?key)/i', (string) $key );
		}

		/**
		 * Setting keys that may be exported and imported.
		 *
		 * @return string[]
		 */
		public function exportable_keys() {
			$keys = array_keys( $this->settings->defaults() );
			$safe = array();

			foreach ( $keys as $key ) {
				if ( ! $this->is_sensitive_key( $key ) ) {
					$safe[] = $key;
				}
			}

			return $safe;
		}

		/**
		 * Build the export payload.
		 *
		 * @return array
		 */
		public function export_data() {
			$all      = $this->settings->all();
			$settings = array();

			foreach ( $this->exportable_keys() as $key ) {
				if ( array_key_exists( $key, $all ) ) {
					$settings[ $key ] = $all[ $key ];
				}
			}

			return array(
				'format'               => self::FORMAT,
				'format_version'       => self::FORMAT_VERSION,
				'plugin_version'       => defined( 'RLCP_VERSION' ) ? RLCP_VERSION : '',
				'exported_at'          => gmdate( 'c' ),
				'contains_credentials' => false,
				'settings'             => $settings,
			);
		}

		/**
		 * Encode the export payload as pretty JSON.
		 *
		 * @return string|false
		 */
		public function encode_export() {
			return wp_json_encode(
				$this->export_data(),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
		}

		/**
		 * Validate and import a JSON settings file.
		 *
		 * The current stored credential is always preserved. Keys that look like
		 * credentials in the uploaded file are ignored and reported as such.
		 *
		 * @param string $raw Raw JSON file contents.
		 * @return array|WP_Error { credentials_ignored, imported_count, warnings }.
		 */
		public function import_json( $raw ) {
			$raw = (string) $raw;

			if ( '' === trim( $raw ) ) {
				return new WP_Error( 'rlcp_import_empty', __( 'Please choose a JSON settings file to import.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( strlen( $raw ) > self::MAX_IMPORT_BYTES ) {
				return new WP_Error(
					'rlcp_import_too_large',
					sprintf(
						/* translators: %s: maximum file size, for example 256 KB. */
						__( 'The uploaded settings file is too large. Maximum size: %s.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ),
						size_format( self::MAX_IMPORT_BYTES )
					)
				);
			}

			$data = json_decode( $raw, true, 32 );

			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
				return new WP_Error( 'rlcp_import_invalid_json', __( 'The uploaded file is not valid JSON.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( ! isset( $data['format'] ) || self::FORMAT !== $data['format'] ) {
				return new WP_Error( 'rlcp_import_wrong_format', __( 'This is not an RL Cache Performance settings export file.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( ! isset( $data['format_version'] ) || ! is_int( $data['format_version'] ) || self::FORMAT_VERSION !== $data['format_version'] ) {
				return new WP_Error( 'rlcp_import_wrong_version', __( 'The settings file version is not supported.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			if ( ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) || empty( $data['settings'] ) ) {
				return new WP_Error( 'rlcp_import_no_settings', __( 'The settings file does not contain any recognized settings.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$allowed             = $this->exportable_keys();
			$imported            = array();
			$credentials_ignored = false;

			foreach ( $data['settings'] as $key => $value ) {
				if ( ! is_string( $key ) ) {
					continue;
				}

				if ( $this->is_sensitive_key( $key ) ) {
					$credentials_ignored = true;
					continue;
				}

				if ( ! in_array( $key, $allowed, true ) ) {
					continue;
				}

				if ( 'rlcp_purge_events' === $key ) {
					if ( ! is_array( $value ) ) {
						return $this->invalid_value_error();
					}

					$events = array();

					foreach ( $value as $event ) {
						if ( ! is_scalar( $event ) ) {
							return $this->invalid_value_error();
						}

						$events[] = (string) $event;
					}

					$imported[ $key ] = $events;
					continue;
				}

				if ( ! is_scalar( $value ) ) {
					return $this->invalid_value_error();
				}

				$imported[ $key ] = $value;
			}

			if ( empty( $imported ) ) {
				return new WP_Error( 'rlcp_import_no_settings', __( 'The settings file does not contain any recognized settings.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
			}

			$current  = $this->settings->all();
			$defaults = $this->settings->defaults();
			$input    = array_merge( $defaults, $imported );
			$before   = get_settings_errors();
			$before   = is_array( $before ) ? count( $before ) : 0;
			$clean    = $this->settings->sanitize( $input );
			$errors   = get_settings_errors();
			$errors   = is_array( $errors ) ? array_slice( $errors, $before ) : array();
			$blocking = array();
			$warnings = array();

			foreach ( $errors as $error ) {
				$type    = isset( $error['type'] ) ? (string) $error['type'] : 'error';
				$message = isset( $error['message'] ) ? trim( wp_strip_all_tags( (string) $error['message'] ) ) : '';

				if ( '' === $message ) {
					continue;
				}

				if ( 'error' === $type ) {
					$blocking[] = $message;
				} else {
					$warnings[] = $message;
				}
			}

			if ( ! empty( $blocking ) ) {
				$this->settings->reset();

				return new WP_Error( 'rlcp_import_invalid_values', implode( ' ', array_values( array_unique( $blocking ) ) ) );
			}

			$clean['rlcp_cpanel_password'] = isset( $current['rlcp_cpanel_password'] ) ? (string) $current['rlcp_cpanel_password'] : '';

			// The imported array is already sanitised; skip a second sanitise pass
			// so the existing stored credential is written back byte for byte.
			$callback = array( $this->settings, 'sanitize' );
			$priority = has_filter( 'sanitize_option_' . RLCP_Settings::OPTION_NAME, $callback );

			if ( false !== $priority ) {
				remove_filter( 'sanitize_option_' . RLCP_Settings::OPTION_NAME, $callback, $priority );
			}

			$this->settings->update( $clean );

			if ( false !== $priority ) {
				add_filter( 'sanitize_option_' . RLCP_Settings::OPTION_NAME, $callback, $priority );
			}

			return array(
				'credentials_ignored' => $credentials_ignored,
				'imported_count'      => count( $imported ),
				'warnings'            => array_values( array_unique( $warnings ) ),
			);
		}

		/**
		 * Standard error for an imported value with the wrong type.
		 *
		 * @return WP_Error
		 */
		private function invalid_value_error() {
			return new WP_Error( 'rlcp_import_invalid_value', __( 'The settings file contains an invalid value that cannot be imported.', 'rl-cache-performance-for-cpanel-with-nginx-caching' ) );
		}
	}
}
