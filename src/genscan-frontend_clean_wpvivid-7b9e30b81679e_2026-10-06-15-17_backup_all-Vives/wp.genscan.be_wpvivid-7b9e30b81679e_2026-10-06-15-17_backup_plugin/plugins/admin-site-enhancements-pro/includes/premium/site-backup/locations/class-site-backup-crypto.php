<?php
/**
 * Site Backup Crypto Helper
 *
 * Provides best-effort encryption/decryption helpers for storing secrets (e.g. SFTP password)
 * in the database.
 *
 * @since 8.7.0
 */
 
// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Crypto
 */
class ASENHA_Site_Backup_Crypto {

	/**
	 * Payload KDF identifiers.
	 *
	 * - `wp_salt_v1`: legacy KDF derived from wp-config salts + stored crypto salt.
	 * - `db_salt_v1`: portable KDF derived only from stored crypto salt (migrates with DB).
	 *
	 * @since 8.7.0
	 *
	 * @var string
	 */
	const KDF_WP_SALT_V1 = 'wp_salt_v1';
	const KDF_DB_SALT_V1 = 'db_salt_v1';

	/**
	 * Option key used by ASE for "extra" settings.
	 *
	 * @var string
	 */
	private $option_key;

	/**
	 * Constructor.
	 *
	 * @param string $option_key Options key to store crypto salt under.
	 */
	public function __construct( $option_key = '' ) {
		$this->option_key = ! empty( $option_key ) ? (string) $option_key : ( ASENHA_SLUG_U . '_extra' );
	}

	/**
	 * Encrypt a secret string for storage.
	 *
	 * Uses best-effort encryption:
	 * - sodium secretbox if available
	 * - OpenSSL AES-256-GCM if available
	 * - fallback to plaintext (method=none)
	 *
	 * @param string $plaintext Plain secret.
	 * @return array Payload to store.
	 */
	public function encrypt_secret( $plaintext ) {
		$plaintext = is_string( $plaintext ) ? $plaintext : '';

		// Store empty as empty.
		if ( '' === $plaintext ) {
			return array();
		}

		// Use portable KDF so secrets remain decryptable after DB-based migrations/imports.
		$key = $this->get_derived_key_db_salt_portable();
		if ( '' === $key ) {
			return array(
				'kdf'       => self::KDF_DB_SALT_V1,
				'method'    => 'none',
				'plaintext' => $plaintext,
				'created_at'=> time(),
			);
		}

		// Prefer sodium.
		if ( function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
			$nonce = $this->random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			if ( '' !== $nonce ) {
				try {
					$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, $key );
					return array(
						'kdf'        => self::KDF_DB_SALT_V1,
						'method'     => 'sodium',
						'nonce'      => base64_encode( $nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'ciphertext' => base64_encode( $ciphertext ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'created_at' => time(),
					);
				} catch ( Exception $e ) {
					// Fall through to other methods.
				}
			}
		}

		// OpenSSL AES-256-GCM fallback.
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = $this->random_bytes( 12 ); // Recommended IV size for GCM.
			$tag = '';
			if ( '' !== $iv ) {
				$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
				if ( false !== $ciphertext && '' !== $tag ) {
					return array(
						'kdf'        => self::KDF_DB_SALT_V1,
						'method'     => 'openssl',
						'iv'         => base64_encode( $iv ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'tag'        => base64_encode( $tag ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'ciphertext' => base64_encode( $ciphertext ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
						'created_at' => time(),
					);
				}
			}
		}

		// Last resort: plaintext.
		return array(
			'kdf'       => self::KDF_DB_SALT_V1,
			'method'    => 'none',
			'plaintext' => $plaintext,
			'created_at'=> time(),
		);
	}

	/**
	 * Decrypt an encrypted payload into plaintext.
	 *
	 * @param array $payload Stored payload.
	 * @return string Plain secret or empty string on failure.
	 */
	public function decrypt_secret( $payload ) {
		if ( ! is_array( $payload ) || empty( $payload['method'] ) ) {
			return '';
		}

		$method = (string) $payload['method'];

		if ( 'none' === $method ) {
			return isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) ? (string) $payload['plaintext'] : '';
		}

		/*
		 * Determine which KDF to use for decryption.
		 *
		 * - If `kdf` exists on the payload, prefer it.
		 * - If missing (legacy installs), assume wp-config salt-based KDF.
		 * - If decryption fails, try the other KDF as a best-effort fallback. Both
		 *   secretbox and AES-GCM fail closed on incorrect keys.
		 */
		$payload_kdf = ( isset( $payload['kdf'] ) && is_string( $payload['kdf'] ) ) ? (string) $payload['kdf'] : '';
		$primary_kdf = '' !== $payload_kdf ? $payload_kdf : self::KDF_WP_SALT_V1;
		$kdfs_to_try = array( $primary_kdf );
		if ( self::KDF_DB_SALT_V1 !== $primary_kdf ) {
			$kdfs_to_try[] = self::KDF_DB_SALT_V1;
		}
		if ( self::KDF_WP_SALT_V1 !== $primary_kdf ) {
			$kdfs_to_try[] = self::KDF_WP_SALT_V1;
		}

		if ( 'sodium' === $method ) {
			if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
				return '';
			}
			$nonce_b64 = isset( $payload['nonce'] ) ? (string) $payload['nonce'] : '';
			$c_b64     = isset( $payload['ciphertext'] ) ? (string) $payload['ciphertext'] : '';
			if ( '' === $nonce_b64 || '' === $c_b64 ) {
				return '';
			}
			$nonce = base64_decode( $nonce_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$ciph  = base64_decode( $c_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $nonce || false === $ciph ) {
				return '';
			}
			foreach ( $kdfs_to_try as $kdf ) {
				$key = $this->get_derived_key_for_kdf( $kdf );
				if ( '' === $key ) {
					continue;
				}
				try {
					$plain = sodium_crypto_secretbox_open( $ciph, $nonce, $key );
					if ( false !== $plain ) {
						return (string) $plain;
					}
				} catch ( Exception $e ) {
					// Continue trying other KDFs.
				}
			}
			return '';
		}

		if ( 'openssl' === $method ) {
			if ( ! function_exists( 'openssl_decrypt' ) ) {
				return '';
			}
			$iv_b64  = isset( $payload['iv'] ) ? (string) $payload['iv'] : '';
			$tag_b64 = isset( $payload['tag'] ) ? (string) $payload['tag'] : '';
			$c_b64   = isset( $payload['ciphertext'] ) ? (string) $payload['ciphertext'] : '';
			if ( '' === $iv_b64 || '' === $tag_b64 || '' === $c_b64 ) {
				return '';
			}
			$iv   = base64_decode( $iv_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$tag  = base64_decode( $tag_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$ciph = base64_decode( $c_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $iv || false === $tag || false === $ciph ) {
				return '';
			}
			foreach ( $kdfs_to_try as $kdf ) {
				$key = $this->get_derived_key_for_kdf( $kdf );
				if ( '' === $key ) {
					continue;
				}
				$plain = openssl_decrypt( $ciph, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
				if ( false !== $plain ) {
					return (string) $plain;
				}
			}
			return '';
		}

		return '';
	}

	/**
	 * Check whether an encrypted payload contains a stored secret.
	 *
	 * @param array $payload Stored payload.
	 * @return bool
	 */
	public function payload_has_secret( $payload ) {
		if ( ! is_array( $payload ) || empty( $payload['method'] ) ) {
			return false;
		}

		$method = (string) $payload['method'];
		if ( 'none' === $method ) {
			return ( isset( $payload['plaintext'] ) && is_string( $payload['plaintext'] ) && '' !== $payload['plaintext'] );
		}

		if ( 'sodium' === $method ) {
			return ! empty( $payload['nonce'] ) && ! empty( $payload['ciphertext'] );
		}

		if ( 'openssl' === $method ) {
			return ! empty( $payload['iv'] ) && ! empty( $payload['tag'] ) && ! empty( $payload['ciphertext'] );
		}

		return false;
	}

	/**
	 * Get a derived key for encryption/decryption (32 bytes).
	 *
	 * @return string Raw binary key.
	 */
	private function get_derived_key_for_kdf( $kdf ) {
		$kdf = is_string( $kdf ) ? (string) $kdf : '';
		$kdf = sanitize_key( $kdf );

		if ( self::KDF_DB_SALT_V1 === $kdf ) {
			return $this->get_derived_key_db_salt_portable();
		}

		// Default to legacy KDF (wp-config salts).
		return $this->get_derived_key_wp_salt_legacy();
	}

	/**
	 * Get a derived key for encryption/decryption (32 bytes) using the legacy KDF.
	 *
	 * Legacy key material is derived from wp-config salts + stored crypto salt.
	 * This is stronger for DB-at-rest, but breaks after DB migrations/imports where
	 * wp-config salts change.
	 *
	 * @since 8.7.0
	 *
	 * @return string Raw binary key.
	 */
	private function get_derived_key_wp_salt_legacy() {
		$salt = $this->get_or_create_crypto_salt();
		if ( '' === $salt ) {
			return '';
		}

		// Derive a stable key from WP salts + stored salt.
		$material = (string) wp_salt( 'auth' ) . '|' . $salt . '|' . (string) wp_salt( 'secure_auth' );
		return hash( 'sha256', $material, true );
	}

	/**
	 * Get a derived key for encryption/decryption (32 bytes) using the portable KDF.
	 *
	 * Portable key material is derived ONLY from the stored crypto salt, so it
	 * remains stable across DB migrations/imports. This is intentionally weaker
	 * for DB-at-rest security (since the DB contains the salt).
	 *
	 * @since 8.7.0
	 *
	 * @return string Raw binary key.
	 */
	private function get_derived_key_db_salt_portable() {
		$salt = $this->get_or_create_crypto_salt();
		if ( '' === $salt ) {
			return '';
		}

		$material = 'asenha_site_backup_crypto|' . self::KDF_DB_SALT_V1 . '|' . $salt;
		return hash( 'sha256', $material, true );
	}

	/**
	 * Get or create the stored crypto salt (string).
	 *
	 * @return string Salt string.
	 */
	private function get_or_create_crypto_salt() {
		$options = get_option( $this->option_key, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$existing = '';
		if ( isset( $options['site_backup']['crypto_salt'] ) && is_string( $options['site_backup']['crypto_salt'] ) ) {
			$existing = (string) $options['site_backup']['crypto_salt'];
		}
		$existing = trim( $existing );

		if ( '' !== $existing ) {
			return $existing;
		}

		// Create new salt and persist.
		$raw = $this->random_bytes( 32 );
		if ( '' === $raw ) {
			$raw = wp_generate_password( 32, true, true );
		}
		// Store as a plain string (not raw bytes).
		$salt = hash( 'sha256', (string) $raw . '|' . wp_generate_password( 12, true, true ) );

		if ( ! isset( $options['site_backup'] ) || ! is_array( $options['site_backup'] ) ) {
			$options['site_backup'] = array();
		}
		$options['site_backup']['crypto_salt'] = $salt;
		update_option( $this->option_key, $options );

		return $salt;
	}

	/**
	 * Best-effort cryptographically secure random bytes generator.
	 *
	 * @param int $length Number of bytes.
	 * @return string Raw bytes or empty string.
	 */
	private function random_bytes( $length ) {
		$length = (int) $length;
		if ( $length <= 0 ) {
			return '';
		}

		if ( function_exists( 'random_bytes' ) ) {
			try {
				return random_bytes( $length );
			} catch ( Exception $e ) {
				// Fallback below.
			}
		}

		if ( function_exists( 'openssl_random_pseudo_bytes' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.openssl_random_pseudo_bytes
			$bytes = openssl_random_pseudo_bytes( $length );
			if ( is_string( $bytes ) && strlen( $bytes ) === $length ) {
				return $bytes;
			}
		}

		return '';
	}
}

