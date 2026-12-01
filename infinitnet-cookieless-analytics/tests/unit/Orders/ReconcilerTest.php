<?php
/**
 * Tests of the reconciler decisions.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\QueueWorld;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Reconciler;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReconcilerTest extends TestCase {

	private const NOW = OrderFixtures::NOW;

	private static function reported( array $changes = array() ): ReportedState {
		$state = new ReportedState();
		$state->record_sale( 'purchase', '101.0123456789', 59.9, 'EUR', self::NOW - 3600 );
		foreach ( $changes as $key => $value ) {
			$state->$key = $value;
		}
		return $state;
	}

	/**
	 * @return list<string> `op:ref:state` of queue actions, `skip:op` of skips.
	 */
	private static function plan( array $order, ?ReportedState $reported = null, array $rows = array(), array $settings = array() ): array {
		$out = array();
		foreach ( Reconciler::decide( OrderFixtures::order( $order ), $reported ?? new ReportedState(), $rows, OrderFixtures::filter( $settings ), self::NOW ) as $action ) {
			$out[] = 'skip' === $action['action'] ? 'skip:' . $action['op'] . ':' . $action['reason'] : $action['op'] . ':' . $action['ref'] . ':' . $action['state'];
		}
		return $out;
	}

	private static function held_sale( int $flags = 0 ): Row {
		$row        = new Row( 101, Row::OP_SALE, '', Row::HELD, self::NOW );
		$row->flags = $flags;
		return $row;
	}

	/**
	 * @return iterable<string, array{0: array<string, mixed>, 1: ReportedState|null, 2: list<string>}>
	 */
	public static function table(): iterable {
		yield 'pending, nothing reported' => array( array( 'status' => 'pending' ), null, array() );
		yield 'draft' => array( array( 'status' => 'checkout-draft' ), null, array() );
		yield 'processing' => array( array( 'status' => 'processing' ), null, array( 'sale::due' ) );
		yield 'completed with wc- prefix' => array( array( 'status' => 'wc-completed' ), null, array( 'sale::due' ) );
		yield 'on hold counts at placement' => array( array( 'status' => 'on-hold' ), null, array( 'sale::due' ) );
		yield 'failed never' => array( array( 'status' => 'failed' ), null, array() );
		yield 'cancelled never reported' => array( array( 'status' => 'cancelled' ), null, array() );
		yield 'refund of a never reported order' => array(
			array(
				'status'  => 'refunded',
				'refunds' => array(
					array(
						'id'     => 7,
						'amount' => 59.9,
						'ts'     => self::NOW,
					),
				),
			),
			null,
			array(),
		);
		yield 'paid with an early refund: held' => array(
			array(
				'refunds' => array(
					array(
						'id'     => 7,
						'amount' => 5.0,
						'ts'     => self::NOW,
					),
				),
			),
			null,
			array( 'sale::due', 'refund:7:held' ),
		);
		yield 'reported, unchanged' => array( array(), self::reported(), array() );
		yield 'reported, cancelled' => array( array( 'status' => 'cancelled' ), self::reported(), array( 'void::due' ) );
		yield 'reported, failed' => array( array( 'status' => 'failed' ), self::reported(), array( 'void::due' ) );
		yield 'reported, trashed' => array( array( 'status' => 'trash' ), self::reported(), array( 'void::due' ) );
		yield 'reported, deleted' => array( array( 'deleted' => true ), self::reported(), array( 'void::due' ) );
		yield 'reported, voided, still cancelled' => array( array( 'status' => 'cancelled' ), self::reported( array( 'voided' => true ) ), array() );
		yield 'reported, voided, restored' => array( array(), self::reported( array( 'voided' => true ) ), array( 'sale::due' ) );
		yield 'reported, partial refund' => array(
			array(
				'refunds' => array(
					array(
						'id'     => 7,
						'amount' => 5.0,
						'ts'     => self::NOW,
					),
					array(
						'id'     => 8,
						'amount' => 0.0,
						'ts'     => self::NOW,
					),
				),
			),
			self::reported(),
			array( 'refund:7:due' ),
		);
		yield 'reported, refund already reported' => array(
			array(
				'refunds' => array(
					array(
						'id'     => 7,
						'amount' => 5.0,
						'ts'     => self::NOW,
					),
				),
			),
			self::reported( array( 'refunds' => array( '7' ) ) ),
			array(),
		);
		yield 'reported, refunded status' => array( array( 'status' => 'refunded' ), self::reported(), array() );
		yield 'reported, total changed' => array( array( 'total' => 40.0 ), self::reported(), array( 'sale::due' ) );
		yield 'reported, currency changed' => array( array( 'currency' => 'USD' ), self::reported(), array( 'sale::due' ) );
		yield 'reported, rounding only' => array( array( 'total' => 59.901 ), self::reported(), array() );
		yield 'reported, total changed after the window' => array( array( 'total' => 40.0 ), self::reported( array( 'at' => self::NOW - Limits::CORRECTION_WINDOW - 1 ) ), array() );
		yield 'reported, voided, restored after the window' => array( array(), self::reported( array( 'voided' => true, 'at' => self::NOW - Limits::CORRECTION_WINDOW - 1 ) ), array() );
		yield 'unlisted currency' => array( array( 'currency' => 'ABC' ), null, array( 'sale::skipped' ) );
		yield 'admin order' => array( array( 'created_via' => 'admin' ), null, array() );
		yield 'rest api order' => array( array( 'created_via' => 'rest-api' ), null, array() );
		yield 'import' => array( array( 'created_via' => '' ), null, array() );
		yield 'store api order' => array( array( 'created_via' => 'store-api' ), null, array( 'sale::due' ) );
		yield 'renewal' => array( array( 'created_via' => 'subscription' ), null, array( 'sale::due' ) );
		yield 'excluded role' => array( array( 'roles' => array( 'shop_manager' ) ), null, array() );
		yield 'customer role' => array( array( 'roles' => array( 'customer' ) ), null, array( 'sale::due' ) );
	}

	#[DataProvider( 'table' )]
	public function test_decision_table( array $order, ?ReportedState $reported, array $expected ): void {
		$this->assertSame( $expected, self::plan( $order, $reported ) );
	}

	public function test_settings_change_the_decision(): void {
		$this->assertSame( array( 'sale::due' ), self::plan( array( 'created_via' => 'admin' ), null, array(), array( 'external_orders' => true ) ) );
		$this->assertSame( array(), self::plan( array(), null, array(), array( 'send_orders' => false ) ) );
		$this->assertSame( array(), self::plan( array( 'status' => 'on-hold' ), null, array(), array( 'extra_statuses' => array() ) ) );
		$this->assertSame( array(), self::plan( array( 'status' => 'cancelled' ), self::reported(), array(), array( 'send_orders' => false ) ) );
	}

	public function test_waiting_rows_of_an_order_that_will_not_count_are_skipped(): void {
		$this->assertSame( array( 'skip:sale:status' ), self::plan( array( 'status' => 'failed' ), null, array( self::held_sale() ) ) );
		$this->assertSame( array( 'skip:sale:role' ), self::plan( array( 'roles' => array( 'administrator' ) ), null, array( self::held_sale() ) ) );
		$this->assertSame( array(), self::plan( array( 'status' => 'pending' ), null, array( self::held_sale() ) ), 'a pending order keeps its held sale' );
	}

	public function test_objection_policy(): void {
		$objected = array( self::held_sale( Row::FLAG_OBJECTED ) );
		$this->assertSame( array( 'sale::due' ), self::plan( array(), null, $objected ), 'reported without session by default' );
		$this->assertSame( array( 'skip:sale:objected' ), self::plan( array(), null, $objected, array( 'skip_objected' => true ) ) );
	}

	public function test_evaluate_is_idempotent_and_schedules_once_per_new_due_row(): void {
		$w = new QueueWorld();
		$w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$w->capture( 101 );
		$w->reconciler->evaluate( 101 );
		$this->assertSame( Row::HELD, $w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( array(), $w->scheduler->flushes );

		$w->orders->change( 101, array( 'status' => 'processing' ) );
		$w->reconciler->evaluate( 101 );
		$w->reconciler->evaluate( 101 );
		$w->reconciler->evaluate( 101 );

		$this->assertCount( 1, $w->outbox->rows );
		$this->assertSame( Row::DUE, $w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( OrderFixtures::SID, $w->outbox->get( 101, Row::OP_SALE )->sid, 'promotion keeps the captured session' );
		$this->assertSame( array( self::NOW ), $w->scheduler->flushes );
	}

	public function test_same_hook_twice_queues_one_row(): void {
		$w = new QueueWorld();
		$w->orders->put( OrderFixtures::order() );
		$w->reconciler->evaluate( 101 );
		$w->reconciler->evaluate( 101 );
		$this->assertSame( 1, $w->outbox->inserts );
	}

	public function test_nothing_is_queued_without_a_connection(): void {
		$w = new QueueWorld();
		$w->options->clear_api_key();
		$w->orders->put( OrderFixtures::order() );
		$w->reconciler->evaluate( 101 );
		$this->assertSame( array(), $w->outbox->rows );
	}

	public function test_missing_order_is_left_alone(): void {
		$w = new QueueWorld();
		$w->reconciler->evaluate( 999 );
		$this->assertSame( array(), $w->outbox->rows );
	}

	public function test_a_sent_sale_is_reopened_for_a_correction_and_a_sent_refund_never(): void {
		$w = new QueueWorld();
		$w->orders->put( OrderFixtures::order() );
		$sale        = new Row( 101, Row::OP_SALE, '', Row::SENT, self::NOW - 100 );
		$refund      = new Row( 101, Row::OP_REFUND, '7', Row::SENT, self::NOW - 100 );
		$sale->attempts = 3;
		$w->outbox->insert( $sale );
		$w->outbox->insert( $refund );
		$w->orders->save_reported( 101, self::reported( array( 'val' => 10.0 ) ) );
		$w->orders->change(
			101,
			array(
				'refunds' => array(
					array(
						'id'     => 7,
						'amount' => 5.0,
						'ts'     => self::NOW,
					),
				),
			)
		);
		$w->reconciler->evaluate( 101 );

		$this->assertSame( Row::DUE, $w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( 0, $w->outbox->get( 101, Row::OP_SALE )->attempts );
		$this->assertSame( Row::SENT, $w->outbox->get( 101, Row::OP_REFUND, '7' )->state );
	}

	/**
	 * @return iterable<string, array{0: string, 1: array<string, mixed>|null, 2: ReportedState|null, 3: string, 4: string}>
	 */
	public static function needs(): iterable {
		yield 'sale, countable' => array( Row::OP_SALE, array(), null, Reconciler::NEED_SEND, '' );
		yield 'sale, back to pending' => array( Row::OP_SALE, array( 'status' => 'pending' ), null, Reconciler::NEED_HOLD, '' );
		yield 'sale, cancelled before send' => array( Row::OP_SALE, array( 'status' => 'cancelled' ), null, Reconciler::NEED_SKIP, 'status' );
		yield 'sale, order gone' => array( Row::OP_SALE, null, null, Reconciler::NEED_SKIP, 'order_missing' );
		yield 'sale, already reported with these values' => array( Row::OP_SALE, array(), self::reported(), Reconciler::NEED_DONE, '' );
		yield 'sale, correction' => array( Row::OP_SALE, array( 'total' => 1.0 ), self::reported(), Reconciler::NEED_SEND, '' );
		yield 'sale, correction too late' => array( Row::OP_SALE, array( 'total' => 1.0 ), self::reported( array( 'at' => self::NOW - Limits::CORRECTION_WINDOW - 5 ) ), Reconciler::NEED_SKIP, 'window' );
		yield 'refund before its sale' => array( Row::OP_REFUND, array(), null, Reconciler::NEED_HOLD, '' );
		yield 'refund done' => array( Row::OP_REFUND, array(), self::reported( array( 'refunds' => array( '7' ) ) ), Reconciler::NEED_DONE, '' );
		yield 'refund deleted' => array( Row::OP_REFUND, array(), self::reported(), Reconciler::NEED_SKIP, 'refund_missing' );
		yield 'refund of a voided order' => array( Row::OP_REFUND, array(), self::reported( array( 'voided' => true ) ), Reconciler::NEED_SKIP, 'voided' );
		yield 'void, restored meanwhile' => array( Row::OP_VOID, array(), self::reported(), Reconciler::NEED_SKIP, 'restored' );
		yield 'void, cancelled' => array( Row::OP_VOID, array( 'status' => 'cancelled' ), self::reported(), Reconciler::NEED_SEND, '' );
		yield 'void, done' => array( Row::OP_VOID, array( 'status' => 'cancelled' ), self::reported( array( 'voided' => true ) ), Reconciler::NEED_DONE, '' );
		yield 'void, never reported' => array( Row::OP_VOID, array( 'status' => 'cancelled' ), null, Reconciler::NEED_SKIP, 'not_reported' );
		yield 'placed without session' => array( Row::OP_PLACED, array(), null, Reconciler::NEED_SKIP, 'no_session' );
		yield 'placed already sent' => array( Row::OP_PLACED, array(), self::reported( array( 'placed' => true ) ), Reconciler::NEED_DONE, '' );
	}

	#[DataProvider( 'needs' )]
	public function test_need_at_send_time( string $op, ?array $order, ?ReportedState $reported, string $need, string $reason ): void {
		$row = new Row( 101, $op, Row::OP_REFUND === $op ? '7' : '', Row::DUE, self::NOW );
		$this->assertSame( array( $need, $reason ), Reconciler::need( $row, null === $order ? null : OrderFixtures::order( $order ), $reported ?? new ReportedState(), OrderFixtures::filter(), self::NOW ) );
	}

	public function test_void_of_a_deleted_order_needs_its_stored_reference(): void {
		$row = new Row( 101, Row::OP_VOID, '', Row::DUE, self::NOW );
		$this->assertSame( array( Reconciler::NEED_SKIP, 'order_missing' ), Reconciler::need( $row, null, new ReportedState(), OrderFixtures::filter(), self::NOW ) );
		$row->meta = 'purchase|101.0123456789';
		$this->assertSame( array( Reconciler::NEED_SEND, '' ), Reconciler::need( $row, null, new ReportedState(), OrderFixtures::filter(), self::NOW ) );
	}
}
