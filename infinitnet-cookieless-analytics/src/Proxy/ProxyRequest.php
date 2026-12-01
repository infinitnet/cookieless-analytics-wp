<?php
/**
 * The browser request the proxy answers.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * Method, path, headers (lowercase names), the connection address and a body reader with a size limit. Built from
 * the PHP globals by from_globals(); tests build it directly.
 */
final class ProxyRequest {

	/**
	 * HTTP method, uppercase.
	 *
	 * @var string
	 */
	public readonly string $method;

	/**
	 * Path of the request URI, without the query.
	 *
	 * @var string
	 */
	public readonly string $path;

	/**
	 * Request headers, lowercase names.
	 *
	 * @var array<string, string>
	 */
	public readonly array $headers;

	/**
	 * `REMOTE_ADDR`.
	 *
	 * @var string
	 */
	public readonly string $remote;

	/**
	 * Reads at most the given number of bytes of the body.
	 *
	 * @var \Closure(int): string
	 */
	private \Closure $reader;

	/**
	 * Constructor.
	 *
	 * @param string                $method  Method.
	 * @param string                $path    Path.
	 * @param array<string, string> $headers Headers, any case.
	 * @param string                $remote  `REMOTE_ADDR`.
	 * @param \Closure|string       $body    Body, or a reader `fn( int $max ): string`.
	 */
	public function __construct( string $method, string $path, array $headers, string $remote, \Closure|string $body = '' ) {
		$clean = array();
		foreach ( $headers as $name => $value ) {
			if ( is_string( $value ) ) {
				$clean[ strtolower( (string) $name ) ] = $value;
			}
		}
		$this->method  = strtoupper( $method );
		$this->path    = $path;
		$this->headers = $clean;
		$this->remote  = $remote;
		$this->reader  = is_string( $body ) ? static fn( int $max ): string => substr( $body, 0, $max ) : $body;
	}

	/**
	 * One header, empty when absent.
	 *
	 * @param string $name Header name, any case.
	 * @return string
	 */
	public function header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}

	/**
	 * Whether a header was sent.
	 *
	 * @param string $name Header name, any case.
	 * @return bool
	 */
	public function has( string $name ): bool {
		return array_key_exists( strtolower( $name ), $this->headers );
	}

	/**
	 * Reads the body up to a limit.
	 *
	 * @param int $max Most bytes.
	 * @return string
	 */
	public function body( int $max ): string {
		return ( $this->reader )( $max );
	}

	/**
	 * The current request. WordPress adds slashes to `$_SERVER` (wp_magic_quotes()) before `init`, so the values
	 * are unslashed here. Only the variables the proxy reads are taken: header values go through
	 * sanitize_text_field(), the request URI loses control characters, the address must be a valid IP address.
	 * The body is read with a size limit and is rebuilt from checked fields before it is forwarded
	 * (see EventBody); nothing from this request is written to the database or printed on a page.
	 *
	 * @return self
	 */
	public static function from_globals(): self {
		$server = array();
		foreach ( $_SERVER as $key => $raw ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is unslashed and sanitized by its key below.
			if ( ! is_string( $key ) || ! is_string( $raw ) ) {
				continue;
			}
			$value = wp_unslash( $raw );
			if ( str_starts_with( $key, 'HTTP_' ) || 'CONTENT_TYPE' === $key || 'CONTENT_LENGTH' === $key ) {
				$server[ $key ] = sanitize_text_field( $value );
			} elseif ( 'REQUEST_METHOD' === $key ) {
				$server[ $key ] = strtoupper( sanitize_key( $value ) );
			} elseif ( 'REQUEST_URI' === $key ) {
				$server[ $key ] = (string) preg_replace( '/[\x00-\x1f\x7f]/', '', $value );
			} elseif ( 'REMOTE_ADDR' === $key ) {
				$server[ $key ] = false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
			}
		}
		return self::from_server(
			$server,
			false,
			static function ( int $max ): string {
				$read = file_get_contents( 'php://input', false, null, 0, max( 0, $max ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the request body, read with a size limit.
				return is_string( $read ) ? $read : '';
			}
		);
	}

	/**
	 * A request from a `$_SERVER` style array.
	 *
	 * @param array<mixed> $server  Server variables.
	 * @param bool         $slashed Whether WordPress added slashes to the values (they are removed).
	 * @param \Closure     $reader  Body reader `fn( int $max ): string`.
	 * @return self
	 */
	public static function from_server( array $server, bool $slashed, \Closure $reader ): self {
		$read    = static fn( mixed $value ): string => is_string( $value ) ? ( $slashed ? stripslashes( $value ) : $value ) : '';
		$headers = array();
		foreach ( $server as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) ) {
				continue;
			}
			if ( str_starts_with( $key, 'HTTP_' ) ) {
				$headers[ strtolower( str_replace( '_', '-', substr( $key, 5 ) ) ) ] = $read( $value );
			} elseif ( 'CONTENT_TYPE' === $key || 'CONTENT_LENGTH' === $key ) {
				$headers[ strtolower( str_replace( '_', '-', $key ) ) ] = $read( $value );
			}
		}
		$uri    = $read( $server['REQUEST_URI'] ?? '' );
		$method = $read( $server['REQUEST_METHOD'] ?? '' );
		return new self( '' === $method ? 'GET' : $method, self::path_of( '' === $uri ? '/' : $uri ), $headers, $read( $server['REMOTE_ADDR'] ?? '' ), $reader );
	}

	/**
	 * Path of a request URI.
	 *
	 * @param string $uri Request URI.
	 * @return string
	 */
	public static function path_of( string $uri ): string {
		$cut = strcspn( $uri, '?#' );
		return substr( $uri, 0, $cut );
	}
}
