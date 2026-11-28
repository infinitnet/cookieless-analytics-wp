<?php
/**
 * An answer of a proxy route.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * Status, headers and body for the browser, plus an internal outcome code for tests and the status note. The
 * outcome is never sent to the browser: the answer must not tell a caller which rule dropped its post.
 */
final class ProxyResponse {

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	public readonly int $status;

	/**
	 * Headers to send.
	 *
	 * @var array<string, string>
	 */
	public readonly array $headers;

	/**
	 * Body.
	 *
	 * @var string
	 */
	public readonly string $body;

	/**
	 * Internal outcome code.
	 *
	 * @var string
	 */
	public readonly string $outcome;

	/**
	 * Constructor.
	 *
	 * @param int                   $status  Status.
	 * @param array<string, string> $headers Headers.
	 * @param string                $body    Body.
	 * @param string                $outcome Internal outcome code.
	 */
	public function __construct( int $status, array $headers, string $body = '', string $outcome = '' ) {
		$this->status  = $status;
		$this->headers = $headers;
		$this->body    = $body;
		$this->outcome = $outcome;
	}

	/**
	 * One header, any case.
	 *
	 * @param string $name Name.
	 * @return string Empty when absent.
	 */
	public function header( string $name ): string {
		foreach ( $this->headers as $key => $value ) {
			if ( 0 === strcasecmp( $key, $name ) ) {
				return $value;
			}
		}
		return '';
	}
}
