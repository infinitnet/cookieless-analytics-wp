<?php
/**
 * Limits and value patterns of the engine, and the plugin's own limits derived from them.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Engine;

/**
 * One place for every number and pattern the plugin shares with the engine. Engine sources: `src/contract.ts`
 * (`SID_RE`), `src/core/ids.ts` (event names, property rules), `src/core/currency.ts` (value and order id),
 * `src/keys/token.ts` (API key), `src/keys/proxy-secret.ts` (proxy secret), `src/multisite/registry.ts` (site id
 * and site key), `src/agent/schemas.ts` (events per call).
 */
final class Limits {

	/** Events in one call of the keyed endpoint. */
	public const MAX_EVENTS_PER_CALL = 20;

	/** Calls of the keyed endpoint in one queue run. */
	public const MAX_CALLS_PER_RUN = 10;

	/** `purchase_item` events that ride with one purchase (20 per call minus the purchase). */
	public const MAX_LINE_ITEMS = 19;

	/** Properties per event. */
	public const MAX_PROPS = 10;

	/** Length of a string property value, counted in UTF-16 code units like the engine. */
	public const MAX_PROP_STRING = 128;

	/** Length of an event name. */
	public const MAX_EVENT_NAME = 64;

	/** Length of an order reference. */
	public const MAX_OID = 64;

	/** Largest order value. */
	public const MAX_VALUE = 1000000000;

	/** Engine default of keyed calls per minute per key (`agentRateLimitPerMinute`). */
	public const AGENT_RATE_PER_MINUTE = 60;

	/** A session id taken from a page is an alias that expires after one day. */
	public const SESSION_ID_TTL = 86400;

	/** Corrections of a reported order are sent at most this long after the first report. */
	public const CORRECTION_WINDOW = 518400;

	/** A failing queue row is given up after this long. */
	public const RETRY_GIVE_UP = 604800;

	/** Sent queue rows are deleted after this long. */
	public const SENT_ROW_TTL = 2592000;

	/** Failed queue rows are deleted after this long. */
	public const FAILED_ROW_TTL = 7776000;

	/** Entries in a visitor's session queue. */
	public const SESSION_QUEUE_MAX = 20;

	/** Age after which a session queue entry is dropped. */
	public const SESSION_QUEUE_TTL = 1800;

	/** Calls of the sync endpoint per minute and session. */
	public const SYNC_CALLS_PER_MINUTE = 30;

	/** Body size of a sync call. */
	public const SYNC_BODY_MAX = 1024;

	/** Body size of a proxied browser post. */
	public const PROXY_BODY_MAX = 8192;

	/** Response size read from the engine. */
	public const RESPONSE_MAX = 262144;

	public const SID_RE          = '/^[a-z0-9]{20}$/D';
	public const SITE_KEY_RE     = '/^[a-z0-9]{20}$/D';
	public const SITE_ID_RE      = '/^[a-z0-9-]{1,32}$/D';
	public const API_KEY_RE      = '/^[a-z0-9]{8}\.[A-Za-z0-9_-]{43}$/D';
	public const PROXY_SECRET_RE = '/^[A-Za-z0-9_-]{43}$/D';
	public const EVENT_NAME_RE   = '/^[A-Za-z0-9_.:\- ]{1,64}$/D';
	public const PROP_KEY_RE     = '/^[A-Za-z0-9_]{1,32}$/D';
	public const OID_RE          = '/^[A-Za-z0-9_.:\-]{1,64}$/D';
	public const CURRENCY_RE     = '/^[A-Z]{3}$/D';
	public const COUNTRY_RE      = '/^[A-Z]{2}$/D';

	/**
	 * Control characters the engine refuses in strings.
	 */
	private const CONTROL_RE = '/[\x00-\x1F\x7F]/';

	/**
	 * Whether a value is a page session id.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_sid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::SID_RE, $value );
	}

	/**
	 * Whether a value is a client site key.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_site_key( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::SITE_KEY_RE, $value );
	}

	/**
	 * Whether a value is an engine site id.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_site_id( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::SITE_ID_RE, $value );
	}

	/**
	 * Whether a value has the form of an API key, `<8 characters>.<43 characters>`.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_api_key( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::API_KEY_RE, $value );
	}

	/**
	 * Whether a value has the form of a site's proxy secret, 43 base64url characters.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_proxy_secret( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::PROXY_SECRET_RE, $value );
	}

	/**
	 * Whether a value is a custom event name. A leading underscore is reserved for the engine's own events.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_event_name( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::EVENT_NAME_RE, $value ) && ! str_starts_with( $value, '_' );
	}

	/**
	 * Whether a value is a property key.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_prop_key( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::PROP_KEY_RE, $value );
	}

	/**
	 * Whether a value is an order reference the engine accepts.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_oid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::OID_RE, $value );
	}

	/**
	 * Whether a value has the form of a currency code. The engine also checks its own currency list.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_currency( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::CURRENCY_RE, $value );
	}

	/**
	 * Whether a value is a country code the engine stores (two capital letters, not `XX`).
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_country( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::COUNTRY_RE, $value ) && 'XX' !== $value;
	}

	/**
	 * Whether a value is a valid order value.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public static function is_value( mixed $value ): bool {
		if ( is_int( $value ) ) {
			$value = (float) $value;
		}
		return is_float( $value ) && is_finite( $value ) && $value >= 0 && $value <= self::MAX_VALUE;
	}

	/**
	 * Length of a string in UTF-16 code units, the unit JavaScript's `length` counts.
	 *
	 * @param string $value Valid UTF-8.
	 * @return int
	 */
	public static function utf16_length( string $value ): int {
		$chars = preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			return strlen( $value );
		}
		$units = 0;
		foreach ( $chars as $char ) {
			$units += strlen( $char ) > 3 ? 2 : 1;
		}
		return $units;
	}

	/**
	 * Cuts a string to at most `$max` UTF-16 code units without splitting a character, after removing control
	 * characters and surrounding white space. Invalid UTF-8 gives an empty string.
	 *
	 * @param string $value Input.
	 * @param int    $max   Limit in UTF-16 code units.
	 * @return string
	 */
	public static function cut( string $value, int $max = self::MAX_PROP_STRING ): string {
		$value = (string) preg_replace( self::CONTROL_RE, ' ', $value );
		$value = trim( $value );
		$chars = preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			return '';
		}
		$out   = '';
		$units = 0;
		foreach ( $chars as $char ) {
			$size = strlen( $char ) > 3 ? 2 : 1;
			if ( $units + $size > $max ) {
				break;
			}
			$out   .= $char;
			$units += $size;
		}
		return rtrim( $out );
	}

	/**
	 * Cleans an event property map the way the engine expects it: at most 10 entries in input order, keys that
	 * match the key pattern, values that are a string (cut to 128 code units, not dropped), a finite number or a
	 * boolean. Everything else is left out. An empty string after cutting is left out too.
	 *
	 * @param array<mixed, mixed> $props Raw properties.
	 * @return array<string, string|int|float|bool>
	 */
	public static function clean_props( array $props ): array {
		$out = array();
		foreach ( $props as $key => $value ) {
			if ( count( $out ) >= self::MAX_PROPS ) {
				break;
			}
			// PHP turns numeric string keys into integers; the engine sees them as strings.
			if ( ! self::is_prop_key( (string) $key ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$value = self::cut( $value );
				if ( '' === $value ) {
					continue;
				}
			} elseif ( is_float( $value ) ) {
				if ( ! is_finite( $value ) ) {
					continue;
				}
			} elseif ( ! is_int( $value ) && ! is_bool( $value ) ) {
				continue;
			}
			$out[ (string) $key ] = $value;
		}
		return $out;
	}
}
