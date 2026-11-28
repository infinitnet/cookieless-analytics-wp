<?php
/**
 * The visitor's address for a proxied post.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * Derives the one address the proxy forwards in `X-EC-Client-IP`, with a trusted proxy model:
 *
 * - By default the address is `REMOTE_ADDR`, the connection WordPress itself sees.
 * - A header such as `CF-Connecting-IP` or `X-Forwarded-For` is read only when the operator named it and listed the
 *   trusted proxy ranges, and `REMOTE_ADDR` is inside one of them. A list header is read from the right: hops inside
 *   the trusted ranges are skipped, the first address outside them is the visitor. A hop that cannot be read ends
 *   the walk without an address, because nothing left of it can be trusted.
 * - The result is one plain address, as engine 1.4.0 accepts it (`forwardedFacts()` in `src/core/recorder.ts`): at
 *   most 45 characters of hex digits, colons and dots. A list, brackets, a port and an IPv6 zone id are never
 *   forwarded. An IPv4-mapped IPv6 address is forwarded as its IPv4 address, so a mapped loopback address is
 *   refused like the plain one. Loopback and unspecified addresses are refused: the engine drops them, and
 *   forwarding the proxy's own address would merge every visitor into one.
 *
 * There is no fallback: when no address can be derived, the post is not forwarded.
 */
final class ClientAddress {

	/** Longest address text the engine accepts. */
	public const MAX_LENGTH = 45;

	/** Most hops read from a list header. */
	public const MAX_HOPS = 20;

	/** Longest header value read. */
	public const MAX_HEADER = 1024;

	/** Reasons of derive(). */
	public const OK          = '';
	public const BAD_REMOTE  = 'bad_remote';
	public const NO_HEADER   = 'no_header';
	public const BAD_HEADER  = 'bad_header';
	public const NOT_VISITOR = 'not_visitor';

	/**
	 * Canonical form of one plain address: lowercase, shortest IPv6 text, an IPv4-mapped IPv6 address as IPv4.
	 *
	 * @param string $value Candidate; brackets, ports, zone ids and lists are refused.
	 * @return string Empty when the value is not exactly one address.
	 */
	public static function normalize( string $value ): string {
		if ( '' === $value || strlen( $value ) > self::MAX_LENGTH || 1 !== preg_match( '/^[0-9A-Fa-f:.]+$/D', $value ) ) {
			return '';
		}
		if ( false !== filter_var( $value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$packed = inet_pton( $value );
			return false === $packed ? '' : (string) inet_ntop( $packed );
		}
		if ( false === filter_var( $value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return '';
		}
		$packed = inet_pton( $value );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return '';
		}
		// ::ffff:a.b.c.d in either notation stands for the IPv4 address.
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}
		// inet_ntop() prints the deprecated IPv4-compatible form (::a.b.c.d) with a dotted tail, which the engine
		// only reads after the mapped prefix; the same address in hex groups is accepted.
		if ( str_repeat( "\0", 12 ) === substr( $packed, 0, 12 ) ) {
			$words = unpack( 'n2', substr( $packed, 12 ) );
			$high  = is_array( $words ) ? (int) $words[1] : 0;
			$low   = is_array( $words ) ? (int) $words[2] : 0;
			return '::' . ( 0 === $high ? ( 0 === $low ? '' : dechex( $low ) ) : dechex( $high ) . ':' . dechex( $low ) );
		}
		return strtolower( (string) inet_ntop( $packed ) );
	}

	/**
	 * Reads one hop of a forwarding header: a plain address, `[v6]`, `[v6]:port`, `v4:port`, optionally in double
	 * quotes (the `Forwarded` header quotes IPv6). Obfuscated identifiers (`_hidden`, `unknown`) and zone ids are
	 * refused.
	 *
	 * @param string $entry Raw hop.
	 * @return string Canonical address, empty when the hop is not one address.
	 */
	public static function parse_hop( string $entry ): string {
		$entry = trim( $entry );
		if ( strlen( $entry ) > 2 && '"' === $entry[0] && '"' === substr( $entry, -1 ) ) {
			$entry = substr( $entry, 1, -1 );
		}
		if ( '' === $entry || strlen( $entry ) > 64 ) {
			return '';
		}
		if ( '[' === $entry[0] ) {
			if ( 1 !== preg_match( '/^\[([0-9A-Fa-f:.]+)\](?::\d{1,5})?$/D', $entry, $m ) ) {
				return '';
			}
			return str_contains( $m[1], ':' ) ? self::normalize( $m[1] ) : '';
		}
		if ( 1 === preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/D', $entry, $m ) ) {
			return self::normalize( $m[1] );
		}
		return self::normalize( $entry );
	}

	/**
	 * Whether an address can be a visitor: not loopback (127.0.0.0/8, ::1) and not unspecified (0.0.0.0, ::).
	 * Private addresses are accepted, as the engine does: visitors of an intranet site have them.
	 *
	 * @param string $ip Canonical address from normalize().
	 * @return bool
	 */
	public static function is_visitor( string $ip ): bool {
		if ( '' === $ip || '0.0.0.0' === $ip || '::' === $ip || '::1' === $ip ) {
			return false;
		}
		return ! self::in_range( $ip, '127.0.0.0/8' );
	}

	/**
	 * Whether an address lies in a range.
	 *
	 * @param string $ip   Canonical address.
	 * @param string $cidr Range `address/bits`, as Options stores it.
	 * @return bool
	 */
	public static function in_range( string $ip, string $cidr ): bool {
		$parts = explode( '/', $cidr );
		if ( 2 !== count( $parts ) || 1 !== preg_match( '/^\d{1,3}$/D', $parts[1] ) ) {
			return false;
		}
		$base = self::normalize( $parts[0] );
		if ( '' === $base || '' === $ip ) {
			return false;
		}
		$net  = inet_pton( $base );
		$addr = inet_pton( $ip );
		if ( false === $net || false === $addr || strlen( $net ) !== strlen( $addr ) ) {
			return false;
		}
		$bits = (int) $parts[1];
		if ( $bits > strlen( $net ) * 8 ) {
			return false;
		}
		$whole = intdiv( $bits, 8 );
		if ( substr( $net, 0, $whole ) !== substr( $addr, 0, $whole ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $net[ $whole ] ) & $mask ) === ( ord( $addr[ $whole ] ) & $mask );
	}

	/**
	 * Whether an address lies in any of the ranges.
	 *
	 * @param string   $ip     Canonical address.
	 * @param string[] $ranges Ranges.
	 * @return bool
	 */
	public static function in_ranges( string $ip, array $ranges ): bool {
		foreach ( $ranges as $range ) {
			if ( is_string( $range ) && self::in_range( $ip, $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Derives the visitor's address.
	 *
	 * @param string                $remote    `REMOTE_ADDR`.
	 * @param array<string, string> $headers   Request headers, lowercase names.
	 * @param string                $ip_header Trusted address header (lowercase), empty for none.
	 * @param string[]              $trusted   Trusted proxy ranges.
	 * @return array{ip: string, trusted: bool, reason: string} The address (empty when none), whether `REMOTE_ADDR`
	 *                                                          is a trusted proxy, and a reason code when empty.
	 */
	public static function derive( string $remote, array $headers, string $ip_header, array $trusted ): array {
		$remote = self::normalize( trim( $remote ) );
		if ( '' === $remote ) {
			return self::result( '', false, self::BAD_REMOTE );
		}
		$is_trusted = '' !== $ip_header && array() !== $trusted && self::in_ranges( $remote, $trusted );
		if ( ! $is_trusted ) {
			// A header the visitor can set is never read from an untrusted connection.
			return self::is_visitor( $remote ) ? self::result( $remote, false, self::OK ) : self::result( '', false, self::NOT_VISITOR );
		}
		$value = trim( (string) ( $headers[ $ip_header ] ?? '' ) );
		if ( '' === $value ) {
			return self::result( '', true, self::NO_HEADER );
		}
		if ( strlen( $value ) > self::MAX_HEADER ) {
			return self::result( '', true, self::BAD_HEADER );
		}
		$hops = 'forwarded' === $ip_header ? self::forwarded_hops( $value ) : explode( ',', $value );
		if ( null === $hops || array() === $hops || count( $hops ) > self::MAX_HOPS ) {
			return self::result( '', true, self::BAD_HEADER );
		}
		$client = '';
		for ( $i = count( $hops ) - 1; $i >= 0; $i-- ) {
			$hop = self::parse_hop( (string) $hops[ $i ] );
			if ( '' === $hop ) {
				return self::result( '', true, self::BAD_HEADER );
			}
			$client = $hop;
			if ( ! self::in_ranges( $hop, $trusted ) ) {
				break;
			}
		}
		return self::is_visitor( $client ) ? self::result( $client, true, self::OK ) : self::result( '', true, self::NOT_VISITOR );
	}

	/**
	 * The `for=` values of an RFC 7239 `Forwarded` header, in order.
	 *
	 * @param string $value Header value.
	 * @return list<string>|null Null when an element has no `for=`.
	 */
	private static function forwarded_hops( string $value ): ?array {
		$out = array();
		foreach ( explode( ',', $value ) as $element ) {
			$found = null;
			foreach ( explode( ';', $element ) as $pair ) {
				$pair = trim( $pair );
				if ( 0 === strncasecmp( $pair, 'for=', 4 ) ) {
					$found = substr( $pair, 4 );
				}
			}
			if ( null === $found ) {
				return null;
			}
			$out[] = $found;
		}
		return $out;
	}

	/**
	 * Result of derive().
	 *
	 * @param string $ip      Address or empty.
	 * @param bool   $trusted Whether REMOTE_ADDR is a trusted proxy.
	 * @param string $reason  Reason code.
	 * @return array{ip: string, trusted: bool, reason: string}
	 */
	private static function result( string $ip, bool $trusted, string $reason ): array {
		return array(
			'ip'      => $ip,
			'trusted' => $trusted,
			'reason'  => $reason,
		);
	}

	/**
	 * The visitor's country from a trusted edge header: two capital letters, not `XX`.
	 *
	 * @param string $value Header value.
	 * @return string Empty when the value is not a country code.
	 */
	public static function country( string $value ): string {
		$value = strtoupper( trim( $value ) );
		return 1 === preg_match( '/^[A-Z]{2}$/D', $value ) && 'XX' !== $value ? $value : '';
	}
}
