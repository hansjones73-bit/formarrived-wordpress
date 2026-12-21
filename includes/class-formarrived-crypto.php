<?php
/**
 * FormArrived credential storage: encrypts the site secret at rest.
 *
 * Uses libsodium secretbox when available, otherwise OpenSSL AES-256-GCM.
 * The encryption key is derived from the site's WordPress salts and is never stored.
 *
 * @package FormArrived
 */

defined( 'ABSPATH' ) || exit;

/**
 * Symmetric encryption helpers for the stored API credential.
 */
class FormArrived_Crypto {

	const PREFIX_SODIUM  = 'fa1s:';
	const PREFIX_OPENSSL = 'fa1o:';

	/**
	 * Derives a 32-byte key from WordPress salts.
	 *
	 * @return string Raw 32 bytes.
	 */
	public static function derive_key() {
		$material = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT' ) as $c ) {
			if ( defined( $c ) ) {
				$material .= (string) constant( $c );
			}
		}
		if ( '' === $material ) {
			$material = wp_salt( 'auth' );
		}
		return hash_hmac( 'sha256', 'formarrived-credential-v1', $material, true );
	}

	/**
	 * Encrypts a secret for storage.
	 *
	 * @param string $plain Plain secret.
	 * @return string|false Encoded ciphertext or false.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		$key   = self::derive_key();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, $key );
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $key );
			}
			return self::PREFIX_SODIUM . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false === $cipher ) {
				return false;
			}
			return self::PREFIX_OPENSSL . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return false;
	}

	/**
	 * Decrypts a stored secret.
	 *
	 * @param string $stored Encoded ciphertext.
	 * @return string|false Plain secret or false.
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		$key    = self::derive_key();
		if ( 0 === strpos( $stored, self::PREFIX_SODIUM ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$raw = base64_decode( substr( $stored, strlen( self::PREFIX_SODIUM ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return false;
			}
			$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
			if ( function_exists( 'sodium_memzero' ) ) {
				sodium_memzero( $key );
			}
			return $plain;
		}
		if ( 0 === strpos( $stored, self::PREFIX_OPENSSL ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $stored, strlen( self::PREFIX_OPENSSL ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) <= 28 ) {
				return false;
			}
			$iv     = substr( $raw, 0, 12 );
			$tag    = substr( $raw, 12, 16 );
			$cipher = substr( $raw, 28 );
			return openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		}
		return false;
	}
}
