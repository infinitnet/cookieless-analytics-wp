<?php
/**
 * HTTP client rules.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;
use PHPUnit\Framework\TestCase;

final class HttpTest extends TestCase {

	private const ORIGIN = 'https://engine.example.com';

	public function test_get_uses_safe_request_arguments(): void {
		$transport = new RecordingTransport();
		$http      = new Http( $transport, '1.2.3' );
		$response  = $http->get( self::ORIGIN, '/_emdash/api/plugins/cookieless-analytics/proxy/check?k=abcdefghij0123456789', array( 'X-EC-Proxy-Key' => 'synthetic' ) );

		self::assertTrue( $response->ok() );
		self::assertCount( 1, $transport->requests );
		$request = $transport->requests[0];
		self::assertSame( 'https://engine.example.com/_emdash/api/plugins/cookieless-analytics/proxy/check?k=abcdefghij0123456789', $request['url'] );
		self::assertSame( 'GET', $request['args']['method'] );
		self::assertSame( 0, $request['args']['redirection'] );
		self::assertTrue( $request['args']['sslverify'] );
		self::assertSame( 'CookielessAnalyticsWP/1.2.3', $request['args']['user-agent'] );
		self::assertStringNotContainsString( 'WordPress', $request['args']['user-agent'] );
		self::assertSame( 262144, $request['args']['limit_response_size'] );
		self::assertSame( Http::TIMEOUT, $request['args']['timeout'] );
		self::assertSame( array(), $request['args']['cookies'] );
		self::assertSame( 'synthetic', $request['args']['headers']['X-EC-Proxy-Key'] );
		self::assertArrayNotHasKey( 'body', $request['args'] );
	}

	public function test_post_json_encodes_the_body(): void {
		$transport = new RecordingTransport();
		$http      = new Http( $transport, '1.0.0' );
		$http->post_json( self::ORIGIN, '/_emdash/api/plugins/cookieless-analytics/agent/v1/events', array( 'events' => array( array( 'name' => 'purchase', 'val' => 10.0, 'u' => '/a/b' ) ) ), array(), 99 );
		$args = $transport->requests[0]['args'];
		self::assertSame( 'POST', $args['method'] );
		self::assertSame( 'application/json', $args['headers']['Content-Type'] );
		self::assertSame( '{"events":[{"name":"purchase","val":10.0,"u":"/a/b"}]}', $args['body'] );
		self::assertSame( Http::MAX_TIMEOUT, $args['timeout'] );
	}

	public function test_refused_targets_never_reach_the_transport(): void {
		$transport = new RecordingTransport();
		$http      = new Http( $transport, '1.0.0' );
		$cases     = array(
			array( 'https://engine.example.com/', '/x' ),
			array( 'http://engine.example.com', '/x' ),
			array( 'http://127.0.0.1:8787', '/x' ),
			array( self::ORIGIN, 'x' ),
			array( self::ORIGIN, '//evil.example.com/x' ),
			array( self::ORIGIN, '/a/../b' ),
			array( self::ORIGIN, '/x#frag' ),
			array( self::ORIGIN, "/x\r\nHost: evil.example.com" ),
			array( self::ORIGIN, '@evil.example.com/x' ),
		);
		foreach ( $cases as $case ) {
			$response = $http->get( $case[0], $case[1] );
			self::assertSame( HttpResponse::ERROR_TARGET, $response->error, $case[0] . $case[1] );
			self::assertFalse( $response->ok() );
		}
		self::assertSame( array(), $transport->requests );
	}

	public function test_local_targets_need_the_local_switch(): void {
		$transport = new RecordingTransport();
		$http      = new Http( $transport, '1.0.0', true );
		self::assertSame( 'http://127.0.0.1:8787/_/e.js', $http->url( 'http://127.0.0.1:8787', '/_/e.js' ) );
		$http->get( 'http://127.0.0.1:8787', '/_/e.js' );
		self::assertCount( 1, $transport->requests );
	}

	public function test_transport_errors_pass_through(): void {
		$transport            = new RecordingTransport();
		$transport->answers[] = HttpResponse::failure( HttpResponse::ERROR_TIMEOUT );
		$response             = ( new Http( $transport, '1.0.0' ) )->get( self::ORIGIN, '/x' );
		self::assertSame( 0, $response->status );
		self::assertSame( HttpResponse::ERROR_TIMEOUT, $response->error );
	}
}
