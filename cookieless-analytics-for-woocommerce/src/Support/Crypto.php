<?php
/**
 * Encryption of stored secrets and random values.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Encrypts the API key and the proxy secret before they are stored as options, with `sodium_crypto_secretbox`
 * (XSalsa20-Poly1305) under a key derived from the site's salts. WordPress ships a polyfill for the sodium
 * functions, so they exist on every supported site. This protects a database dump; it does not protect against
 * someone who can read `wp-config.php`. When the salts change, decrypt() fails and the settings page asks for
 * the secret again.
 *
 * Stored form: `cawp1:` followed by base64 of nonce and box.
 */
final class Crypto {

	private const PREFIX  = 'cawp1:';
	private const CONTEXT = 'cawp secretbox v1';

	/**
	 * Derived 32 byte key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Constructor.
	 *
	 * @param string $material Key material, at least 32 bytes; the site's salts in production.
	 * @throws \InvalidArgumentException When the material is too short.
	 */
	public function __construct( string $material ) {
		if ( strlen( $material ) < 32 ) {
			throw new \InvalidArgumentException( 'Key material must be at least 32 bytes.' );
		}
		$this->key = hash_hmac( 'sha256', self::CONTEXT, $material, true );
	}

	/**
	 * Builds the instance from the site's salts. Call it after `plugins_loaded`, when `wp_salt()` exists.
	 *
	 * @return self
	 */
	public static function from_salts(): self {
		return new self( wp_salt( 'auth' ) . "\n" . wp_salt( 'secure_auth' ) );
	}

	/**
	 * Whether the sodium functions exist.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' );
	}

	/**
	 * Encrypts a value.
	 *
	 * @param string $plain Plain text.
	 * @return string Stored form.
	 * @throws \RuntimeException When the sodium functions are missing.
	 */
	public function encrypt( string $plain ): string {
		if ( ! self::available() ) {
			throw new \RuntimeException( 'sodium_crypto_secretbox is not available.' );
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, $this->key );
		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage encoding of a binary ciphertext.
	}

	/**
	 * Decrypts a stored value.
	 *
	 * @param string $stored Stored form.
	 * @return string|null Null when the value is malformed, was changed, or was encrypted under other salts.
	 */
	public function decrypt( string $stored ): ?string {
		if ( ! self::available() || ! str_starts_with( $stored, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage encoding of a binary ciphertext.
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $plain ) ? $plain : null;
	}

	/**
	 * A random secret as lowercase hex.
	 *
	 * @param int $bytes Random bytes; the result has twice as many characters.
	 * @return string
	 */
	public static function random_hex( int $bytes = 32 ): string {
		return bin2hex( random_bytes( max( 1, $bytes ) ) );
	}
}
