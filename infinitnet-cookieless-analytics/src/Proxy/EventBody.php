<?php
/**
 * Rebuilds the body of a proxied browser post from validated fields.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * The browser's post is never forwarded as received. It is decoded, every field the engine reads is checked
 * against the engine's own rules (type, range, length, character set) and the engine receives a new JSON text
 * made of the checked fields only. Unknown fields, revenue fields (the plugin never sends revenue from the
 * browser) and anything that fails a check are dropped; a post without a valid envelope is not forwarded.
 */
final class EventBody {

	/** Event names the engine reserves for its own events, with the one property each carries. */
	private const RESERVED = array(
		'_outbound' => 'url',
		'_download' => 'file',
		'_form'     => 'form',
	);

	/** Longest URL or path. */
	private const MAX_URL = 2048;

	/** Most properties of an event. */
	private const MAX_PROPS = 10;

	/** Longest string property value. */
	private const MAX_VALUE = 128;

	/** Largest engaged time in milliseconds the plugin passes on; the engine applies its own setting. */
	private const MAX_ENGAGED = 86400000;

	/**
	 * The checked body as JSON, or null when the post is not a valid envelope.
	 *
	 * @param string $raw      Body as received.
	 * @param string $site_key Configured client site key.
	 * @return string|null
	 */
	public static function clean( string $raw, string $site_key ): ?string {
		$data = json_decode( $raw, true, 16 );
		if ( ! is_array( $data ) || array_is_list( $data ) || 1 !== ( $data['v'] ?? null ) ) {
			return null;
		}
		$key = $data['k'] ?? null;
		if ( ! is_string( $key ) || $key !== $site_key || ! Limits::is_site_key( $key ) ) {
			return null;
		}
		$type = $data['t'] ?? null;
		$out  = array(
			'v' => 1,
			't' => $type,
			'k' => $key,
		);
		if ( isset( $data['sid'] ) ) {
			if ( ! self::is_token( $data['sid'], 20 ) ) {
				return null;
			}
			$out['sid'] = $data['sid'];
		}
		if ( 0 === ( $data['n'] ?? null ) || 1 === ( $data['n'] ?? null ) ) {
			$out['n'] = $data['n'];
		}
		$fields = match ( $type ) {
			'pv'    => self::page_view( $data ),
			'en'    => self::engagement( $data ),
			'ev'    => self::event( $data ),
			default => null,
		};
		if ( null === $fields ) {
			return null;
		}
		return self::encode( array_merge( $out, $fields ) );
	}

	/**
	 * Fields of a page view.
	 *
	 * @param array<mixed> $data Decoded body.
	 * @return array<string, mixed>|null
	 */
	private static function page_view( array $data ): ?array {
		if ( ! self::is_token( $data['h'] ?? null, 12 ) || ! self::is_path( $data['u'] ?? null ) ) {
			return null;
		}
		$out = array(
			'h' => $data['h'],
			'u' => $data['u'],
		);
		if ( array_key_exists( 'r', $data ) ) {
			if ( ! self::is_referrer( $data['r'] ) ) {
				return null;
			}
			if ( '' !== $data['r'] ) {
				$out['r'] = $data['r'];
			}
		}
		if ( array_key_exists( 'w', $data ) ) {
			if ( ! self::is_int( $data['w'], 0, 100000 ) ) {
				return null;
			}
			$out['w'] = $data['w'];
		}
		if ( self::is_int( $data['nt'] ?? null, 0, 2 ) ) {
			$out['nt'] = $data['nt'];
		}
		return $out;
	}

	/**
	 * Fields of an engagement update.
	 *
	 * @param array<mixed> $data Decoded body.
	 * @return array<string, mixed>|null
	 */
	private static function engagement( array $data ): ?array {
		$duration = $data['d'] ?? null;
		if ( ! self::is_token( $data['h'] ?? null, 12 ) || ! ( is_int( $duration ) || is_float( $duration ) ) || ! is_finite( (float) $duration ) || $duration < 0 ) {
			return null;
		}
		$out = array(
			'h' => $data['h'],
			'd' => $duration,
		);
		if ( array_key_exists( 's', $data ) ) {
			if ( ! self::is_int( $data['s'], 0, 100 ) ) {
				return null;
			}
			$out['s'] = $data['s'];
		}
		if ( self::is_int( $data['e'] ?? null, 1, self::MAX_ENGAGED ) ) {
			$out['e'] = $data['e'];
		}
		if ( 0 === ( $data['i'] ?? null ) || 1 === ( $data['i'] ?? null ) ) {
			$out['i'] = $data['i'];
		}
		if ( self::is_int( $data['x'] ?? null, 0, 2 ) ) {
			$out['x'] = $data['x'];
		}
		return $out;
	}

	/**
	 * Fields of a custom or built-in event. Revenue fields are dropped.
	 *
	 * @param array<mixed> $data Decoded body.
	 * @return array<string, mixed>|null
	 */
	private static function event( array $data ): ?array {
		$name = $data['name'] ?? null;
		if ( ! is_string( $name ) || 1 !== preg_match( '/^[A-Za-z0-9_.:\- ]{1,64}$/D', $name ) ) {
			return null;
		}
		$reserved = isset( self::RESERVED[ $name ] );
		if ( str_starts_with( $name, '_' ) && ! $reserved ) {
			return null;
		}
		$out = array( 'name' => $name );
		if ( array_key_exists( 'h', $data ) ) {
			if ( ! self::is_token( $data['h'], 12 ) ) {
				return null;
			}
			$out['h'] = $data['h'];
		}
		if ( array_key_exists( 'u', $data ) ) {
			if ( ! self::is_path( $data['u'] ) ) {
				return null;
			}
			$out['u'] = $data['u'];
		}
		$props = self::props( $data['p'] ?? null, $reserved ? self::RESERVED[ $name ] : null );
		if ( array() !== $props ) {
			$out['p'] = $props;
		}
		return $out;
	}

	/**
	 * Checked properties: at most ten, keys of 1 to 32 letters, digits and underscores, values a short string
	 * without control characters, a finite number or a boolean. A reserved event keeps only its one property.
	 *
	 * @param mixed       $value Decoded `p`.
	 * @param string|null $only  The one allowed key of a reserved event.
	 * @return array<string, bool|int|float|string>
	 */
	private static function props( mixed $value, ?string $only ): array {
		$out = array();
		if ( ! is_array( $value ) || array_is_list( $value ) ) {
			return $out;
		}
		foreach ( $value as $name => $item ) {
			if ( count( $out ) >= self::MAX_PROPS ) {
				break;
			}
			$name = (string) $name;
			if ( null !== $only ? $name !== $only : 1 !== preg_match( '/^[A-Za-z0-9_]{1,32}$/D', $name ) ) {
				continue;
			}
			if ( is_string( $item ) ) {
				$item = self::text( $item );
				if ( '' !== $item && strlen( $item ) <= self::MAX_VALUE ) {
					$out[ $name ] = $item;
				}
			} elseif ( is_bool( $item ) || is_int( $item ) || ( is_float( $item ) && is_finite( $item ) ) ) {
				$out[ $name ] = $item;
			}
		}
		return $out;
	}

	/**
	 * A text value cleaned with WordPress's text sanitizer, then kept only when it has no control character.
	 *
	 * @param string $value Value.
	 * @return string Empty when the value is not usable.
	 */
	private static function text( string $value ): string {
		if ( 1 === preg_match( '/[\x00-\x1f\x7f]/', $value ) ) {
			return '';
		}
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $value ) : $value;
	}

	/**
	 * Whether a value is a lowercase letters and digits token of the given length.
	 *
	 * @param mixed $value  Value.
	 * @param int   $length Exact length.
	 * @return bool
	 */
	private static function is_token( mixed $value, int $length ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9]{' . $length . '}$/D', $value );
	}

	/**
	 * Whether a value is an integer in a range.
	 *
	 * @param mixed $value Value.
	 * @param int   $min   Smallest.
	 * @param int   $max   Largest.
	 * @return bool
	 */
	private static function is_int( mixed $value, int $min, int $max ): bool {
		return is_int( $value ) && $value >= $min && $value <= $max;
	}

	/**
	 * Whether a value is a path of this site with an optional query. Browsers send `location.pathname` and
	 * `location.search`, which are percent-encoded, so only URL characters are accepted: letters, digits and
	 * `-._~!$&()*+,;=:@/?%`, with every `%` followed by two hexadecimal digits. Markup characters, quotes, spaces
	 * and backslashes are never part of such a value, so a path that holds one is rejected, not repaired.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_path( mixed $value ): bool {
		return is_string( $value )
			&& str_starts_with( $value, '/' )
			&& ! str_starts_with( $value, '//' )
			&& strlen( $value ) <= self::MAX_URL
			&& self::is_url_text( $value );
	}

	/**
	 * Whether a value is an empty referrer or an absolute http or https URL made of URL characters only.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_referrer( mixed $value ): bool {
		if ( '' === $value ) {
			return true;
		}
		return is_string( $value )
			&& strlen( $value ) <= self::MAX_URL
			&& 1 === preg_match( '#^https?://#i', $value )
			&& false !== filter_var( $value, FILTER_VALIDATE_URL )
			&& self::is_url_text( $value );
	}

	/**
	 * Whether a text holds URL characters only (RFC 3986 without `#`, `[`, `]` and `'`), valid percent escapes, and
	 * is not changed by sanitize_text_field() (which strips tags and control characters).
	 *
	 * @param string $value Text.
	 * @return bool
	 */
	private static function is_url_text( string $value ): bool {
		if ( 1 !== preg_match( '/^[A-Za-z0-9\-._~!$&()*+,;=:@\/?%]+$/D', $value ) ) {
			return false;
		}
		if ( preg_match_all( '/%/', $value ) !== preg_match_all( '/%[0-9A-Fa-f]{2}/', $value ) ) {
			return false;
		}
		return ! function_exists( 'sanitize_text_field' ) || sanitize_text_field( $value ) === $value;
	}

	/**
	 * Encodes the checked fields.
	 *
	 * @param array<string, mixed> $fields Checked fields.
	 * @return string|null
	 */
	private static function encode( array $fields ): ?string {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$json  = function_exists( 'wp_json_encode' ) ? wp_json_encode( $fields, $flags ) : json_encode( $fields, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the unit tests run without WordPress.
		return is_string( $json ) && strlen( $json ) <= Limits::PROXY_BODY_MAX ? $json : null;
	}
}
