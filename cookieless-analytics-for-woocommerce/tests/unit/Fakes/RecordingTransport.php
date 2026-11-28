<?php
/**
 * Transport that records requests and answers from a script.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes;

use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Transport;

final class RecordingTransport implements Transport {

	/** @var list<array{url: string, args: array<string, mixed>}> */
	public array $requests = array();

	/** @var list<HttpResponse> */
	public array $answers = array();

	public function send( string $url, array $args ): HttpResponse {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		return array_shift( $this->answers ) ?? new HttpResponse( 200, array(), '{}' );
	}
}
