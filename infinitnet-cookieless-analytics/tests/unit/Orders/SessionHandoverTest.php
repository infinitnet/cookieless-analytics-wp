<?php
/**
 * The hand over between the page lane and the order lane: what the sync endpoint stores in the visitor record is
 * what the order capture reads, and the WooCommerce session row is never written on the way.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\CheckoutSession;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SessionQueue;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SyncEndpoint;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SyncRequest;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\TransientStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use PHPUnit\Framework\TestCase;

/**
 * The parts of `WC_Session_Handler` the visitor record reads, plus a counter for every write the row would get.
 */
final class HandoverSession {

	public int $writes = 0;

	public function __construct( public string $customer = 't_0123456789abcdef' ) {
	}

	public function has_session(): bool {
		return true;
	}

	public function get_customer_id(): string {
		return $this->customer;
	}

	public function set( string $key, mixed $value ): void {
		++$this->writes;
	}

	public function save_data(): void {
		++$this->writes;
	}
}

final class SessionHandoverTest extends TestCase {

	private const NOW  = OrderFixtures::NOW;
	private const SITE = 'https://shop.example.com';
	private const UA   = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';

	/** @var array<string, array<string, mixed>> Stored transients, shared by every request of a test. */
	private array $transients = array();

	private HandoverSession $session;

	protected function setUp(): void {
		$this->transients = array();
		$this->session    = new HandoverSession();
	}

	/** A new request: a new store on the same WooCommerce session and the same transient storage. */
	private function store( int $now = self::NOW ): TransientStore {
		return new TransientStore(
			$this->session,
			static fn(): int => $now,
			function ( string $name, bool $fresh ): mixed {
				return $this->transients[ $name ] ?? false;
			},
			function ( string $name, ?array $record, int $ttl ): void {
				if ( null === $record ) {
					unset( $this->transients[ $name ] );
				} else {
					$this->transients[ $name ] = $record;
				}
			},
			static fn( string $id ): string => md5( 'salt|' . $id )
		);
	}

	private function sync( string $body, bool $gpc = false, bool $dnt = false, int $now = self::NOW ): void {
		$store  = $this->store( $now );
		$result = SyncEndpoint::handle( new SyncRequest( 'POST', $body, self::SITE, 'same-origin', self::UA, $gpc, $dnt ), $store, new SessionQueue( $store ), true, self::SITE, $now, true );
		self::assertTrue( $result['write'] );
		$store->commit();
	}

	/** What the order capture reads in the checkout request: the record as stored right now. */
	private function placed( array $server = array(), int $now = self::NOW ): CheckoutSession {
		$page = Attribution::from_array( $this->store( $now )->fresh( Attribution::KEY ) );
		return CheckoutSession::capture( $page, $server, $now );
	}

	public function test_the_session_id_the_page_reported_reaches_the_order(): void {
		$this->sync( '{"s":"' . OrderFixtures::SID . '"}', false, false, self::NOW - 120 );
		$capture = $this->placed();
		self::assertSame( OrderFixtures::SID, $capture->sid );
		self::assertSame( self::NOW - 120, $capture->sid_at );
		self::assertSame( 0, $capture->flags );
		self::assertSame( 0, $this->session->writes, 'the WooCommerce session row is never written' );
	}

	public function test_an_objection_reported_by_the_page_reaches_the_order(): void {
		$this->sync( '{"s":"' . OrderFixtures::SID . '"}' );
		$this->sync( '{"o":1}' );
		$capture = $this->placed();
		self::assertNull( $capture->sid );
		self::assertSame( Row::FLAG_OBJECTED, $capture->flags );
		self::assertSame( 0, $this->session->writes );
	}

	public function test_gpc_of_the_sync_call_counts_without_a_reported_flag(): void {
		$this->sync( '{}', true );
		$capture = $this->placed();
		self::assertNull( $capture->sid );
		self::assertSame( Row::FLAG_OBJECTED | Row::FLAG_SIGNAL, $capture->flags );
	}

	public function test_gpc_of_the_placing_request_is_recorded_next_to_a_counted_session(): void {
		$this->sync( '{"s":"' . OrderFixtures::SID . '"}' );
		$capture = $this->placed( array( 'HTTP_SEC_GPC' => '1' ) );
		self::assertSame( OrderFixtures::SID, $capture->sid, 'the reported flag wins' );
		self::assertSame( Row::FLAG_SIGNAL, $capture->flags );
	}

	public function test_a_session_id_older_than_a_day_is_not_attached(): void {
		$this->sync( '{"s":"' . OrderFixtures::SID . '"}', false, false, self::NOW - Limits::SESSION_ID_TTL );
		self::assertNull( $this->placed()->sid );
	}

	public function test_another_visitor_does_not_see_the_record(): void {
		$this->sync( '{"s":"' . OrderFixtures::SID . '"}' );
		$this->session = new HandoverSession( 't_fedcba9876543210' );
		self::assertNull( $this->placed()->sid );
	}
}
