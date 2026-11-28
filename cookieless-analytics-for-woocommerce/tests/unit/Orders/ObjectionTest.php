<?php
/**
 * Tests of the objection kept on the order: an order whose sale row is gone or was never written, a renewal of a
 * subscription bought by a shopper who objected, and a privacy signal the engine confirmed.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\QueueWorld;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderReader;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderRef;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\PayloadBuilder;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Reconciler;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\RestMeta;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Subscriptions;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\WcOrderStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use PHPUnit\Framework\TestCase;

final class ObjectionTest extends TestCase {

	private const KEY = '_cawp_objected';

	/** @var array<int, FakeWcOrder> */
	private array $wc = array();

	private function reader(): OrderReader {
		$wc = &$this->wc;
		return new OrderReader(
			new Subscriptions( array() ),
			static fn( int $u ): array => array(),
			static fn( int $p ): string => '',
			static function ( int $id ) use ( &$wc ): ?object {
				return $wc[ $id ] ?? null;
			}
		);
	}

	private function wc_order( int $id, array $meta = array(), array $data = array() ): FakeWcOrder {
		$order             = FakeWcOrder::sample();
		$order->data['id'] = $id;
		$order->data       = array_merge( $order->data, $data );
		$order->meta       = $meta;
		$this->wc[ $id ]   = $order;
		return $order;
	}

	/**
	 * The amount only, as the setting help, the readme and the suggested privacy policy promise.
	 *
	 * @param array<string, mixed> $item Engine item.
	 */
	private static function assert_amount_only( array $item ): void {
		self::assertSame( array( 'name', 'val', 'cur', 'oid', 'ts' ), array_keys( $item ), (string) json_encode( $item ) );
	}

	public function test_the_reader_takes_the_objection_from_the_order_meta(): void {
		$this->assertFalse( $this->reader()->read( $this->wc_order( 101 ) )->objected, 'no flag: not objected' );
		$this->assertTrue( $this->reader()->read( $this->wc_order( 101, array( self::KEY => '1' ) ) )->objected );
		$this->assertFalse( $this->reader()->read( $this->wc_order( 101, array( self::KEY => '0' ) ) )->objected, 'only the stored flag counts' );
	}

	public function test_a_renewal_takes_the_objection_of_its_subscription_or_parent_order(): void {
		// Subscription 60 was bought with order 50. WooCommerce Subscriptions links a renewal, switch or
		// resubscribe order to its subscription with the order meta below.
		$this->wc_order( 50, array( self::KEY => '1' ) );
		$this->wc_order( 60, array(), array( 'parent_id' => 50 ) );
		foreach ( array( '_subscription_renewal', '_subscription_switch', '_subscription_resubscribe' ) as $link ) {
			$renewal = $this->wc_order( 101, array( $link => '60' ), array( 'created_via' => 'subscription' ) );
			$this->assertTrue( $this->reader()->read( $renewal )->objected, $link . ': the parent order objected' );
		}

		$this->wc_order( 50 );
		$renewal = $this->wc_order( 101, array( '_subscription_renewal' => '60' ) );
		$this->assertFalse( $this->reader()->read( $renewal )->objected, 'parent without objection' );

		$this->wc_order( 60, array( self::KEY => '1' ), array( 'parent_id' => 0 ) );
		$this->assertTrue( $this->reader()->read( $renewal )->objected, 'the subscription carries the flag itself' );

		$this->wc_order( 60, array(), array( 'parent_id' => 0 ) );
		$this->assertFalse( $this->reader()->read( $renewal )->objected, 'no flag anywhere' );
		$orphan = $this->wc_order( 102, array( '_subscription_renewal' => '999' ) );
		$this->assertFalse( $this->reader()->read( $orphan )->objected, 'missing subscription' );
	}

	public function test_the_store_writes_and_removes_the_flag_through_the_order_crud(): void {
		$order = $this->wc_order( 101 );
		$wc    = &$this->wc;
		$store = new WcOrderStore(
			$this->reader(),
			static function ( int $id ) use ( &$wc ): ?object {
				return $wc[ $id ] ?? null;
			}
		);
		$this->assertTrue( $store->save_objected( 101 ) );
		$this->assertSame( '1', $order->meta[ self::KEY ] );
		$this->assertContains( 'save_meta_data', $order->calls );
		$this->assertFalse( $store->save_objected( 999 ), 'no such order' );

		WcOrderStore::mark_objected( $order, false );
		$this->assertArrayNotHasKey( self::KEY, $order->meta );
		$order->calls = array();
		WcOrderStore::mark_objected( $order, false );
		$this->assertNotContains( 'save_meta_data', $order->calls, 'nothing to remove, nothing written' );
		WcOrderStore::mark_objected( $order, true );
		$this->assertSame( '1', $order->meta[ self::KEY ] );
	}

	public function test_a_sale_row_created_for_an_objected_order_carries_the_objection(): void {
		// The sale row of the placement is gone (skipped after 7 days held and deleted 30 days later) or was never
		// written; the order meta still holds the objection.
		$w = new QueueWorld();
		$w->orders->put( OrderFixtures::order( array( 'objected' => true ) ) );
		$w->reconciler->evaluate( 101 );
		$sale = $w->outbox->get( 101, Row::OP_SALE );
		$this->assertNotNull( $sale );
		$this->assertTrue( $sale->has( Row::FLAG_OBJECTED ) );

		$w->answer_ok( 1 );
		$w->runner()->run();
		$this->assertCount( 1, $w->transport->requests );
		$this->assertCount( 1, $w->events( 0 ), 'no purchase_item events' );
		self::assert_amount_only( $w->events( 0 )[0] );
	}

	public function test_an_objected_order_without_its_row_is_left_out_with_the_setting(): void {
		$w = new QueueWorld( array( 'skip_objected' => true ) );
		$w->orders->put( OrderFixtures::order( array( 'objected' => true ) ) );
		$w->reconciler->evaluate( 101 );
		$w->runner()->run();
		$this->assertSame( array(), $w->transport->requests );
		$sale = $w->outbox->get( 101, Row::OP_SALE );
		$this->assertTrue( null === $sale || Row::SKIPPED === $sale->state, 'nothing due' );
		$this->assertSame( array(), Reconciler::decide( OrderFixtures::order( array( 'objected' => true ) ), new ReportedState(), array(), OrderFixtures::filter( array( 'skip_objected' => true ) ), OrderFixtures::NOW ), 'the decision itself queues nothing' );
	}

	public function test_a_row_without_the_flag_takes_it_from_the_order(): void {
		$w = new QueueWorld();
		$w->orders->put( OrderFixtures::order( array( 'objected' => true ) ) );
		$w->capture( 101, OrderFixtures::SID, 0 );
		$w->reconciler->evaluate( 101 );
		$sale = $w->outbox->get( 101, Row::OP_SALE );
		$this->assertTrue( $sale->has( Row::FLAG_OBJECTED ) );
		$this->assertNull( $sale->sid, 'no session id for a shopper who objected' );
		$w->answer_ok( 1 );
		$w->runner()->run();
		self::assert_amount_only( $w->events( 0 )[0] );
	}

	public function test_the_payload_reads_the_objection_of_the_order(): void {
		$row         = new Row( 101, Row::OP_SALE, '', Row::DUE, OrderFixtures::NOW );
		$row->sid    = OrderFixtures::SID;
		$row->sid_at = OrderFixtures::NOW - 60;
		$items       = ( new PayloadBuilder( new OrderRef( OrderFixtures::SECRET ) ) )->sale( $row, OrderFixtures::order( array( 'objected' => true ) ), true, OrderFixtures::NOW );
		$this->assertCount( 1, $items );
		self::assert_amount_only( $items[0]['item'] );
	}

	public function test_the_send_check_applies_the_setting_to_an_objected_order(): void {
		$row = new Row( 101, Row::OP_SALE, '', Row::DUE, OrderFixtures::NOW );
		$this->assertSame(
			array( Reconciler::NEED_SKIP, 'objected' ),
			Reconciler::need( $row, OrderFixtures::order( array( 'objected' => true ) ), new ReportedState(), OrderFixtures::filter( array( 'skip_objected' => true ) ), OrderFixtures::NOW )
		);
		$this->assertSame(
			array( Reconciler::NEED_SEND, '' ),
			Reconciler::need( $row, OrderFixtures::order(), new ReportedState(), OrderFixtures::filter( array( 'skip_objected' => true ) ), OrderFixtures::NOW ),
			'control: not objected'
		);
	}

	public function test_a_privacy_signal_the_engine_confirmed_is_stored_on_the_order(): void {
		$w = new QueueWorld();
		$w->orders->put( OrderFixtures::order() );
		$w->capture( 101, OrderFixtures::SID, Row::FLAG_SIGNAL );
		$w->reconciler->evaluate( 101 );
		$w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'invalid_sid' ) ) );
		$w->answer_ok( 1 );
		$w->runner()->run();
		$this->assertSame( array( 101 => true ), $w->orders->objected, 'renewals of this order take the objection from it' );
	}

	public function test_rest_answers_leave_out_the_objection(): void {
		$response = new class( array( 'meta_data' => array( array( 'key' => self::KEY, 'value' => '1' ), array( 'key' => 'gift_note', 'value' => 'hi' ) ) ) ) {
			public function __construct( private array $data ) {
			}
			public function get_data(): array {
				return $this->data;
			}
			public function set_data( array $data ): void {
				$this->data = $data;
			}
		};
		$meta     = RestMeta::hide( $response )->get_data()['meta_data'];
		$this->assertSame( array( 'gift_note' ), array_column( $meta, 'key' ) );
	}
}
