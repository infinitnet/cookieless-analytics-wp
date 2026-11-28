<?php
/**
 * Validation of the engine origin.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * The engine origin is the one host the plugin sends requests to. It is checked on save and again before every
 * request: `https`, a host name or a public address, an optional port, no user info, no path, no query, no
 * fragment. Loopback, private and reserved addresses, `localhost` and single label host names are refused unless
 * local targets are allowed (environment type `local`, used by the test harness with a mock engine); only then
 * is plain `http` accepted, and only for such a local target.
 *
 * Host names are not resolved here, so a public name that resolves to a private address is not caught.
 */
final class Origin {

	private const LABEL_RE = '/^(?!-)[a-z0-9-]{1,63}(?<!-)$/D';

	/**
	 * Normalizes an origin: lowercase scheme and host, default port removed, no trailing slash.
	 *
	 * @param string $url         Input, for example `https://engine.example.com/`.
	 * @param bool   $allow_local Whether loopback, private and single label targets are allowed.
	 * @return string The origin, or an empty string when the input is not acceptable.
	 */
	public static function normalize( string $url, bool $allow_local = false ): string {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > 300 || 1 === preg_match( '/[\s\x00-\x1F\x7F\\\\]/', $url ) ) {
			return '';
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress in unit tests; the result is checked field by field.
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return '';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		if ( isset( $parts['path'] ) && '' !== $parts['path'] && '/' !== $parts['path'] ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$local  = self::is_local_host( $host );
		if ( null === $local ) {
			return '';
		}
		if ( $local && ! $allow_local ) {
			return '';
		}
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $local ) ) {
			return '';
		}
		$port = '';
		if ( isset( $parts['port'] ) ) {
			$number = (int) $parts['port'];
			if ( $number < 1 || $number > 65535 ) {
				return '';
			}
			if ( ! ( ( 'https' === $scheme && 443 === $number ) || ( 'http' === $scheme && 80 === $number ) ) ) {
				$port = ':' . $number;
			}
		}
		return $scheme . '://' . $host . $port;
	}

	/**
	 * Whether a value is already a normalized origin under the same rule.
	 *
	 * @param string $origin      Candidate.
	 * @param bool   $allow_local Whether local targets are allowed.
	 * @return bool
	 */
	public static function is_valid( string $origin, bool $allow_local = false ): bool {
		return '' !== $origin && self::normalize( $origin, $allow_local ) === $origin;
	}

	/**
	 * Classifies a host.
	 *
	 * @param string $host Lowercase host from parse_url(), IPv6 literals in brackets.
	 * @return bool|null True for a local target, false for a public one, null for an invalid host.
	 */
	private static function is_local_host( string $host ): ?bool {
		if ( str_starts_with( $host, '[' ) ) {
			if ( ! str_ends_with( $host, ']' ) ) {
				return null;
			}
			$ip = substr( $host, 1, -1 );
			if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}
			return self::is_local_ip( $ip );
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return self::is_local_ip( $host );
		}
		if ( 1 === preg_match( '/^[0-9.]+$/D', $host ) ) {
			// Digits and dots that are not a valid IPv4 address (short or octal forms) are refused outright.
			return null;
		}
		$name   = rtrim( $host, '.' );
		$labels = explode( '.', $name );
		if ( strlen( $name ) > 253 ) {
			return null;
		}
		foreach ( $labels as $label ) {
			if ( 1 !== preg_match( self::LABEL_RE, $label ) ) {
				return null;
			}
		}
		if ( $name !== $host ) {
			// A trailing dot is valid DNS but gives a second spelling of the same origin.
			return null;
		}
		return 1 === count( $labels ) || 'localhost' === end( $labels );
	}

	/**
	 * Whether an address is loopback, private, link local, unspecified or otherwise reserved.
	 *
	 * @param string $ip Valid IPv4 or IPv6 address.
	 * @return bool
	 */
	public static function is_local_ip( string $ip ): bool {
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}
}
