<?php
/**
 * Tests of the keyed client and its answer handling.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\AgentClient;
use Infinitnet\CookielessAnalyticsWP\Engine\AgentResult;
use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;
use PHPUnit\Framework\TestCase;

final class AgentClientTest extends TestCase {

	public const KEY = 'abcd1234.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

	private RecordingTransport $transport;

	private Options $options;

	private FakeClock $clock;

	protected function setUp(): void {
		$this->transport = new RecordingTransport();
		$this->clock     = new FakeClock();
		$this->options   = self::options();
	}

	public static function options( string $site = 'shop', string $origin = 'https://engine.example.com', bool $key = true ): Options {
		$options = new Options( new ArrayOptionStore(), new Crypto( str_repeat( 'k', 32 ) ) );
		$options->update(
			array(
				'engine_url' => $origin,
				'site_id'    => $site,
			)
		);
		if ( $key ) {
			$options->set_api_key( self::KEY );
		}
		return $options;
	}

	private function client( ?Options $options = null ): AgentClient {
		return new AgentClient( new Http( $this->transport, '1.0.0' ), $options ?? $this->options, $this->clock );
	}

	public static function ok( int $accepted = 1, int $duplicates = 0, array $rejected = array() ): HttpResponse {
		return new HttpResponse(
			200,
			array( 'content-type' => 'application/json' ),
			(string) json_encode(
				array(
					'ok'   => true,
					'data' => array(
						'accepted'   => $accepted,
						'duplicates' => $duplicates,
						'rejected'   => $rejected,
					),
					'meta' => array( 'site' => 'shop' ),
				)
			)
		);
	}

	public function test_posts_to_the_fixed_target_with_the_key_header_and_site(): void {
		$this->transport->answers[] = self::ok();
		$result                     = $this->client()->send( array( array( 'name' => 'purchase', 'val' => 10.5 ) ) );

		$this->assertTrue( $result->is_ok() );
		$this->assertCount( 1, $this->transport->requests );
		$request = $this->transport->requests[0];
		$this->assertSame( 'https://engine.example.com' . Contract::AGENT_EVENTS_PATH, $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertTrue( $request['args']['sslverify'] );
		$this->assertSame( self::KEY, $request['args']['headers']['X-Api-Key'] );
		$this->assertSame( 'application/json', $request['args']['headers']['Content-Type'] );
		$this->assertLessThanOrEqual( AgentClient::TIMEOUT, $request['args']['timeout'] );
		$this->assertSame(
			array(
				'site'   => 'shop',
				'events' => array(
					array(
						'name' => 'purchase',
						'val'  => 10.5,
					),
				),
			),
			json_decode( $request['args']['body'], true )
		);
	}

	public function test_the_key_appears_only_in_its_header(): void {
		$this->transport->answers[] = new HttpResponse( 404, array(), '{}' );
		$result                     = $this->client()->send( array( array( 'name' => 'purchase' ) ) );
		$request                    = $this->transport->requests[0];

		$this->assertStringNotContainsString( self::KEY, $request['url'] );
		$this->assertStringNotContainsString( self::KEY, $request['args']['body'] );
		$this->assertStringNotContainsString( 'abcd1234', var_export( $result, true ) );
	}

	public function test_a_linked_host_sends_no_site(): void {
		$this->transport->answers[] = self::ok();
		$this->client( self::options( '' ) )->send( array( array( 'name' => 'purchase' ) ) );

		$this->assertArrayNotHasKey( 'site', json_decode( $this->transport->requests[0]['args']['body'], true ) );
	}

	public function test_nothing_is_sent_without_origin_or_key(): void {
		$this->assertSame( AgentResult::KIND_NOT_CONFIGURED, $this->client( self::options( 'shop', '', true ) )->send( array( array( 'name' => 'a' ) ) )->kind );
		$this->assertSame( AgentResult::KIND_NOT_CONFIGURED, $this->client( self::options( 'shop', 'https://engine.example.com', false ) )->send( array( array( 'name' => 'a' ) ) )->kind );
		$this->assertSame( array(), $this->transport->requests );
		$this->assertFalse( $this->client( self::options( 'shop', 'https://engine.example.com', false ) )->configured() );
		$this->assertTrue( $this->client()->configured() );
	}

	public function test_an_http_origin_is_never_a_target(): void {
		$options = new Options( new ArrayOptionStore(), new Crypto( str_repeat( 'k', 32 ) ) );
		$this->assertNotEmpty( $options->update( array( 'engine_url' => 'http://engine.example.com' ) ) );
		$options->set_api_key( self::KEY );

		$this->assertSame( AgentResult::KIND_NOT_CONFIGURED, $this->client( $options )->send( array( array( 'name' => 'a' ) ) )->kind );
		$this->assertSame( array(), $this->transport->requests );
	}

	/**
	 * @return iterable<string, array{0: int}>
	 */
	public static function bad_counts(): iterable {
		yield 'none' => array( 0 );
		yield 'twenty one' => array( 21 );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'bad_counts' )]
	public function test_refuses_calls_outside_one_to_twenty_events( int $count ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->client()->send( array_fill( 0, $count, array( 'name' => 'a' ) ) );
	}

	public function test_twenty_events_go_in_one_call(): void {
		$this->transport->answers[] = self::ok( 20 );
		$this->assertTrue( $this->client()->send( array_fill( 0, 20, array( 'name' => 'a' ) ) )->is_ok() );
		$this->assertCount( 20, json_decode( $this->transport->requests[0]['args']['body'], true )['events'] );
	}

	public function test_refuses_an_item_without_a_name(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->client()->send( array( array( 'val' => 1 ) ) );
	}

	public function test_send_test_uses_one_reserved_item_and_passes_on_reserved_name(): void {
		$this->transport->answers[] = self::ok(
			0,
			0,
			array(
				array(
					'index'  => 0,
					'reason' => 'reserved_name',
				),
			)
		);
		$result = $this->client()->send_test();

		$this->assertTrue( $result->test_passed() );
		$body = json_decode( $this->transport->requests[0]['args']['body'], true );
		$this->assertSame( array( array( 'name' => AgentClient::TEST_EVENT ) ), $body['events'] );
		$this->assertStringStartsWith( '_', AgentClient::TEST_EVENT );
	}

	public function test_send_test_fails_on_404_and_on_a_stored_item(): void {
		$this->transport->answers[] = new HttpResponse( 404, array(), '{}' );
		$this->transport->answers[] = self::ok( 1 );
		$this->assertFalse( $this->client()->send_test()->test_passed() );
		$this->assertFalse( $this->client()->send_test()->test_passed() );
	}

	public function test_rate_limit_honors_retry_after_seconds_and_dates(): void {
		$this->transport->answers[] = new HttpResponse( 429, array( 'Retry-After' => '17' ), '{"ok":false,"error":"rate_limited"}' );
		$this->transport->answers[] = new HttpResponse( 429, array( 'Retry-After' => gmdate( 'D, d M Y H:i:s', $this->clock->now() + 90 ) . ' GMT' ), '' );
		$this->transport->answers[] = new HttpResponse( 429, array(), '' );
		$this->transport->answers[] = new HttpResponse( 429, array( 'Retry-After' => '999999' ), '' );

		$first = $this->client()->send( array( array( 'name' => 'a' ) ) );
		$this->assertSame( AgentResult::KIND_RATE_LIMITED, $first->kind );
		$this->assertSame( 17, $first->retry_after );
		$this->assertSame( 90, $this->client()->send( array( array( 'name' => 'a' ) ) )->retry_after );
		$this->assertSame( AgentResult::DEFAULT_RETRY_AFTER, $this->client()->send( array( array( 'name' => 'a' ) ) )->retry_after );
		$this->assertSame( AgentResult::MAX_RETRY_AFTER, $this->client()->send( array( array( 'name' => 'a' ) ) )->retry_after );
	}
}
