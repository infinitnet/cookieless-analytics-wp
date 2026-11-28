<?php
/**
 * Transport through the WordPress HTTP API.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Sends with `wp_remote_request()`, so `pre_http_request` and `http_api_debug` work as usual. A `WP_Error` becomes
 * a transport error code; its message is dropped because it can repeat the request URL.
 */
final class WpTransport implements Transport {

	/**
	 * Sends a request.
	 *
	 * @param string               $url  Absolute URL.
	 * @param array<string, mixed> $args Arguments of `wp_remote_request()`.
	 * @return HttpResponse
	 */
	public function send( string $url, array $args ): HttpResponse {
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$text = strtolower( $response->get_error_message() );
			return HttpResponse::failure( str_contains( $text, 'timed out' ) || str_contains( $text, 'curl error 28' ) ? HttpResponse::ERROR_TIMEOUT : HttpResponse::ERROR_NETWORK );
		}
		$headers = wp_remote_retrieve_headers( $response );
		$list    = array();
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$list = (array) $headers->getAll();
		} elseif ( is_array( $headers ) ) {
			$list = $headers;
		}
		return new HttpResponse( (int) wp_remote_retrieve_response_code( $response ), $list, (string) wp_remote_retrieve_body( $response ) );
	}
}
