<?php
/**
 * HTTP client for the engine.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Every request the plugin makes goes through this class. It only sends to a validated origin plus a constant
 * path, never follows a redirect (a key must never reach another host), verifies TLS, uses short timeouts, caps
 * the response size and names the plugin in the user agent. Request headers are passed to the transport and
 * kept nowhere else.
 */
final class Http {

	/** Default timeout in seconds. */
	public const TIMEOUT = 8;

	/** Longest timeout a caller may ask for. */
	public const MAX_TIMEOUT = 15;

	private const PATH_RE = '/^\/[A-Za-z0-9._~\-\/]{0,200}(\?[A-Za-z0-9._~\-=&%]{0,300})?$/D';

	/**
	 * Network boundary.
	 *
	 * @var Transport
	 */
	private Transport $transport;

	/**
	 * User agent of every request.
	 *
	 * @var string
	 */
	private string $user_agent;

	/**
	 * Whether local targets (loopback, private) are allowed.
	 *
	 * @var bool
	 */
	private bool $allow_local;

	/**
	 * Largest response body read, in bytes.
	 *
	 * @var int
	 */
	private int $max_body;

	/**
	 * Constructor.
	 *
	 * @param Transport $transport   Network boundary.
	 * @param string    $version     Plugin version for the user agent.
	 * @param bool      $allow_local Whether local targets are allowed (environment type `local`).
	 * @param int       $max_body    Response size limit in bytes.
	 */
	public function __construct( Transport $transport, string $version, bool $allow_local = false, int $max_body = 262144 ) {
		$this->transport   = $transport;
		$this->user_agent  = 'CookielessAnalyticsWP/' . $version;
		$this->allow_local = $allow_local;
		$this->max_body    = $max_body;
	}

	/**
	 * Sends a GET request.
	 *
	 * @param string                $origin  Engine origin.
	 * @param string                $path    Constant path, optionally with a query.
	 * @param array<string, string> $headers Extra request headers.
	 * @param int                   $timeout Timeout in seconds.
	 * @return HttpResponse
	 */
	public function get( string $origin, string $path, array $headers = array(), int $timeout = self::TIMEOUT ): HttpResponse {
		return $this->request( 'GET', $origin, $path, $headers, null, $timeout );
	}

	/**
	 * Sends a POST request.
	 *
	 * @param string                $origin  Engine origin.
	 * @param string                $path    Constant path.
	 * @param string                $body    Request body.
	 * @param array<string, string> $headers Extra request headers, including the content type.
	 * @param int                   $timeout Timeout in seconds.
	 * @return HttpResponse
	 */
	public function post( string $origin, string $path, string $body, array $headers = array(), int $timeout = self::TIMEOUT ): HttpResponse {
		return $this->request( 'POST', $origin, $path, $headers, $body, $timeout );
	}

	/**
	 * Sends a POST request with a JSON body.
	 *
	 * @param string                $origin  Engine origin.
	 * @param string                $path    Constant path.
	 * @param array<mixed>          $data    Data to encode.
	 * @param array<string, string> $headers Extra request headers.
	 * @param int                   $timeout Timeout in seconds.
	 * @return HttpResponse
	 */
	public function post_json( string $origin, string $path, array $data, array $headers = array(), int $timeout = self::TIMEOUT ): HttpResponse {
		$body = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- runs without WordPress in unit tests; failure is handled below.
		if ( false === $body ) {
			return HttpResponse::failure( HttpResponse::ERROR_TARGET );
		}
		return $this->post( $origin, $path, $body, array_merge( array( 'Content-Type' => 'application/json' ), $headers ), $timeout );
	}

	/**
	 * The URL a request would go to.
	 *
	 * @param string $origin Engine origin.
	 * @param string $path   Constant path.
	 * @return string Empty when the origin or the path is refused.
	 */
	public function url( string $origin, string $path ): string {
		if ( ! Origin::is_valid( $origin, $this->allow_local ) ) {
			return '';
		}
		if ( 1 !== preg_match( self::PATH_RE, $path ) || str_contains( $path, '//' ) || str_contains( $path, '/..' ) ) {
			return '';
		}
		return $origin . $path;
	}

	/**
	 * Builds and sends one request.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $origin  Engine origin.
	 * @param string                $path    Constant path.
	 * @param array<string, string> $headers Extra headers.
	 * @param string|null           $body    Body or null.
	 * @param int                   $timeout Timeout in seconds.
	 * @return HttpResponse
	 */
	private function request( string $method, string $origin, string $path, array $headers, ?string $body, int $timeout ): HttpResponse {
		$url = $this->url( $origin, $path );
		if ( '' === $url ) {
			return HttpResponse::failure( HttpResponse::ERROR_TARGET );
		}
		$args = array(
			'method'              => $method,
			'timeout'             => max( 1, min( $timeout, self::MAX_TIMEOUT ) ),
			'redirection'         => 0,
			'sslverify'           => true,
			'httpversion'         => '1.1',
			'user-agent'          => $this->user_agent,
			'limit_response_size' => $this->max_body,
			'reject_unsafe_urls'  => false,
			'cookies'             => array(),
			'headers'             => array_merge( array( 'Accept' => 'application/json' ), $headers ),
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		return $this->transport->send( $url, $args );
	}
}
