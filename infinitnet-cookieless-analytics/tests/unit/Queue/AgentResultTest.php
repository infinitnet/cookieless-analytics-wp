<?php
/**
 * Tests of the answer classification.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\AgentResult;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgentResultTest extends TestCase {

	private const NOW = 1800000000;

	/**
	 * @return iterable<string, array{0: HttpResponse, 1: string, 2: string}>
	 */
	public static function answers(): iterable {
		yield 'timeout' => array( HttpResponse::failure( HttpResponse::ERROR_TIMEOUT ), AgentResult::KIND_RETRY, 'timeout' );
		yield 'network' => array( HttpResponse::failure( HttpResponse::ERROR_NETWORK ), AgentResult::KIND_RETRY, 'network' );
		yield 'refused target' => array( HttpResponse::failure( HttpResponse::ERROR_TARGET ), AgentResult::KIND_NOT_CONFIGURED, 'target' );
		yield '500' => array( new HttpResponse( 500, array(), 'oops' ), AgentResult::KIND_RETRY, '500' );
		yield '503' => array( new HttpResponse( 503, array( 'retry-after' => '5' ), '' ), AgentResult::KIND_RETRY, '503' );
		yield '404 no detail' => array( new HttpResponse( 404, array(), '{}' ), AgentResult::KIND_CONFIG, '404' );
		yield '403 challenge' => array( new HttpResponse( 403, array(), '<html>' ), AgentResult::KIND_CONFIG, '403' );
		yield '401' => array( new HttpResponse( 401, array(), '' ), AgentResult::KIND_CONFIG, '401' );
		yield 'redirect' => array( new HttpResponse( 301, array( 'location' => 'https://other.example.com/' ), '' ), AgentResult::KIND_CONFIG, 'redirect' );
		yield 'unknown site' => array( new HttpResponse( 400, array(), '{"ok":false,"error":"unknown_site","message":"x"}' ), AgentResult::KIND_CONFIG, 'unknown_site' );
		yield 'site not allowed' => array( new HttpResponse( 400, array(), '{"ok":false,"error":"site_not_allowed"}' ), AgentResult::KIND_CONFIG, 'site_not_allowed' );
		yield 'invalid body' => array( new HttpResponse( 400, array(), '{"ok":false,"error":"invalid_body"}' ), AgentResult::KIND_INVALID, 'invalid_body' );
		yield '400 odd body' => array( new HttpResponse( 400, array(), '{"error":"<script>"}' ), AgentResult::KIND_INVALID, '400' );
		yield '200 not the engine' => array( new HttpResponse( 200, array(), '<html>ok</html>' ), AgentResult::KIND_RETRY, 'bad_answer' );
		yield '200 missing counts' => array( new HttpResponse( 200, array(), '{"ok":true,"data":{"accepted":1}}' ), AgentResult::KIND_RETRY, 'bad_answer' );
		yield '200 bad rejection' => array( new HttpResponse( 200, array(), '{"ok":true,"data":{"accepted":0,"duplicates":0,"rejected":[{"index":"0"}]}}' ), AgentResult::KIND_RETRY, 'bad_answer' );
		yield '418' => array( new HttpResponse( 418, array(), '' ), AgentResult::KIND_RETRY, '418' );
	}

	#[DataProvider( 'answers' )]
	public function test_sorts_answers( HttpResponse $response, string $kind, string $code ): void {
		$result = AgentResult::from_response( $response, 1, self::NOW );
		$this->assertSame( $kind, $result->kind );
		$this->assertSame( $code, $result->code );
		$this->assertFalse( $result->stored( 0 ) );
	}

	public function test_reads_per_item_results(): void {
		$body   = '{"ok":true,"data":{"accepted":2,"duplicates":1,"rejected":[{"index":3,"reason":"invalid_sid"},{"index":1,"reason":"unknown_order"},{"index":9,"reason":"invalid_ts"},{"index":2,"reason":"something_new"}]},"meta":{}}';
		$result = AgentResult::from_response( new HttpResponse( 200, array(), $body ), 5, self::NOW );

		$this->assertTrue( $result->is_ok() );
		$this->assertSame( 2, $result->accepted );
		$this->assertSame( 1, $result->duplicates );
		$this->assertSame(
			array(
				1 => 'unknown_order',
				2 => 'rejected',
				3 => 'invalid_sid',
			),
			$result->rejected
		);
		$this->assertTrue( $result->stored( 0 ) );
		$this->assertFalse( $result->stored( 1 ) );
		$this->assertTrue( $result->stored( 4 ) );
		$this->assertSame( 'invalid_sid', $result->rejection( 3 ) );
		$this->assertNull( $result->rejection( 4 ) );
		$this->assertFalse( $result->test_passed() );
		$this->assertSame( '', $result->code );
	}

	public function test_send_test_passes_only_on_reserved_name_at_index_zero(): void {
		$ok = static fn( string $rejected ): AgentResult => AgentResult::from_response( new HttpResponse( 200, array(), '{"ok":true,"data":{"accepted":0,"duplicates":0,"rejected":' . $rejected . '}}' ), 1, self::NOW );
		$this->assertTrue( $ok( '[{"index":0,"reason":"reserved_name"}]' )->test_passed() );
		$this->assertFalse( $ok( '[{"index":0,"reason":"invalid_name"}]' )->test_passed() );
		$this->assertFalse( $ok( '[]' )->test_passed() );
		$this->assertFalse( AgentResult::not_configured()->test_passed() );
	}

	public function test_rate_limit_is_never_shorter_than_one_second(): void {
		$result = AgentResult::from_response( new HttpResponse( 429, array( 'retry-after' => '0' ), '' ), 1, self::NOW );
		$this->assertSame( 1, $result->retry_after );
	}
}
