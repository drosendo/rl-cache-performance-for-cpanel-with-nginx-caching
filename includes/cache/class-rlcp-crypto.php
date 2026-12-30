<?php
/**
 * At-rest protection for the cPanel API token.
 *
 * WordPress runs the same PHP that would decrypt a secret, so encryption only
 * helps when the key lives somewhere the ciphertext does not. Two supported
 * modes, in order of preference:
 *
 *   1. RLCP_API_TOKEN in wp-config.php — the token never enters the database,
 *      so dumps, backups and staging clones never contain it.
 *   2. RLCP_KEY in wp-config.php — the token stays editable in the admin UI but
 *      is stored as an authenticated ciphertext.
 *
 * When no encryption key is available the credential is refused rather than
 * stored in plain text. Ciphertexts written by the legacy plugin are readable
 * so the one-time migration can re-encrypt them with the new key format.
 *
 * @package RLCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RLCP_Crypto' ) ) {

	/**
	 * Encrypts and decrypts cPanel credentials at rest.
	 */
	final class RLCP_Crypto {

		/** Prefix written by this plugin. */
		const PREFIX = 'rlcpenc';

		/** Prefixes written by legacy plugin releases. */
		const LEGACY_PREFIXES = array( 'cncenc', 'wcenc' );

		/** Ciphertext format version. */
		const VERSION = 1;

		/** HKDF context for new salt-derived keys. */
		const HKDF_INFO = 'rl-cache-performance-v1';

		/** HKDF contexts used by legacy releases. */
		const LEGACY_HKDF_INFO = 'wc-cpanel-cache-v1';
		const OLD_HKDF_INFO    = 'cpanel-nginx-cache-v1';

		/** Key ids written by this plugin. */
		const KEY_DEDICATED = 'd1';
		const KEY_FILE      = 'f1';
		const KEY_DERIVED   = 'n1';

		/** Key ids found in legacy ciphertexts. */
		const LEGACY_KEY_DEDICATED = 'c1';
		const LEGACY_KEY_FILE      = 'k1';
		const LEGACY_KEY_DERIVED   = 's1';
		const OLD_KEY_DERIVED      = 's2';

		/**
		 * Optional path overrides, used by tests.
		 *
		 * @var array|null
		 */
		private $path_overrides = null;

		/**
		 * Optional path overrides for the key-file lookups.
		 *
		 * @param array|null $overrides { key_file, legacy_key_file, legacy_wc_key_file }.
		 */
		public function __construct( $overrides = null ) {
			if ( is_array( $overrides ) ) {
				$this->path_overrides = $overrides;
			}
		}

		/**
		 * Token supplied through wp-config.php.
		 *
		 * @return string
		 */
		public function token_constant() {
			if ( defined( 'RLCP_API_TOKEN' ) ) {
				return trim( (string) RLCP_API_TOKEN );
			}

			return '';
		}

		/**
		 * Whether a dedicated encryption key is configured.
		 *
		 * @return bool
		 */
		public function uses_dedicated_key() {
			return '' !== $this->new_dedicated_key();
		}

		/**
		 * Normalise a filesystem path for comparisons.
		 *
		 * @param string $path Raw path.
		 * @return string
		 */
		private function normalize_fs_path( $path ) {
			$path = str_replace( '\\', '/', trim( (string) $path ) );
			$path = (string) preg_replace( '#/+#', '/', $path );

			if ( strlen( $path ) > 1 ) {
				$path = rtrim( $path, '/' );
			}

			return $path;
		}

		/**
		 * Resolve a path with realpath, falling back to its existing parent directory.
		 *
		 * @param string $path Filesystem path.
		 * @return string
		 */
		private function resolve_fs_path( $path ) {
			$path = $this->normalize_fs_path( $path );

			if ( '' === $path ) {
				return '';
			}

			$real = realpath( $path );

			if ( false !== $real ) {
				return $this->normalize_fs_path( $real );
			}

			$real_dir = realpath( dirname( $path ) );

			if ( false !== $real_dir ) {
				return $this->normalize_fs_path( $real_dir ) . '/' . basename( $path );
			}

			return $path;
		}

		/**
		 * Document roots the web server may serve files from.
		 *
		 * @return string[]
		 */
		private function document_root_paths() {
			$roots = array();

			foreach ( array( 'DOCUMENT_ROOT', 'CONTEXT_DOCUMENT_ROOT' ) as $key ) {
				if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-provided filesystem path, used only for local path comparison.
					continue;
				}

				$root = $this->resolve_fs_path( wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-provided filesystem path, used only for local path comparison.

				if ( '' !== $root && ! in_array( $root, $roots, true ) ) {
					$roots[] = $root;
				}
			}

			return $roots;
		}

		/**
		 * Whether a key path is safe to use: outside every document root and not a symlink.
		 *
		 * @param string $path Candidate key file path.
		 * @return bool
		 */
		private function is_safe_key_path( $path ) {
			$path = $this->normalize_fs_path( $path );

			if ( '' === $path || is_link( $path ) ) {
				return false;
			}

			$roots = $this->document_root_paths();

			if ( empty( $roots ) ) {
				return false;
			}

			$resolved = $this->resolve_fs_path( $path );

			foreach ( $roots as $root ) {
				if ( '/' === $root ) {
					return false;
				}

				$prefix = rtrim( $root, '/' ) . '/';

				if ( $resolved === $root || 0 === strpos( $resolved, $prefix ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Path of the auto-provisioned key file.
		 *
		 * Sits next to the document root, not inside it, so a web-root file read
		 * or a database export never includes it. When that location would be
		 * inside the document root, no key file is used and encryption falls back
		 * to RLCP_KEY or the key derived from the WordPress salts.
		 *
		 * @return string
		 */
		public function key_file_path() {
			if ( is_array( $this->path_overrides ) && isset( $this->path_overrides['key_file'] ) ) {
				$override = $this->normalize_fs_path( $this->path_overrides['key_file'] );

				return $this->is_safe_key_path( $override ) ? $override : '';
			}

			$default = defined( 'ABSPATH' )
				? $this->normalize_fs_path( dirname( untrailingslashit( ABSPATH ) ) . '/.rlcp-cache-key' )
				: '';

			if ( ! $this->is_safe_key_path( $default ) ) {
				$default = '';
			}

			$path = $this->normalize_fs_path( (string) apply_filters( 'rlcp_key_file', $default ) );

			return $this->is_safe_key_path( $path ) ? $path : '';
		}

		/**
		 * Paths of legacy key files, kept readable for migration.
		 *
		 * @return string[]
		 */
		private function legacy_key_file_paths() {
			if ( is_array( $this->path_overrides ) && isset( $this->path_overrides['legacy_key_file'] ) ) {
				$override = $this->normalize_fs_path( $this->path_overrides['legacy_key_file'] );

				return $this->is_safe_key_path( $override ) ? array( $override ) : array();
			}

			if ( ! defined( 'ABSPATH' ) ) {
				return array();
			}

			$home  = $this->normalize_fs_path( dirname( untrailingslashit( ABSPATH ) ) );
			$paths = array(
				$home . '/.cpanel-nginx-cache-key',
				$home . '/.wc-cache-key',
			);
			$safe  = array();

			foreach ( $paths as $path ) {
				if ( $this->is_safe_key_path( $path ) ) {
					$safe[] = $path;
				}
			}

			return $safe;
		}

		/**
		 * Decode key text to 32 raw bytes.
		 *
		 * Accepts base64 (recommended), 64 hex characters, or any string of at
		 * least 32 characters which is then hashed to 32 bytes.
		 *
		 * @param string $raw Raw key text.
		 * @return string
		 */
		private function decode_key( $raw ) {
			$raw = trim( (string) $raw );

			if ( '' === $raw ) {
				return '';
			}

			$decoded = base64_decode( $raw, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes binary key material; not code obfuscation.
			if ( false !== $decoded && 32 === strlen( $decoded ) ) {
				return $decoded;
			}

			if ( 32 === strlen( $raw ) && ctype_xdigit( $raw ) ) {
				$bin = hex2bin( $raw );
				if ( false !== $bin ) {
					return $bin;
				}
			}

			if ( strlen( $raw ) >= 32 ) {
				return hash( 'sha256', $raw, true );
			}

			return '';
		}

		/**
		 * Dedicated key configured for this plugin.
		 *
		 * @return string
		 */
		private function new_dedicated_key() {
			if ( ! defined( 'RLCP_KEY' ) ) {
				return '';
			}

			return $this->decode_key( (string) RLCP_KEY );
		}

		/**
		 * Dedicated key configured for the legacy plugin.
		 *
		 * @return string
		 */
		private function legacy_dedicated_key() {
			$raw = '';

			if ( defined( 'CPANEL_NGINX_CACHE_KEY' ) ) {
				$raw = trim( (string) CPANEL_NGINX_CACHE_KEY );
			}

			if ( '' === $raw && defined( 'WC_CPANEL_CACHE_KEY' ) ) {
				$raw = trim( (string) WC_CPANEL_CACHE_KEY );
			}

			return $this->decode_key( $raw );
		}

		/**
		 * Decode one key file.
		 *
		 * @param string $path File path.
		 * @return string 32 raw bytes, or '' when unavailable.
		 */
		private function read_key_file( $path ) {
			$path = $this->normalize_fs_path( $path );

			if ( '' === $path || is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
				return '';
			}

			$decoded = base64_decode( trim( (string) file_get_contents( $path ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes binary key material; not code obfuscation.

			return ( false !== $decoded && 32 === strlen( $decoded ) ) ? $decoded : '';
		}

		/**
		 * Read the new key file, optionally creating it.
		 *
		 * @param bool $create Create the file when missing.
		 * @return string 32 raw bytes, or '' when unavailable.
		 */
		private function new_file_key( $create = false ) {
			$path = $this->key_file_path();
			$key  = $this->read_key_file( $path );

			if ( '' !== $key || ! $create || '' === $path ) {
				return $key;
			}

			if ( is_link( $path ) ) {
				return '';
			}

			$key       = random_bytes( 32 );
			$old_umask = umask( 0077 );
			$fh        = @fopen( $path, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive creation of the encryption key outside the web root.
			umask( $old_umask );

			if ( false === $fh ) {
				// Lost a race, or the directory is not writable.
				return $this->read_key_file( $path );
			}

			fwrite( $fh, base64_encode( $key ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes binary key material; not code obfuscation.
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			@chmod( $path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restrict the generated key file to its owner.

			return $key;
		}

		/**
		 * Read the first available legacy key file.
		 *
		 * @return string 32 raw bytes, or '' when unavailable.
		 */
		private function legacy_file_key() {
			foreach ( $this->legacy_key_file_paths() as $path ) {
				$key = $this->read_key_file( $path );
				if ( '' !== $key ) {
					return $key;
				}
			}

			return '';
		}

		/**
		 * Key derived from the WordPress salts.
		 *
		 * Last-resort fallback so encryption still works when the account home is
		 * not writable. Rotating the salts makes these values unreadable, which the
		 * admin screen reports as "cannot decrypt".
		 *
		 * @param string $info HKDF context string.
		 * @return string
		 */
		private function derived_key( $info ) {
			if ( ! defined( 'AUTH_KEY' ) || '' === (string) AUTH_KEY ) {
				return '';
			}

			$material = (string) AUTH_KEY
				. '|' . ( defined( 'SECURE_AUTH_SALT' ) ? (string) SECURE_AUTH_SALT : '' )
				. '|' . ( defined( 'NONCE_SALT' ) ? (string) NONCE_SALT : '' );

			return hash_hkdf( 'sha256', $material, 32, $info );
		}

		/**
		 * Resolve key material for a new ciphertext.
		 *
		 * @param string|null $key_id Key id, or null for the best available.
		 * @param bool        $create Allow creating the key file when encrypting.
		 * @return array { id, key }
		 */
		private function new_key_material( $key_id = null, $create = false ) {
			if ( null === $key_id ) {
				$dedicated = $this->new_dedicated_key();

				if ( '' !== $dedicated ) {
					return array(
						'id'  => self::KEY_DEDICATED,
						'key' => $dedicated,
					);
				}

				$file = $this->new_file_key( $create );

				if ( '' !== $file ) {
					return array(
						'id'  => self::KEY_FILE,
						'key' => $file,
					);
				}

				return array(
					'id'  => self::KEY_DERIVED,
					'key' => $this->derived_key( self::HKDF_INFO ),
				);
			}

			if ( self::KEY_DEDICATED === $key_id ) {
				return array(
					'id'  => self::KEY_DEDICATED,
					'key' => $this->new_dedicated_key(),
				);
			}

			if ( self::KEY_FILE === $key_id ) {
				return array(
					'id'  => self::KEY_FILE,
					'key' => $this->new_file_key( false ),
				);
			}

			if ( self::KEY_DERIVED === $key_id ) {
				return array(
					'id'  => self::KEY_DERIVED,
					'key' => $this->derived_key( self::HKDF_INFO ),
				);
			}

			return array(
				'id'  => '',
				'key' => '',
			);
		}

		/**
		 * Resolve key material for a legacy ciphertext.
		 *
		 * @param string $key_id Key id stored in the legacy ciphertext.
		 * @return array { id, key }
		 */
		private function legacy_key_material( $key_id ) {
			if ( self::LEGACY_KEY_DEDICATED === $key_id ) {
				return array(
					'id'  => self::LEGACY_KEY_DEDICATED,
					'key' => $this->legacy_dedicated_key(),
				);
			}

			if ( self::LEGACY_KEY_FILE === $key_id ) {
				return array(
					'id'  => self::LEGACY_KEY_FILE,
					'key' => $this->legacy_file_key(),
				);
			}

			if ( self::LEGACY_KEY_DERIVED === $key_id ) {
				return array(
					'id'  => self::LEGACY_KEY_DERIVED,
					'key' => $this->derived_key( self::LEGACY_HKDF_INFO ),
				);
			}

			if ( self::OLD_KEY_DERIVED === $key_id ) {
				return array(
					'id'  => self::OLD_KEY_DERIVED,
					'key' => $this->derived_key( self::OLD_HKDF_INFO ),
				);
			}

			return array(
				'id'  => '',
				'key' => '',
			);
		}

		/**
		 * Key id used by a stored ciphertext.
		 *
		 * @param string $value Stored value.
		 * @return string
		 */
		public function stored_key_id( $value ) {
			if ( ! $this->is_encrypted( $value ) ) {
				return '';
			}

			$parts = explode( ':', (string) $value );

			return isset( $parts[2] ) ? $parts[2] : '';
		}

		/**
		 * Whether a stored ciphertext was derived from the WordPress salts.
		 *
		 * @param string $value Stored value.
		 * @return bool
		 */
		public function is_salt_derived( $value ) {
			return in_array(
				$this->stored_key_id( $value ),
				array( self::KEY_DERIVED, self::OLD_KEY_DERIVED, self::LEGACY_KEY_DERIVED ),
				true
			);
		}

		/**
		 * Whether a ciphertext uses the legacy format or key.
		 *
		 * @param string $value Stored value.
		 * @return bool
		 */
		public function is_legacy_ciphertext( $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				return false;
			}

			foreach ( self::LEGACY_PREFIXES as $prefix ) {
				if ( 0 === strpos( $value, $prefix . ':' ) ) {
					return true;
				}
			}

			return 0 === strpos( $value, self::PREFIX . ':' )
				&& ! in_array( $this->stored_key_id( $value ), array( self::KEY_DEDICATED, self::KEY_FILE, self::KEY_DERIVED ), true );
		}

		/**
		 * Whether encryption is possible at all.
		 *
		 * @return bool
		 */
		public function has_key() {
			$material = $this->new_key_material( null, false );

			return '' !== $material['key'];
		}

		/**
		 * Whether a secret can be encrypted with the available cipher and key.
		 *
		 * @return bool
		 */
		public function can_encrypt() {
			return $this->has_key()
				&& ( function_exists( 'sodium_crypto_secretbox' ) || function_exists( 'openssl_encrypt' ) );
		}

		/**
		 * Whether a value is one of our ciphertexts (new or legacy).
		 *
		 * @param string $value Stored value.
		 * @return bool
		 */
		public function is_encrypted( $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}

			if ( 0 === strpos( $value, self::PREFIX . ':' ) ) {
				return true;
			}

			foreach ( self::LEGACY_PREFIXES as $prefix ) {
				if ( 0 === strpos( $value, $prefix . ':' ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Encrypt a secret using the new key format.
		 *
		 * @param string $plain Plain secret.
		 * @return string|false Ciphertext, or false when unavailable.
		 */
		public function encrypt( $plain ) {
			$plain = (string) $plain;

			if ( '' === $plain ) {
				return '';
			}

			$material = $this->new_key_material( null, true );

			if ( '' === $material['key'] ) {
				return false;
			}

			if ( function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
				try {
					$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
					$ciphertext = sodium_crypto_secretbox( $plain, $nonce, $material['key'] );
				} catch ( Throwable $e ) {
					return false;
				}

				return implode(
					':',
					array(
						self::PREFIX,
						(string) self::VERSION,
						$material['id'],
						'x',
						base64_encode( $nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes binary ciphertext; not code obfuscation.
						base64_encode( $ciphertext ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes binary ciphertext; not code obfuscation.
					)
				);
			}

			if ( function_exists( 'openssl_encrypt' ) ) {
				$nonce = random_bytes( 12 );
				$tag   = '';
				$ct    = openssl_encrypt( $plain, 'aes-256-gcm', $material['key'], OPENSSL_RAW_DATA, $nonce, $tag, '', 16 );

				if ( false === $ct ) {
					return false;
				}

				return implode(
					':',
					array(
						self::PREFIX,
						(string) self::VERSION,
						$material['id'],
						'g',
						base64_encode( $nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes binary ciphertext; not code obfuscation.
						base64_encode( $tag . $ct ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes binary ciphertext; not code obfuscation.
					)
				);
			}

			return false;
		}

		/**
		 * Decrypt a secret.
		 *
		 * @param string $value Stored value (ciphertext or plaintext).
		 * @return string|false Plaintext, plaintext-looking value, or false on failure.
		 */
		public function decrypt( $value ) {
			$value = (string) $value;

			if ( '' === $value ) {
				return '';
			}

			if ( ! $this->is_encrypted( $value ) ) {
				return $value;
			}

			$parts = explode( ':', $value );

			if ( 6 !== count( $parts ) || (string) self::VERSION !== $parts[1] ) {
				return false;
			}

			$prefix     = $parts[0];
			$key_id     = $parts[2];
			$cipher     = $parts[3];
			$nonce      = base64_decode( $parts[4], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes binary ciphertext; not code obfuscation.
			$ciphertext = base64_decode( $parts[5], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes binary ciphertext; not code obfuscation.

			if ( false === $nonce || false === $ciphertext ) {
				return false;
			}

			if ( self::PREFIX === $prefix ) {
				$material = $this->new_key_material( $key_id );
			} else {
				$material = $this->legacy_key_material( $key_id );
			}

			if ( '' === $material['key'] ) {
				return false;
			}

			try {
				if ( 'x' === $cipher ) {
					if ( ! function_exists( 'sodium_crypto_secretbox_open' )
						|| ! defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' )
						|| strlen( $nonce ) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
						|| strlen( $ciphertext ) <= SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
						return false;
					}

					$plain = sodium_crypto_secretbox_open( $ciphertext, $nonce, $material['key'] );

					return false === $plain ? false : $plain;
				}

				if ( 'g' === $cipher ) {
					// 12-byte nonce + 16-byte tag, both mandatory for GCM.
					if ( ! function_exists( 'openssl_decrypt' ) || 12 !== strlen( $nonce ) || strlen( $ciphertext ) < 17 ) {
						return false;
					}

					$tag   = substr( $ciphertext, 0, 16 );
					$ct    = substr( $ciphertext, 16 );
					$plain = openssl_decrypt( $ct, 'aes-256-gcm', $material['key'], OPENSSL_RAW_DATA, $nonce, $tag );

					return false === $plain ? false : $plain;
				}
			} catch ( Throwable $e ) {
				// A corrupted or foreign ciphertext must never take the screen down.
				return false;
			}

			return false;
		}

		/**
		 * Short label describing the cipher used, for the admin screen.
		 *
		 * @return string
		 */
		public function cipher_label() {
			if ( function_exists( 'sodium_crypto_secretbox' ) ) {
				return 'libsodium secretbox';
			}

			if ( function_exists( 'openssl_encrypt' ) ) {
				return 'AES-256-GCM';
			}

			return 'unavailable';
		}
	}
}
