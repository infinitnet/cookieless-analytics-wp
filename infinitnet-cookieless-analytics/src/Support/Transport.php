<?php
/**
 * Sends one HTTP request.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * The network boundary. WpTransport sends through the WordPress HTTP API; tests use a recording fake.
 */
interface Transport {

	/**
	 * Sends a request.
	 *
	 * @param string               $url  Absolute URL.
	 * @param array<string, mixed> $args Arguments in the shape of `wp_remote_request()`.
	 * @return HttpResponse
	 */
	public function send( string $url, array $args ): HttpResponse;
}
