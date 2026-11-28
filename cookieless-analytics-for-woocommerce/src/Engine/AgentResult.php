<?php
/**
 * Answer of one call of the keyed endpoint.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Engine;

use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;

/**
 * What one `POST agent/v1/events` call came back with, sorted into the cases the queue acts on:
 *
 * - KIND_OK: 200 with `{ ok: true, data: { accepted, duplicates, rejected: [{ index, reason }] } }`. Every item not
 *   in `rejected` was stored or was a duplicate.
 * - KIND_RATE_LIMITED: 429. `retry_after` holds the wait from `Retry-After` (60 seconds when absent).
 * - KIND_CONFIG: a configuration problem that a retry does not fix: 404 (wrong key, scope or site; the engine
 *   gives no detail), 400 `unknown_site` or `site_not_allowed`, 401 or 403 (a bot challenge or firewall in front
 *   of the engine), or a redirect (never followed, the key must not reach another host).
 * - KIND_INVALID: 400 `invalid_body` or another 400: the request itself is wrong; repeating it gives the same answer.
 * - KIND_RETRY: no answer (network error, timeout), 5xx, or an answer that is not the engine's (a 200 without the
 *   expected body, an unexpected status). The queue tries again later.
 * - KIND_NOT_CONFIGURED: nothing was sent: no engine origin or no usable API key.
 *
 * `code` is a short error code for the status panel (an HTTP status, a transport error or the engine's error
 * code). It never holds a request header or any part of the body sent.
 */
final class AgentResult {

	public const KIND_OK             = 'ok';
	public const KIND_RATE_LIMITED   = 'rate_limited';
	public const KIND_CONFIG         = 'config';
	public const KIND_INVALID        = 'invalid';
	public const KIND_RETRY          = 'retry';
	public const KIND_NOT_CONFIGURED = 'not_configured';

	/** Wait after a 429 without a readable `Retry-After`. */
	public const DEFAULT_RETRY_AFTER = 60;

	/** Longest `Retry-After` honored. */
	public const MAX_RETRY_AFTER = 3600;

	/** Per item reasons the engine documents (`src/core/agent-events.ts`). */
	public const REASONS = array(
		'invalid_name',
		'invalid_value',
		'invalid_currency',
		'invalid_id',
		'invalid_ts',
		'invalid_sid',
		'invalid_path',
		'reserved_name',
		'unknown_order',
		'refund_exceeds_order',
		'currency_mismatch',
	);

	/** Engine error codes of a 400 that mean the site setting is wrong. */
	private const CONFIG_CODES = array( 'unknown_site', 'site_not_allowed' );

	/**
	 * One of the KIND_* constants.
	 *
	 * @var string
	 */
	public readonly string $kind;

	/**
	 * HTTP status, 0 when nothing arrived or nothing was sent.
	 *
	 * @var int
	 */
	public readonly int $status;

	/**
	 * Short error code, empty for KIND_OK.
	 *
	 * @var string
	 */
	public readonly string $code;

	/**
	 * Seconds to wait before the next call, for KIND_RATE_LIMITED; null otherwise.
	 *
	 * @var int|null
	 */
	public readonly ?int $retry_after;

	/**
	 * Items stored.
	 *
	 * @var int
	 */
	public readonly int $accepted;

	/**
	 * Items that repeated a stored order, refund or void.
	 *
	 * @var int
	 */
	public readonly int $duplicates;

	/**
	 * Rejected items: index in the call => reason.
	 *
	 * @var array<int, string>
	 */
	public readonly array $rejected;

	/**
	 * Constructor.
	 *
	 * @param string             $kind        One of the KIND_* constants.
	 * @param int                $status      HTTP status.
	 * @param string             $code        Error code.
	 * @param int|null           $retry_after Wait in seconds.
	 * @param int                $accepted    Items stored.
	 * @param int                $duplicates  Duplicates.
	 * @param array<int, string> $rejected    Rejected items by index.
	 */
	public function __construct( string $kind, int $status = 0, string $code = '', ?int $retry_after = null, int $accepted = 0, int $duplicates = 0, array $rejected = array() ) {
		$this->kind        = $kind;
		$this->status      = $status;
		$this->code        = $code;
		$this->retry_after = $retry_after;
		$this->accepted    = $accepted;
		$this->duplicates  = $duplicates;
		$this->rejected    = $rejected;
	}

	/**
	 * Nothing was sent because the connection is not set up.
	 *
	 * @return self
	 */
	public static function not_configured(): self {
		return new self( self::KIND_NOT_CONFIGURED, 0, 'not_configured' );
	}

	/**
	 * Sorts an HTTP answer.
	 *
	 * @param HttpResponse $response Answer.
	 * @param int          $count    Items sent; rejections with an index outside the call are ignored.
	 * @param int          $now      Current time, for a `Retry-After` date.
	 * @return self
	 */
	public static function from_response( HttpResponse $response, int $count, int $now ): self {
		if ( '' !== $response->error ) {
			return new self( HttpResponse::ERROR_TARGET === $response->error ? self::KIND_NOT_CONFIGURED : self::KIND_RETRY, 0, $response->error );
		}
		$status = $response->status;
		$data   = $response->json();
		if ( 200 === $status ) {
			return self::parse_ok( $data, $count );
		}
		if ( 429 === $status ) {
			$wait = $response->retry_after( $now, self::MAX_RETRY_AFTER );
			return new self( self::KIND_RATE_LIMITED, 429, '429', null === $wait ? self::DEFAULT_RETRY_AFTER : max( 1, $wait ) );
		}
		if ( $status >= 300 && $status < 400 ) {
			return new self( self::KIND_CONFIG, $status, 'redirect' );
		}
		if ( 401 === $status || 403 === $status || 404 === $status ) {
			return new self( self::KIND_CONFIG, $status, (string) $status );
		}
		if ( 400 === $status ) {
			$error = is_array( $data ) && is_string( $data['error'] ?? null ) ? $data['error'] : '';
			$error = 1 === preg_match( '/^[a-z_]{1,40}$/D', $error ) ? $error : '400';
			return new self( in_array( $error, self::CONFIG_CODES, true ) ? self::KIND_CONFIG : self::KIND_INVALID, 400, $error );
		}
		return new self( self::KIND_RETRY, $status, (string) $status );
	}

	/**
	 * Reads a 200 answer.
	 *
	 * @param array<string, mixed>|null $data  Decoded body.
	 * @param int                       $count Items sent.
	 * @return self
	 */
	private static function parse_ok( ?array $data, int $count ): self {
		$inner = is_array( $data ) && true === ( $data['ok'] ?? null ) && is_array( $data['data'] ?? null ) ? $data['data'] : null;
		if ( null === $inner || ! is_int( $inner['accepted'] ?? null ) || ! is_int( $inner['duplicates'] ?? null ) || ! is_array( $inner['rejected'] ?? null ) ) {
			return new self( self::KIND_RETRY, 200, 'bad_answer' );
		}
		$rejected = array();
		foreach ( $inner['rejected'] as $entry ) {
			if ( ! is_array( $entry ) || ! is_int( $entry['index'] ?? null ) || ! is_string( $entry['reason'] ?? null ) ) {
				return new self( self::KIND_RETRY, 200, 'bad_answer' );
			}
			if ( $entry['index'] < 0 || $entry['index'] >= $count ) {
				continue;
			}
			// An unknown reason is kept as a generic code; it never holds more than the pattern allows.
			$reason                      = in_array( $entry['reason'], self::REASONS, true ) ? $entry['reason'] : 'rejected';
			$rejected[ $entry['index'] ] = $reason;
		}
		ksort( $rejected );
		return new self( self::KIND_OK, 200, '', null, max( 0, $inner['accepted'] ), max( 0, $inner['duplicates'] ), $rejected );
	}

	/**
	 * Whether the engine answered the call with per item results.
	 *
	 * @return bool
	 */
	public function is_ok(): bool {
		return self::KIND_OK === $this->kind;
	}

	/**
	 * Rejection reason of one item.
	 *
	 * @param int $index Index in the call.
	 * @return string|null Null when the item was stored or was a duplicate (or the call failed as a whole).
	 */
	public function rejection( int $index ): ?string {
		return $this->rejected[ $index ] ?? null;
	}

	/**
	 * Whether the item at an index was stored or was a duplicate.
	 *
	 * @param int $index Index in the call.
	 * @return bool
	 */
	public function stored( int $index ): bool {
		return $this->is_ok() && ! isset( $this->rejected[ $index ] );
	}

	/**
	 * Whether this is the answer the "Send test" call expects: the one test item rejected as `reserved_name`, which
	 * proves key, scope and site and stores nothing.
	 *
	 * @return bool
	 */
	public function test_passed(): bool {
		return $this->is_ok() && 'reserved_name' === $this->rejection( 0 );
	}
}
