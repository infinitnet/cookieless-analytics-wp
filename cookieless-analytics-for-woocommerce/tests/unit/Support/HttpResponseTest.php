<?php
/**
 * HTTP answer helpers.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use PHPUnit\Framework\TestCase;

final class HttpResponseTest extends TestCase {

	private const NOW = 1800000000;

	public function test_status_headers_and_json(): void {
		$response = new HttpResponse(
			200,
			array(
				'Content-Type' => 'application/json',
				'Set-Cookie'   => array( 'a=1', 'b=2' ),
				'X-Object'     => new \stdClass(),
			),
			'{"accepted":1,"rejected":[]}'
		);
		self::assertTrue( $response->ok() );
		self::assertSame( 'application/json', $response->header( 'content-type' ) );
		self::assertSame( 'a=1, b=2', $response->header( 'SET-COOKIE' ) );
		self::assertSame( '', $response->header( 'x-object' ) );
		self::assertSame(
			array(
				'accepted' => 1,
				'rejected' => array(),
			),
			$response->json()
		);
		self::assertNull( ( new HttpResponse( 200, array(), '[1]' ) )->json() );
		self::assertNull( ( new HttpResponse( 200, array(), 'nope' ) )->json() );
		self::assertFalse( ( new HttpResponse( 302 ) )->ok() );
		self::assertFalse( ( new HttpResponse( 503 ) )->ok() );
	}

	public function test_retry_after(): void {
		$at = static fn( string $value ): HttpResponse => new HttpResponse( 429, array( 'Retry-After' => $value ) );
		self::assertSame( 30, $at( '30' )->retry_after( self::NOW ) );
		self::assertSame( 0, $at( '0' )->retry_after( self::NOW ) );
		self::assertSame( 86400, $at( '999999' )->retry_after( self::NOW ) );
		self::assertSame( 3600, $at( '7200' )->retry_after( self::NOW, 3600 ) );
		self::assertSame( 120, $at( gmdate( 'D, d M Y H:i:s', self::NOW + 120 ) . ' GMT' )->retry_after( self::NOW ) );
		self::assertSame( 0, $at( gmdate( 'D, d M Y H:i:s', self::NOW - 120 ) . ' GMT' )->retry_after( self::NOW ) );
		self::assertNull( $at( 'soon' )->retry_after( self::NOW ) );
		self::assertNull( $at( '-5' )->retry_after( self::NOW ) );
		self::assertNull( $at( 'tomorrow' )->retry_after( self::NOW ) );
		self::assertNull( ( new HttpResponse( 429 ) )->retry_after( self::NOW ) );
	}
}
