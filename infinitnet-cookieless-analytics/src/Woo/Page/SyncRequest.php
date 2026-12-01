<?php
/**
 * One call of the sync endpoint, as plain values.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * The request facts the sync endpoint decides on. from_server() reads them from `$_SERVER` and the body.
 */
final class SyncRequest {

	/**
	 * HTTP method, upper case.
	 *
	 * @var string
	 */
	public readonly string $method;

	/**
	 * Body, at most one byte more than the limit (so an oversized body is recognized without reading it all).
	 *
	 * @var string
	 */
	public readonly string $body;

	/**
	 * `Origin` header; null when absent.
	 *
	 * @var string|null
	 */
	public readonly ?string $origin;

	/**
	 * `Sec-Fetch-Site` header; null when absent.
	 *
	 * @var string|null
	 */
	public readonly ?string $fetch_site;

	/**
	 * `User-Agent` header; empty when absent.
	 *
	 * @var string
	 */
	public readonly string $user_agent;

	/**
	 * Whether `Sec-GPC: 1` was sent.
	 *
	 * @var bool
	 */
	public readonly bool $gpc;

	/**
	 * Whether `DNT: 1` was sent.
	 *
	 * @var bool
	 */
	public readonly bool $dnt;

	/**
	 * Constructor.
	 *
	 * @param string      $method     HTTP method.
	 * @param string      $body       Body.
	 * @param string|null $origin     `Origin`.
	 * @param string|null $fetch_site `Sec-Fetch-Site`.
	 * @param string      $user_agent `User-Agent`.
	 * @param bool        $gpc        `Sec-GPC: 1`.
	 * @param bool        $dnt        `DNT: 1`.
	 */
	public function __construct( string $method, string $body, ?string $origin = null, ?string $fetch_site = null, string $user_agent = '', bool $gpc = false, bool $dnt = false ) {
		$this->method     = strtoupper( $method );
		$this->body       = $body;
		$this->origin     = $origin;
		$this->fetch_site = $fetch_site;
		$this->user_agent = $user_agent;
		$this->gpc        = $gpc;
		$this->dnt        = $dnt;
	}

	/**
	 * Reads a request.
	 *
	 * @param array<string, mixed> $server `$_SERVER`.
	 * @param string               $body   Body, read with a limit of `Limits::SYNC_BODY_MAX + 1` bytes.
	 * @return self
	 */
	public static function from_server( array $server, string $body ): self {
		$header = static function ( string $name ) use ( $server ): ?string {
			$value = $server[ $name ] ?? null;
			return is_string( $value ) ? trim( $value ) : null;
		};
		return new self(
			(string) ( $header( 'REQUEST_METHOD' ) ?? '' ),
			substr( $body, 0, Limits::SYNC_BODY_MAX + 1 ),
			$header( 'HTTP_ORIGIN' ),
			$header( 'HTTP_SEC_FETCH_SITE' ),
			(string) ( $header( 'HTTP_USER_AGENT' ) ?? '' ),
			'1' === $header( 'HTTP_SEC_GPC' ),
			'1' === $header( 'HTTP_DNT' )
		);
	}
}
