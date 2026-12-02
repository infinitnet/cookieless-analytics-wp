<?php
/**
 * The sync endpoint: checks, session id, objection flag, queue hand out and acknowledgment.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SessionQueue;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SyncEndpoint;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SyncRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyncEndpointTest extends TestCase {

	private const NOW    = 1800000000;
	private const SID    = 'abcdefghij0123456789';
	private const SITE   = 'https://shop.example.com';
	private const UA     = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';
	private const ID_ONE = '00000001';

	private ArraySession $session;

	private SessionQueue $queue;

	private int $next = 0;

	protected function setUp(): void {
		$this->session = new ArraySession();
		$this->queue   = new SessionQueue( $this->session, fn(): string => sprintf( '%08x', ++$this->next ) );
	}

	private static function request( string $body, array $over = array() ): SyncRequest {
		return new SyncRequest(
			$over['method'] ?? 'POST',
			$body,
			array_key_exists( 'origin', $over ) ? $over['origin'] : self::SITE,
			array_key_exists( 'site', $over ) ? $over['site'] : 'same-origin',
			$over['ua'] ?? self::UA,
			$over['gpc'] ?? false,
			$over['dnt'] ?? false
		);
	}

	private function call( SyncRequest $request, bool $allowed = true, ?ArraySession $session = null ): array {
		$session = $session ?? $this->session;
		return SyncEndpoint::handle( $request, $session, $session === $this->session ? $this->queue : new SessionQueue( $session ), $allowed, self::SITE, self::NOW, true );
	}

	private function record(): Attribution {
		return Attribution::from_session( $this->session );
	}

	public function test_sid_is_stored_with_the_signals(): void {
		$result = $this->call( self::request( '{"s":"' . self::SID . '"}', array( 'gpc' => true, 'dnt' => true ) ) );
		self::assertTrue( $result['write'] );
		self::assertSame( array(), $result['body'] );
		self::assertSame(
			array( 'sid' => self::SID, 'sid_at' => self::NOW, 'off' => false, 'gpc' => true, 'dnt' => true, 'at' => self::NOW ),
			$this->record()->to_array()
		);
	}

	public function test_objection_flag_drops_sid_and_waiting_events(): void {
		$this->call( self::request( '{"s":"' . self::SID . '"}' ) );
		$this->queue->add( array( array( 'add_to_cart', array( 'qty' => 1 ) ) ), self::NOW );
		$result = $this->call( self::request( '{"o":1}' ) );
		self::assertSame( array(), $result['body'], 'nothing is handed out to a page that sends nothing' );
		self::assertSame( '', $this->record()->sid );
		self::assertTrue( $this->record()->off );
		self::assertSame( array(), $this->queue->peek( self::NOW ) );
		self::assertSame( true, $this->call( self::request( '{"o":true}' ) )['write'] );
		self::assertTrue( $this->record()->off );
	}

	public function test_objection_wins_over_a_sid_in_the_same_body(): void {
		$this->call( self::request( '{"o":1,"s":"' . self::SID . '"}' ) );
		self::assertSame( '', $this->record()->sid );
		self::assertTrue( $this->record()->off );
	}

	public function test_empty_body_records_signals_and_keeps_the_reported_state(): void {
		$this->call( self::request( '{"s":"' . self::SID . '"}' ) );
		$this->call( self::request( '{}', array( 'gpc' => true ) ) );
		self::assertSame( self::SID, $this->record()->sid );
		self::assertFalse( $this->record()->off );
		self::assertTrue( $this->record()->gpc );
	}

	public function test_invalid_sid_is_ignored(): void {
		$this->call( self::request( '{"s":"ABCDEFGHIJ0123456789"}' ) );
		self::assertSame( '', $this->record()->sid );
		self::assertNull( $this->record()->off, 'an invalid id reports no state' );
	}

	public function test_waiting_events_are_handed_out_until_acknowledged(): void {
		$this->queue->add( array( array( 'add_to_cart', array( 'id' => 12, 'qty' => 1 ) ), array( 'apply_coupon', array() ) ), self::NOW );
		$this->session->save();
		$expected = array(
			'e' => array(
				array( '00000001', 'add_to_cart', array( 'id' => 12, 'qty' => 1 ) ),
				array( '00000002', 'apply_coupon', array() ),
			),
		);
		self::assertSame( $expected, $this->call( self::request( '{"s":"' . self::SID . '"}' ) )['body'] );
		self::assertSame( $expected, $this->call( self::request( '{"s":"' . self::SID . '"}' ) )['body'], 'not acknowledged yet: handed out again' );
		$ack = $this->call( self::request( '{"a":["00000001"]}' ) );
		self::assertSame( array(), $ack['body'], 'an acknowledgment gets no events' );
		self::assertTrue( $ack['write'] );
		self::assertSame( array( '00000002' ), array_column( $this->queue->peek( self::NOW ), 'i' ) );
	}

	public function test_acknowledgment_ignores_invalid_ids_and_caps_the_list(): void {
		$events = array();
		for ( $i = 0; $i < 22; $i++ ) {
			$events[] = array( 'e' . $i, array() );
		}
		$this->queue->add( $events, self::NOW );
		$this->session->save();
		$ids = array();
		for ( $i = 3; $i <= 24; $i++ ) {
			$ids[] = sprintf( '%08x', $i );
		}
		$this->call( self::request( (string) json_encode( array( 'a' => array_merge( array( 'XYZ', 5, "00000003\n" ), $ids ) ) ) ) );
		// 20 entries were kept (3 to 22); the first 20 ids of the list are taken: the three invalid ones and 17 valid.
		self::assertCount( 3, $this->queue->peek( self::NOW ) );
	}

	public function test_body_checks(): void {
		foreach ( array( 'not json', '[1,2]', '"text"', '5' ) as $body ) {
			$result = $this->call( self::request( $body ) );
			self::assertSame( array(), $result['body'], $body );
			self::assertTrue( $result['write'], 'the call still counts: ' . $body );
			self::assertNull( $this->session->get( Attribution::KEY ), $body );
		}
		$body = '{"s":"' . self::SID . '","x":"';
		$body = $body . str_repeat( 'a', 1025 - strlen( $body ) - 2 ) . '"}';
		self::assertSame( 1025, strlen( $body ) );
		$result = $this->call( self::request( $body ) );
		self::assertFalse( $result['write'], 'a body over 1 KB is refused before anything is written' );
		self::assertNull( $this->session->get( Attribution::KEY ) );
		self::assertTrue( $this->call( self::request( '[]' ) )['write'], 'an empty list counts as an empty object' );
	}

	public function test_body_of_exactly_one_kilobyte_is_accepted(): void {
		$body = '{"s":"' . self::SID . '","x":"';
		$body = $body . str_repeat( 'a', 1024 - strlen( $body ) - 2 ) . '"}';
		self::assertSame( 1024, strlen( $body ) );
		self::assertTrue( $this->call( self::request( $body ) )['write'] );
		self::assertSame( self::SID, $this->record()->sid );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function refused(): array {
		return array(
			'GET'                     => array( array( 'method' => 'GET' ) ),
			'foreign origin'          => array( array( 'origin' => 'https://evil.example.com' ) ),
			'origin with other port'  => array( array( 'origin' => 'https://shop.example.com:8443' ) ),
			'http origin'             => array( array( 'origin' => 'http://shop.example.com' ) ),
			'null origin'             => array( array( 'origin' => 'null' ) ),
			'cross-site fetch'        => array( array( 'site' => 'cross-site' ) ),
			'same-site fetch'         => array( array( 'site' => 'same-site' ) ),
			'no user agent'           => array( array( 'ua' => '' ) ),
			'bot'                     => array( array( 'ua' => 'Mozilla/5.0 (compatible; Googlebot/2.1)' ) ),
			'headless browser'        => array( array( 'ua' => 'Mozilla/5.0 HeadlessChrome/140.0' ) ),
			'script client'           => array( array( 'ua' => 'python-requests/2.32' ) ),
		);
	}

	#[DataProvider( 'refused' )]
	public function test_refused_requests_write_nothing( array $over ): void {
		$result = $this->call( self::request( '{"s":"' . self::SID . '"}', $over ) );
		self::assertSame( array( 'body' => array(), 'write' => false ), $result );
		self::assertSame( array(), $this->session->data );
	}

	public function test_a_call_without_a_valid_nonce_writes_nothing(): void {
		$result = SyncEndpoint::handle( self::request( '{"s":"' . self::SID . '"}' ), $this->session, $this->queue, true, self::SITE, self::NOW, false );
		self::assertSame( array( 'body' => array(), 'write' => false ), $result );
		self::assertSame( array(), $this->session->data );
	}

	public function test_a_call_with_neither_origin_nor_fetch_metadata_is_refused(): void {
		$result = $this->call( self::request( '{"s":"' . self::SID . '"}', array( 'origin' => null, 'site' => null ) ) );
		self::assertFalse( $result['write'] );
		self::assertSame( array(), $this->session->data );
	}

	public function test_origin_alone_or_fetch_metadata_alone_is_accepted(): void {
		self::assertTrue( $this->call( self::request( '{}', array( 'origin' => null ) ) )['write'], 'Sec-Fetch-Site alone' );
		self::assertTrue( $this->call( self::request( '{}', array( 'site' => null ) ) )['write'], 'Origin alone' );
	}

	public function test_missing_origin_and_fetch_metadata_are_accepted(): void {
		$result = $this->call( self::request( '{"s":"' . self::SID . '"}', array( 'origin' => null, 'site' => 'same-origin' ) ) );
		self::assertTrue( $result['write'] );
		$result = $this->call( self::request( '{"s":"' . self::SID . '"}', array( 'origin' => 'HTTPS://Shop.Example.com:443', 'site' => 'Same-Origin' ) ) );
		self::assertTrue( $result['write'], 'the origin is compared after normalizing' );
	}

	public function test_no_session_no_answer(): void {
		$none = new ArraySession( false );
		self::assertFalse( $this->call( self::request( '{"s":"' . self::SID . '"}' ), true, $none )['write'] );
		self::assertSame( array(), $none->data, 'no session is started' );
		self::assertFalse( SyncEndpoint::handle( self::request( '{}' ), null, null, true, self::SITE, self::NOW, true )['write'] );
	}

	public function test_viewer_not_counted_gets_nothing(): void {
		self::assertFalse( $this->call( self::request( '{"s":"' . self::SID . '"}' ), false )['write'] );
		self::assertSame( array(), $this->session->data );
	}

	public function test_empty_site_origin_refuses_a_request_with_origin(): void {
		$result = SyncEndpoint::handle( self::request( '{}' ), $this->session, $this->queue, true, '', self::NOW, true );
		self::assertFalse( $result['write'] );
	}

	public function test_thirty_calls_per_minute_per_session(): void {
		for ( $i = 0; $i < 30; $i++ ) {
			self::assertTrue( $this->call( self::request( '{}' ) )['write'], 'call ' . ( $i + 1 ) );
		}
		$this->session->set( Attribution::KEY, null );
		self::assertFalse( $this->call( self::request( '{"s":"' . self::SID . '"}' ) )['write'], 'call 31' );
		self::assertNull( $this->session->get( Attribution::KEY ) );
		self::assertSame( array( self::NOW, 30 ), $this->session->get( SyncEndpoint::RATE_KEY ) );
	}

	public function test_rate_window_restarts_after_a_minute(): void {
		$this->session->set( SyncEndpoint::RATE_KEY, array( self::NOW - 60, 30 ) );
		self::assertTrue( SyncEndpoint::count_call( $this->session, self::NOW ) );
		self::assertSame( array( self::NOW, 1 ), $this->session->get( SyncEndpoint::RATE_KEY ) );
		$this->session->set( SyncEndpoint::RATE_KEY, array( self::NOW - 59, 30 ) );
		self::assertFalse( SyncEndpoint::count_call( $this->session, self::NOW ) );
		$this->session->set( SyncEndpoint::RATE_KEY, array( self::NOW + 500, 30 ) );
		self::assertTrue( SyncEndpoint::count_call( $this->session, self::NOW ), 'a window from the future restarts' );
		$this->session->set( SyncEndpoint::RATE_KEY, 'junk' );
		self::assertTrue( SyncEndpoint::count_call( $this->session, self::NOW ) );
	}

	public function test_bot_pattern(): void {
		self::assertTrue( SyncEndpoint::is_browser( self::UA ) );
		self::assertFalse( SyncEndpoint::is_browser( '   ' ) );
		self::assertFalse( SyncEndpoint::is_browser( 'curl/8.0' ) );
		self::assertFalse( SyncEndpoint::is_browser( 'Playwright/1.5' ) );
	}

	public function test_json_answer(): void {
		self::assertSame( '{}', SyncEndpoint::json( array() ) );
		self::assertSame(
			'{"e":[["00000001","add_to_cart",{"name":"\u003Cb\u003E \u0026"}],["00000002","x",{}]]}',
			SyncEndpoint::json( array( 'e' => array( array( self::ID_ONE, 'add_to_cart', array( 'name' => '<b> &' ) ), array( '00000002', 'x', array() ) ) ) )
		);
	}

	public function test_request_from_server(): void {
		$request = SyncRequest::from_server(
			array(
				'REQUEST_METHOD'      => 'post',
				'HTTP_ORIGIN'         => ' https://shop.example.com ',
				'HTTP_SEC_FETCH_SITE' => 'same-origin',
				'HTTP_USER_AGENT'     => self::UA,
				'HTTP_SEC_GPC'        => '1',
				'HTTP_DNT'            => '0',
			),
			str_repeat( 'x', 5000 )
		);
		self::assertSame( 'POST', $request->method );
		self::assertSame( 'https://shop.example.com', $request->origin );
		self::assertSame( 1025, strlen( $request->body ) );
		self::assertTrue( $request->gpc );
		self::assertFalse( $request->dnt );
		$bare = SyncRequest::from_server( array(), '' );
		self::assertNull( $bare->origin );
		self::assertNull( $bare->fetch_site );
		self::assertSame( '', $bare->user_agent );
		self::assertSame( '', $bare->method );
	}

	public function test_names(): void {
		self::assertSame( 'cawp_rl', SyncEndpoint::RATE_KEY );
		self::assertSame( 'cawp_sync', SyncEndpoint::ACTION );
	}
}
