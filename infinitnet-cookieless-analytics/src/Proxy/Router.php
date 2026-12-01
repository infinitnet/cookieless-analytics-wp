<?php
/**
 * Routes the event path at the site's origin root to the proxy.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * The page script posts to `collectPath` (default `/_/e`) at the root of the origin it was loaded from. On a site
 * at the root of its domain the web server already hands that unknown path to WordPress: the front controller rule
 * WordPress writes for pretty permalinks on Apache (`.htaccess`), and the usual `try_files ... /index.php` of nginx,
 * route every path that is not a file to `index.php`. So no rewrite rule and no `.htaccess` edit is needed: the
 * router answers the path on `init` at priority 0, before WordPress parses the request into a query, renders a
 * template or starts a session, and ends the request there.
 *
 * Only `POST` and `OPTIONS` of exactly `collectPath` are taken, and only while the proxy is the chosen tag source
 * (so pages and scripts cached before a switch get a cheap 204 instead of a rendered 404). Every other request
 * continues untouched. A subdirectory install never receives the path (ProxyConfig::SUBDIRECTORY); a server that
 * does not pass the path to PHP answers it itself, and the site has to keep the direct or edge rule mode.
 */
final class Router {

	/**
	 * Reads the event path cheaply: `fn(): ?array{0: \Closure(): EventRoute, 1: string}` (a factory of the route
	 * and the collect path), null while the proxy is not chosen. The route itself is built only for a match.
	 *
	 * @var \Closure
	 */
	private \Closure $route;

	/**
	 * Sends an answer and ends the request: `fn( ProxyResponse $response, ?\Closure $after ): void`.
	 *
	 * @var \Closure
	 */
	private \Closure $emit;

	/**
	 * Constructor.
	 *
	 * @param \Closure      $route Builds the route, see the property.
	 * @param \Closure|null $emit  Sends the answer; defaults to emit() and ends the request.
	 */
	public function __construct( \Closure $route, ?\Closure $emit = null ) {
		$this->route = $route;
		$this->emit  = $emit ?? static function ( ProxyResponse $response, ?\Closure $after ): void {
			self::emit( $response, $after );
			exit;
		};
	}

	/**
	 * Whether a request is for the event path.
	 *
	 * @param string $method       Request method.
	 * @param string $path         Request path, without query.
	 * @param string $collect_path Discovered `collectPath`.
	 * @return bool
	 */
	public static function matches( string $method, string $path, string $collect_path ): bool {
		return '' !== $collect_path && str_starts_with( $collect_path, '/' ) && in_array( strtoupper( $method ), array( 'POST', 'OPTIONS' ), true ) && $path === $collect_path;
	}

	/**
	 * Hook callback of `init` (priority 0): answers the event path and ends the request, or returns.
	 */
	public function maybe_handle(): void {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- compared against fixed values only.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '';
		if ( 'POST' !== $method && 'OPTIONS' !== $method ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? stripslashes( $_SERVER['REQUEST_URI'] ) : '';
		// phpcs:enable
		$this->handle( ProxyRequest::path_of( $uri ), static fn(): ProxyRequest => ProxyRequest::from_globals(), $method );
	}

	/**
	 * Answers a request when it is for the event path.
	 *
	 * @param string   $path    Request path.
	 * @param \Closure $request Builds the request: `fn(): ProxyRequest`.
	 * @param string   $method  Request method.
	 * @return bool Whether the request was answered.
	 */
	public function handle( string $path, \Closure $request, string $method ): bool {
		$built = ( $this->route )();
		if ( ! is_array( $built ) || ! self::matches( $method, $path, (string) $built[1] ) ) {
			return false;
		}
		list( $response, $after ) = ( $built[0] )()->handle( $request() );
		( $this->emit )( $response, $after );
		return true;
	}

	/**
	 * Sends an answer, then runs the work that follows it (an engagement update is forwarded after the browser
	 * got its 204).
	 *
	 * @param ProxyResponse $response Answer.
	 * @param \Closure|null $after    Work after the answer.
	 */
	public static function emit( ProxyResponse $response, ?\Closure $after ): void {
		if ( ! headers_sent() ) {
			header_remove( 'Set-Cookie' );
			header_remove( 'X-Pingback' );
			status_header( $response->status );
			foreach ( $response->headers as $name => $value ) {
				header( $name . ': ' . $value, true );
			}
			if ( null !== $after ) {
				header( 'Content-Length: 0', true );
				header( 'Connection: close', true );
			}
		}
		if ( '' !== $response->body ) {
			echo $response->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- proxy answers carry no body; kept for completeness.
		}
		if ( null === $after ) {
			return;
		}
		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			while ( ob_get_level() > 0 ) {
				ob_end_flush();
			}
			flush();
		}
		$after();
	}
}
