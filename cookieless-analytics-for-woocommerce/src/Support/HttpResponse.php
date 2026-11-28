<?php
/**
 * Result of one HTTP request.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Status, headers and body of an answer, or a transport error. It never holds request headers, so a secret sent
 * with the request cannot leak through it.
 */
final class HttpResponse {

	/** Transport error: the request timed out. */
	public const ERROR_TIMEOUT = 'timeout';

	/** Transport error: any other failure (DNS, connection, TLS). */
	public const ERROR_NETWORK = 'network';

	/** Request refused before sending: the target is not the configured origin and a constant path. */
	public const ERROR_TARGET = 'target';

	/**
	 * HTTP status, 0 when no answer arrived.
	 *
	 * @var int
	 */
	public readonly int $status;

	/**
	 * Response headers with lowercase names.
	 *
	 * @var array<string, string>
	 */
	public readonly array $headers;

	/**
	 * Response body, at most the size limit of the request.
	 *
	 * @var string
	 */
	public readonly string $body;

	/**
	 * Empty, or one of the ERROR_* constants.
	 *
	 * @var string
	 */
	public readonly string $error;

	/**
	 * Constructor.
	 *
	 * @param int                  $status  HTTP status, 0 for a transport error.
	 * @param array<string, mixed> $headers Response headers; names are lowercased, list values joined.
	 * @param string               $body    Response body.
	 * @param string               $error   Empty or an ERROR_* constant.
	 */
	public function __construct( int $status, array $headers = array(), string $body = '', string $error = '' ) {
		$clean = array();
		foreach ( $headers as $name => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_map( 'strval', $value ) );
			}
			if ( is_scalar( $value ) ) {
				$clean[ strtolower( (string) $name ) ] = (string) $value;
			}
		}
		$this->status  = $status;
		$this->headers = $clean;
		$this->body    = $body;
		$this->error   = $error;
	}

	/**
	 * A transport error.
	 *
	 * @param string $error One of the ERROR_* constants.
	 * @return self
	 */
	public static function failure( string $error ): self {
		return new self( 0, array(), '', $error );
	}

	/**
	 * Whether an answer with a 2xx status arrived.
	 *
	 * @return bool
	 */
	public function ok(): bool {
		return '' === $this->error && $this->status >= 200 && $this->status < 300;
	}

	/**
	 * One response header.
	 *
	 * @param string $name Header name, any case.
	 * @return string Empty when absent.
	 */
	public function header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}

	/**
	 * The body decoded as a JSON object.
	 *
	 * @return array<string, mixed>|null Null when the body is not a JSON object.
	 */
	public function json(): ?array {
		$data = json_decode( $this->body, true );
		return is_array( $data ) && ( array() === $data || ! array_is_list( $data ) ) ? $data : null;
	}

	/**
	 * Seconds to wait from `Retry-After`, as a delay in seconds or an HTTP date.
	 *
	 * @param int $now Current Unix time.
	 * @param int $max Largest delay honored; longer values are capped.
	 * @return int|null Null when the header is absent or unreadable.
	 */
	public function retry_after( int $now, int $max = 86400 ): ?int {
		$value = trim( $this->header( 'retry-after' ) );
		if ( '' === $value ) {
			return null;
		}
		if ( 1 === preg_match( '/^\d{1,10}$/D', $value ) ) {
			return min( (int) $value, $max );
		}
		$at = strtotime( $value );
		if ( false === $at || 1 !== preg_match( '/^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $value ) ) {
			return null;
		}
		return max( 0, min( $at - $now, $max ) );
	}
}
