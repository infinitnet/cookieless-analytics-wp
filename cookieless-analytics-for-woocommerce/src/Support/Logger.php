<?php
/**
 * Debug log with redaction.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Writes to the WooCommerce logger (source `cookieless-analytics-for-woocommerce`) only while the debug log setting is on.
 * Keys, the proxy secret, session ids, order references and addresses never reach the log: context entries with
 * such names are dropped, and values of their form are masked in every message and context value.
 */
final class Logger {

	public const SOURCE = 'cookieless-analytics-for-woocommerce';

	/**
	 * Context keys that are never written.
	 */
	private const DENIED_KEYS = array( 'api_key', 'key', 'secret', 'proxy_secret', 'proxy_key', 'token', 'authorization', 'sid', 'oid', 'ip', 'client_ip', 'address', 'email', 'headers', 'cookie' );

	/**
	 * Value patterns that are masked, most specific first.
	 */
	private const MASKS = array(
		'/\b[a-z0-9]{8}\.[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/' => '[api key]',
		'/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/' => '[secret]',
		'/\b\d+\.[0-9a-f]{10}\b/'       => '[order ref]',
		'/\b[a-z0-9]{20}\b/'            => '[id]',
		'/\b(?:\d{1,3}\.){3}\d{1,3}\b/' => '[ip]',
	);

	/**
	 * Whether the debug log is on.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * Receives level, message and context.
	 *
	 * @var \Closure(string, string, array<string, mixed>): void
	 */
	private \Closure $sink;

	/**
	 * Constructor.
	 *
	 * @param bool          $enabled Whether the debug log is on.
	 * @param \Closure|null $sink    Receiver, for tests; defaults to the WooCommerce logger when it exists.
	 */
	public function __construct( bool $enabled, ?\Closure $sink = null ) {
		$this->enabled = $enabled;
		$this->sink    = $sink ?? static function ( string $level, string $message, array $context ): void {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->log( $level, $message, array_merge( $context, array( 'source' => self::SOURCE ) ) );
			}
		};
	}

	/**
	 * Logs a debug message.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function debug( string $message, array $context = array() ): void {
		$this->log( 'debug', $message, $context );
	}

	/**
	 * Logs a warning.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Logs an error.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	/**
	 * Logs one entry when the log is on.
	 *
	 * @param string               $level   Level.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		if ( ! $this->enabled ) {
			return;
		}
		( $this->sink )( $level, self::mask( $message ), self::redact( $context ) );
	}

	/**
	 * Masks secret looking values in a string.
	 *
	 * @param string $text Input.
	 * @return string
	 */
	public static function mask( string $text ): string {
		foreach ( self::MASKS as $pattern => $replacement ) {
			$text = (string) preg_replace( $pattern, $replacement, $text );
		}
		// IPv6 addresses: every run of hex digits and colons that is a valid address (a clock time is not).
		return (string) preg_replace_callback(
			'/(?<![0-9A-Za-z:.])[0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*(?![0-9A-Za-z:.])/',
			static fn( array $m ): string => false !== filter_var( $m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[ip]' : $m[0],
			$text
		);
	}

	/**
	 * Drops denied keys and masks values, recursively. Only scalars and arrays survive.
	 *
	 * @param array<mixed> $context Context.
	 * @return array<mixed>
	 */
	public static function redact( array $context ): array {
		$out = array();
		foreach ( $context as $key => $value ) {
			if ( is_string( $key ) && self::denied( $key ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$out[ $key ] = self::redact( $value );
			} elseif ( is_string( $value ) ) {
				$out[ $key ] = self::mask( $value );
			} elseif ( is_scalar( $value ) || null === $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Whether a context key names a secret or personal value.
	 *
	 * @param string $key Context key.
	 * @return bool
	 */
	private static function denied( string $key ): bool {
		$lower = strtolower( $key );
		foreach ( self::DENIED_KEYS as $denied ) {
			if ( $lower === $denied || str_ends_with( $lower, '_' . $denied ) || str_starts_with( $lower, $denied . '_' ) ) {
				return true;
			}
		}
		return false;
	}
}
