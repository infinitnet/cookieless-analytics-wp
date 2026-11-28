<?php
/**
 * Tests of the queue runner, from reconciler to keyed call and back.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\AgentResult;
use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders\OrderFixtures;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Backoff;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\QueueState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Runner;
use PHPUnit\Framework\TestCase;

final class RunnerTest extends TestCase {

	private QueueWorld $w;

	protected function setUp(): void {
		$this->w = new QueueWorld();
	}

	/**
	 * Places, pays and evaluates order 101 with a session id.
	 */
	private function paid_order( array $changes = array(), ?string $sid = OrderFixtures::SID, int $flags = 0 ): void {
		$this->w->orders->put( OrderFixtures::order( $changes ) );
		$this->w->capture( (int) ( $changes['id'] ?? 101 ), $sid, $flags );
		$this->w->reconciler->evaluate( (int) ( $changes['id'] ?? 101 ) );
	}

	public function test_purchase_with_line_items_session_and_reference(): void {
		$this->paid_order();
		$this->w->answer_ok( 3 );
		$summary = $this->w->runner()->run();

		$this->assertSame( 1, $summary['calls'] );
		$events = $this->w->events( 0 );
		$this->assertCount( 3, $events );
		$purchase = $events[0];
		$this->assertSame( 'purchase', $purchase['name'] );
		$this->assertSame( 59.9, $purchase['val'] );
		$this->assertSame( 'EUR', $purchase['cur'] );
		$this->assertSame( $this->w->ref( 101 ), $purchase['oid'] );
		$this->assertMatchesRegularExpression( '/^101\.[0-9a-f]{10}$/D', $purchase['oid'] );
		$this->assertSame( OrderFixtures::SID, $purchase['sid'] );
		$this->assertSame( OrderFixtures::NOW - 600, $purchase['ts'] );
		$this->assertSame( array( 'purchase_item', 'purchase_item' ), array( $events[1]['name'], $events[2]['name'] ) );
		$this->assertArrayNotHasKey( 'val', $events[1] );
		$this->assertSame( OrderFixtures::SID, $events[1]['sid'] );

		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertSame( Row::SENT, $sale->state );
		$this->assertNull( $sale->sid, 'the session id is deleted when the purchase is acknowledged' );
		$reported = $this->w->orders->reported( 101 );
		$this->assertTrue( $reported->reported() );
		$this->assertSame( 'purchase', $reported->name );
		$this->assertSame( $this->w->ref( 101 ), $reported->ref );
		$this->assertSame( 59.9, $reported->val );
		$this->assertArrayNotHasKey( 'sid', $this->w->orders->meta[101], 'no session id in order meta' );
		$this->assertStringNotContainsString( OrderFixtures::SID, serialize( $this->w->orders->meta ) );
	}

	public function test_a_second_run_and_a_second_evaluation_send_nothing_more(): void {
		$this->paid_order();
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->w->reconciler->evaluate( 101 );
		$this->w->reconciler->evaluate( 101 );
		$this->w->runner()->run();

		$this->assertCount( 1, $this->w->transport->requests, 'a reloaded thank-you page or a repeated hook sends nothing' );
	}

	public function test_partial_refunds_wait_for_the_purchase_and_go_once_each(): void {
		$this->paid_order(
			array(
				'refunds' => array(
					array(
						'id'     => 501,
						'amount' => 10.0,
						'ts'     => OrderFixtures::NOW - 30,
					),
				),
			)
		);
		$this->assertSame( Row::HELD, $this->w->outbox->get( 101, Row::OP_REFUND, '501' )->state, 'a refund never shares a call with its purchase' );

		$this->w->answer_ok( 3 );
		$this->w->answer_ok( 1 );
		$this->w->runner()->run();

		$this->assertCount( 2, $this->w->transport->requests );
		$this->assertSame( 'purchase', $this->w->events( 0 )[0]['name'] );
		$refund = $this->w->events( 1 )[0];
		$this->assertSame(
			array(
				'name'   => 'purchase',
				'oid'    => $this->w->ref( 101 ),
				'rid'    => '501',
				'refund' => 10.0,
				'cur'    => 'EUR',
				'ts'     => OrderFixtures::NOW - 30,
			),
			$refund
		);

		// A second partial refund later.
		$this->w->clock->advance( 3600 );
		$this->w->orders->change(
			101,
			array(
				'refunds' => array(
					array(
						'id'     => 501,
						'amount' => 10.0,
						'ts'     => OrderFixtures::NOW - 30,
					),
					array(
						'id'     => 502,
						'amount' => 5.5,
						'ts'     => OrderFixtures::NOW + 3500,
					),
				),
			)
		);
		$this->w->reconciler->evaluate( 101 );
		$this->w->answer_ok( 1 );
		$this->w->runner()->run();
		$this->w->reconciler->evaluate( 101 );
		$this->w->runner()->run();

		$this->assertCount( 3, $this->w->transport->requests );
		$this->assertSame( '502', $this->w->events( 2 )[0]['rid'] );
		$this->assertSame( array( '501', '502' ), $this->w->orders->reported( 101 )->refunds );
	}

	public function test_cancel_after_report_voids_once(): void {
		$this->paid_order();
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();

		$this->w->orders->change( 101, array( 'status' => 'cancelled' ) );
		$this->w->reconciler->evaluate( 101 );
		$this->w->reconciler->evaluate( 101 );
		$this->w->answer_ok( 1 );
		$this->w->runner()->run();
		$this->w->reconciler->evaluate( 101 );
		$this->w->runner()->run();

		$this->assertCount( 2, $this->w->transport->requests );
		$this->assertSame(
			array(
				'name' => 'purchase',
				'oid'  => $this->w->ref( 101 ),
				'void' => true,
			),
			$this->w->events( 1 )[0]
		);
		$this->assertTrue( $this->w->orders->reported( 101 )->voided );
	}

	public function test_cancel_before_any_report_sends_nothing(): void {
		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101 );
		$this->w->reconciler->evaluate( 101 );
		$this->w->orders->change( 101, array( 'status' => 'cancelled' ) );
		$this->w->reconciler->evaluate( 101 );
		$this->w->runner()->run();

		$this->assertSame( array(), $this->w->transport->requests );
		$this->assertSame( Row::SKIPPED, $this->w->outbox->get( 101, Row::OP_SALE )->state );
	}

	public function test_failed_payment_paid_later_is_reported_once(): void {
		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101 );
		$this->w->reconciler->evaluate( 101 );
		$this->w->orders->change( 101, array( 'status' => 'failed' ) );
		$this->w->reconciler->evaluate( 101 );
		$this->assertSame( Row::SKIPPED, $this->w->outbox->get( 101, Row::OP_SALE )->state );

		$this->w->orders->change( 101, array( 'status' => 'processing' ) );
		$this->w->reconciler->evaluate( 101 );
		$this->w->reconciler->evaluate( 101 );
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->w->reconciler->evaluate( 101 );
		$this->w->runner()->run();

		$this->assertCount( 1, $this->w->transport->requests );
		$this->assertSame( 'purchase', $this->w->events( 0 )[0]['name'] );
		$this->assertSame( OrderFixtures::SID, $this->w->events( 0 )[0]['sid'], 'the session id survives while it is fresh' );
	}

	public function test_pending_order_paid_after_its_held_row_expired_is_reported_without_session(): void {
		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101 );
		$this->w->clock->advance( Limits::RETRY_GIVE_UP + 60 );
		( new \Infinitnet\CookielessAnalyticsWP\Woo\Queue\Cleanup( $this->w->outbox, $this->w->lock, $this->w->clock ) )->run();
		$this->assertSame( Row::SKIPPED, $this->w->outbox->get( 101, Row::OP_SALE )->state );

		$this->w->orders->change( 101, array( 'status' => 'processing' ) );
		$this->w->reconciler->evaluate( 101 );
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->assertArrayNotHasKey( 'sid', $this->w->events( 0 )[0] );
	}

	public function test_status_flips_back_before_the_send_hold_the_sale(): void {
		$this->paid_order();
		$this->w->orders->change( 101, array( 'status' => 'pending' ) );
		$this->w->runner()->run();

		$this->assertSame( array(), $this->w->transport->requests );
		$this->assertSame( Row::HELD, $this->w->outbox->get( 101, Row::OP_SALE )->state );
	}

	public function test_deleted_order_is_voided_from_the_row(): void {
		$this->paid_order();
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();

		$order    = $this->w->orders->snapshot( 101 )->with( array( 'deleted' => true ) );
		$reported = $this->w->orders->reported( 101 );
		$this->w->reconciler->evaluate_snapshot( $order, $reported );
		$this->w->orders->remove( 101 );
		$this->w->answer_ok( 1 );
		$this->w->runner()->run();

		$this->assertSame(
			array(
				'name' => 'purchase',
				'oid'  => $this->w->ref( 101 ),
				'void' => true,
			),
			$this->w->events( 1 )[0]
		);
		$this->assertSame( Row::SENT, $this->w->outbox->get( 101, Row::OP_VOID )->state );
	}

	public function test_correction_inside_and_outside_the_window(): void {
		$this->paid_order();
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();

		$this->w->clock->advance( 86400 );
		$this->w->orders->change( 101, array( 'total' => 49.9 ) );
		$this->w->reconciler->evaluate( 101 );
		$this->w->answer_ok( 0, 1 );
		$this->w->runner()->run();

		$this->assertCount( 2, $this->w->transport->requests );
		$correction = $this->w->events( 1 );
		$this->assertCount( 1, $correction, 'line items ride with the first report only' );
		$this->assertSame( 49.9, $correction[0]['val'] );
		$this->assertSame( 49.9, $this->w->orders->reported( 101 )->val );

		$this->w->clock->advance( Limits::CORRECTION_WINDOW );
		$this->w->orders->change( 101, array( 'total' => 39.9 ) );
		$this->w->reconciler->evaluate( 101 );
		$this->w->runner()->run();
		$this->assertCount( 2, $this->w->transport->requests, 'no correction after 6 days' );
	}

	public function test_rate_limit_waits_retry_after_without_counting_an_attempt(): void {
		$this->paid_order();
		$this->w->answer( new HttpResponse( 429, array( 'Retry-After' => '30' ), '{"ok":false,"error":"rate_limited"}' ) );
		$summary = $this->w->runner()->run();

		$this->assertSame( 'rate_limited', $summary['stopped'] );
		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertSame( Row::DUE, $sale->state );
		$this->assertSame( 0, $sale->attempts );
		$this->assertSame( OrderFixtures::NOW + 30, $this->w->state->wait_until() );
		$this->assertSame( OrderFixtures::NOW + 30, $this->w->scheduler->last() );

		$this->w->clock->advance( 10 );
		$this->assertSame( 'waiting', $this->w->runner()->run()['stopped'] );
		$this->assertCount( 1, $this->w->transport->requests );

		$this->w->clock->advance( 20 );
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->assertCount( 2, $this->w->transport->requests );
		$this->assertSame( Row::SENT, $this->w->outbox->get( 101, Row::OP_SALE )->state );
	}

	public function test_configuration_problem_pauses_and_send_test_resumes(): void {
		$this->paid_order();
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertTrue( $this->w->state->paused() );
		$this->assertSame( '404', $this->w->state->last_error()['code'] );
		$this->assertSame( Row::DUE, $this->w->outbox->get( 101, Row::OP_SALE )->state, 'rows are kept' );

		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertCount( 1, $this->w->transport->requests );

		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
		$this->assertTrue( $this->w->control()->send_test()->test_passed() );
		$this->assertFalse( $this->w->state->paused() );

		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->assertSame( Row::SENT, $this->w->outbox->get( 101, Row::OP_SALE )->state );
	}

	public function test_paused_queue_still_deletes_expired_session_ids(): void {
		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101, OrderFixtures::SID, 0, OrderFixtures::NOW );
		$this->w->state->pause( '404', OrderFixtures::NOW );
		$this->w->clock->advance( Limits::SESSION_ID_TTL - 1 );
		$this->w->runner()->run();
		$this->assertSame( OrderFixtures::SID, $this->w->outbox->get( 101, Row::OP_SALE )->sid, 'still valid one second before the day ends' );

		$this->w->clock->advance( 1 );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertNull( $sale->sid, 'a session id never outlives 24 hours, also while the queue is paused' );
		$this->assertNull( $sale->sid_at );
		foreach ( $this->w->transport->requests as $i => $request ) {
			$this->assertSame( array( '_cawp_test' ), array_column( $this->w->events( $i ), 'name' ), 'only the key check of the paused queue' );
		}
		$this->assertTrue( $this->w->state->paused() );
	}

	public function test_waiting_and_unconfigured_queues_delete_expired_session_ids(): void {
		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101, OrderFixtures::SID, 0, OrderFixtures::NOW - Limits::SESSION_ID_TTL );
		$this->w->state->wait( OrderFixtures::NOW + 600, OrderFixtures::NOW );
		$this->assertSame( 'waiting', $this->w->runner()->run()['stopped'] );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_SALE )->sid );

		$other = new QueueWorld( array(), 'shop' );
		$other->options->clear_api_key();
		$other->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$other->capture( 101, OrderFixtures::SID, 0, OrderFixtures::NOW - Limits::SESSION_ID_TTL );
		$this->assertSame( 'not_configured', $other->runner()->run()['stopped'] );
		$this->assertNull( $other->outbox->get( 101, Row::OP_SALE )->sid );
	}

	public function test_a_run_keeps_a_flush_for_the_next_session_id_expiry(): void {
		// A held row (order not paid yet) is not due; the next run must still come when its session id expires.
		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101, OrderFixtures::SID, 0, OrderFixtures::NOW - 60 );
		$this->w->runner()->run();
		$this->assertContains( OrderFixtures::NOW - 60 + Limits::SESSION_ID_TTL, $this->w->scheduler->flushes );
		$this->assertGreaterThan( 0, $this->w->scheduler->cleanups, 'the daily cleanup is scheduled' );

		// Paused, with the next key check after the expiry: the run at the expiry still comes.
		$this->w->scheduler->flushes = array();
		$this->w->store->set( QueueState::OPTION, array( 'paused' => true, 'probe_at' => OrderFixtures::NOW + 2 * Limits::SESSION_ID_TTL ), false );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertSame( array( OrderFixtures::NOW - 60 + Limits::SESSION_ID_TTL ), $this->w->scheduler->flushes, 'also while paused' );
	}

	public function test_an_idle_queue_makes_no_call_and_schedules_nothing(): void {
		$summary = $this->w->runner()->run();
		$this->assertSame( 0, $summary['calls'] );
		$this->assertSame( array(), $this->w->transport->requests );
		$this->assertSame( array(), $this->w->scheduler->flushes );
		$this->assertFalse( $this->w->state->paused() );
	}

	public function test_paused_queue_probes_the_key_later_and_resumes_on_a_pass(): void {
		$this->paid_order();
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertContains( OrderFixtures::NOW + QueueState::PROBE_FIRST, $this->w->scheduler->flushes, 'a probe run is scheduled' );

		// Before the probe time: no call.
		$this->w->clock->advance( QueueState::PROBE_FIRST - 1 );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertCount( 1, $this->w->transport->requests );

		// At the probe time the key check passes: the run resumes and sends the waiting rows.
		$this->w->clock->advance( 1 );
		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
		$this->w->answer_ok( 3 );
		$summary = $this->w->runner()->run();
		$this->assertSame( '', $summary['stopped'] );
		$this->assertCount( 3, $this->w->transport->requests );
		$this->assertSame( '_cawp_test', $this->w->events( 1 )[0]['name'] );
		$this->assertFalse( $this->w->state->paused() );
		$this->assertSame( 'ok', $this->w->state->last_test()['code'] );
		$this->assertSame( Row::SENT, $this->w->outbox->get( 101, Row::OP_SALE )->state );
	}

	public function test_a_failed_probe_keeps_the_pause_and_backs_off(): void {
		$this->paid_order();
		$this->w->state->pause( '404', OrderFixtures::NOW );
		$this->w->clock->advance( QueueState::PROBE_FIRST );
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertCount( 1, $this->w->transport->requests, 'one probe, no row sent' );
		$this->assertTrue( $this->w->state->paused() );
		$this->assertSame( '404', $this->w->state->last_test()['code'] );
		$next = $this->w->state->probe_at();
		$this->assertSame( $this->w->clock->now() + 2 * QueueState::PROBE_FIRST, $next );
		$this->assertContains( $next, $this->w->scheduler->flushes );
		$this->assertSame( Row::DUE, $this->w->outbox->get( 101, Row::OP_SALE )->state, 'rows are kept' );

		for ( $i = 0; $i < 8; $i++ ) {
			$this->w->clock->time = $this->w->state->probe_at();
			$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
			$this->w->runner()->run();
		}
		$this->assertSame( $this->w->clock->now() + QueueState::PROBE_MAX, $this->w->state->probe_at(), 'at most one probe a day' );
	}

	public function test_a_refused_send_after_a_passing_probe_continues_the_backoff(): void {
		$this->paid_order();
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertSame( OrderFixtures::NOW + QueueState::PROBE_FIRST, $this->w->state->probe_at() );

		// The key check passes each time, and the real send of the waiting row is refused again (for example a
		// firewall rule that matches order payloads only): the next check comes twice as late, at most a day later.
		foreach ( array( 2, 4, 8, 16, 24, 24 ) as $hours ) {
			$this->w->clock->time = $this->w->state->probe_at();
			$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
			$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
			$this->w->scheduler->flushes = array();
			$calls                       = count( $this->w->transport->requests );
			$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
			$this->assertSame( $calls + 2, count( $this->w->transport->requests ), 'one key check and one refused send' );
			$this->assertTrue( $this->w->state->paused() );
			$this->assertSame( $this->w->clock->now() + $hours * 3600, $this->w->state->probe_at(), "next check after {$hours} hours" );
			$this->assertNotSame( array(), $this->w->scheduler->flushes );
			$this->assertLessThanOrEqual( $this->w->state->probe_at(), min( $this->w->scheduler->flushes ), 'a run comes by the check time (earlier when a session id expires first)' );
		}
		$this->assertSame( Row::DUE, $this->w->outbox->get( 101, Row::OP_SALE )->state, 'rows are kept' );

		// A passing "Send test" by the admin starts over: the next refusal waits one hour again.
		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
		$this->assertTrue( $this->w->control()->send_test()->test_passed() );
		$this->assertFalse( $this->w->state->paused() );
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertSame( $this->w->clock->now() + QueueState::PROBE_FIRST, $this->w->state->probe_at() );
	}

	public function test_a_refusal_long_after_a_probe_resume_waits_one_hour_again(): void {
		$this->paid_order();
		$this->w->state->pause( '404', OrderFixtures::NOW );
		$this->w->clock->time = $this->w->state->probe_at();
		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
		$this->w->answer_ok( 3 );
		$this->assertSame( '', $this->w->runner()->run()['stopped'] );
		$this->assertFalse( $this->w->state->paused() );

		// A new order a day later is refused: a new problem, so the first check comes after one hour.
		$this->w->clock->advance( 86400 );
		$this->paid_order( array( 'id' => 102 ) );
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertSame( 'paused', $this->w->runner()->run()['stopped'] );
		$this->assertSame( $this->w->clock->now() + QueueState::PROBE_FIRST, $this->w->state->probe_at() );
	}

	public function test_control_probe_resumes_only_a_paused_queue_on_a_pass(): void {
		$control = $this->w->control();
		$this->assertTrue( $control->probe(), 'a running queue needs no probe' );
		$this->assertSame( array(), $this->w->transport->requests );

		$this->w->state->pause( '404', OrderFixtures::NOW );
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertFalse( $control->probe() );
		$this->assertTrue( $this->w->state->paused() );

		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
		$this->assertTrue( $control->probe() );
		$this->assertFalse( $this->w->state->paused() );
		$this->assertCount( 2, $this->w->transport->requests );
	}

	public function test_unknown_site_pauses(): void {
		$this->paid_order();
		$this->w->answer( new HttpResponse( 400, array(), '{"ok":false,"error":"unknown_site"}' ) );
		$this->w->runner()->run();
		$this->assertTrue( $this->w->state->paused() );
		$this->assertSame( 'unknown_site', $this->w->state->last_error()['code'] );
	}

	public function test_network_errors_back_off_drop_items_and_give_up_after_seven_days(): void {
		$this->paid_order();
		$this->w->answer( HttpResponse::failure( HttpResponse::ERROR_TIMEOUT ) );
		$this->assertSame( 'retry', $this->w->runner()->run()['stopped'] );

		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertSame( Row::DUE, $sale->state );
		$this->assertSame( 1, $sale->attempts );
		$this->assertSame( 'timeout', $sale->last_error );
		$this->assertSame( OrderFixtures::NOW + Backoff::delay( 1 ), $sale->next_at );
		$this->assertTrue( $sale->has( Row::FLAG_NO_ITEMS ) );

		// Not due yet: nothing is sent.
		$this->w->runner()->run();
		$this->assertCount( 1, $this->w->transport->requests );

		$this->w->clock->advance( Backoff::delay( 1 ) );
		$this->w->answer( new HttpResponse( 503, array(), '' ) );
		$this->w->runner()->run();
		$this->assertCount( 1, $this->w->events( 1 ), 'purchase_item events are not retried' );
		$this->assertSame( 2, $this->w->outbox->get( 101, Row::OP_SALE )->attempts );

		$this->w->clock->advance( Limits::RETRY_GIVE_UP );
		$this->w->answer( HttpResponse::failure( HttpResponse::ERROR_NETWORK ) );
		$this->w->runner()->run();
		$this->assertSame( Row::FAILED, $this->w->outbox->get( 101, Row::OP_SALE )->state );
	}

	public function test_placed_events_are_sent_at_most_once(): void {
		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101 );
		$placed         = new Row( 101, Row::OP_PLACED, '', Row::DUE, OrderFixtures::NOW );
		$placed->sid    = OrderFixtures::SID;
		$placed->sid_at = OrderFixtures::NOW - 60;
		$this->w->outbox->insert( $placed );

		$this->w->answer( new HttpResponse( 502, array(), '' ) );
		$this->w->runner()->run();

		$events = $this->w->events( 0 );
		$this->assertSame( array( 'add_shipping_info', 'add_payment_info' ), array_column( $events, 'name' ) );
		$this->assertSame( OrderFixtures::SID, $events[0]['sid'] );
		$this->assertSame(
			array(
				'method'   => 'flat_rate',
				'shipping' => 4.9,
				'cur'      => 'EUR',
			),
			$events[0]['p']
		);
		$this->assertSame( array( 'method' => 'cod' ), $events[1]['p'] );
		$this->assertSame( Row::SKIPPED, $this->w->outbox->get( 101, Row::OP_PLACED )->state, 'events without an order reference are not retried' );
		$this->w->clock->advance( 3600 );
		$this->w->runner()->run();
		$this->assertCount( 1, $this->w->transport->requests );
	}

	public function test_invalid_sid_is_resent_without_session_in_the_same_run(): void {
		$this->paid_order();
		$this->w->answer_ok(
			0,
			0,
			array(
				array(
					'index'  => 0,
					'reason' => 'invalid_sid',
				),
				array(
					'index'  => 1,
					'reason' => 'invalid_sid',
				),
				array(
					'index'  => 2,
					'reason' => 'invalid_sid',
				),
			)
		);
		$this->w->answer_ok( 3 );
		$summary = $this->w->runner()->run();

		$this->assertSame( 2, $summary['calls'] );
		$resent = $this->w->events( 1 );
		$this->assertArrayNotHasKey( 'sid', $resent[0] );
		$this->assertCount( 3, $resent, 'items were not stored, so they go again' );
		$this->assertSame( Row::SENT, $this->w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( 1, $this->w->state->purchase_counts( OrderFixtures::NOW )['unattributed'] );
	}

	public function test_invalid_sid_after_a_privacy_signal_applies_the_objection_policy(): void {
		$this->w = new QueueWorld( array( 'skip_objected' => true ) );
		$this->paid_order( array(), OrderFixtures::SID, Row::FLAG_SIGNAL );
		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'invalid_sid' ) ) );
		$this->w->runner()->run();

		$this->assertCount( 1, $this->w->transport->requests );
		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertSame( Row::SKIPPED, $sale->state );
		$this->assertSame( 'objected', $sale->last_error );
	}

	public function test_objected_shopper_is_reported_with_the_amount_only_by_default(): void {
		$this->paid_order( array(), null, Row::FLAG_OBJECTED | Row::FLAG_SIGNAL );
		$this->w->answer_ok( 1 );
		$this->w->runner()->run();

		$this->assertCount( 1, $this->w->transport->requests );
		$this->assertSame(
			array(
				array(
					'name' => 'purchase',
					'val'  => 59.9,
					'cur'  => 'EUR',
					'oid'  => $this->w->ref( 101 ),
					'ts'   => OrderFixtures::NOW - 600,
				),
			),
			$this->w->events( 0 ),
			'exactly the amount, the currency, the order reference and the time'
		);
		$this->assertSame( Row::SENT, $this->w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( 1, $this->w->state->purchase_counts( OrderFixtures::NOW )['unattributed'] );
	}

	public function test_invalid_sid_after_a_privacy_signal_resends_the_amount_only_by_default(): void {
		$this->paid_order( array(), OrderFixtures::SID, Row::FLAG_SIGNAL );
		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'invalid_sid' ) ) );
		$this->w->answer_ok( 1 );
		$this->w->runner()->run();

		$this->assertCount( 2, $this->w->transport->requests );
		$this->assertArrayHasKey( 'p', $this->w->events( 0 )[0], 'the first send was not objected' );
		$this->assertSame( array( 'name', 'val', 'cur', 'oid', 'ts' ), array_keys( $this->w->events( 1 )[0] ) );
		$this->assertCount( 1, $this->w->events( 1 ), 'no line items once the signal counts as an objection' );
	}

	public function test_objected_shopper_is_skipped_with_the_setting(): void {
		$this->w = new QueueWorld( array( 'skip_objected' => true ) );
		$this->paid_order( array(), null, Row::FLAG_OBJECTED );
		$this->w->runner()->run();

		$this->assertSame( array(), $this->w->transport->requests );
		$this->assertSame( Row::SKIPPED, $this->w->outbox->get( 101, Row::OP_SALE )->state );
	}

	public function test_invalid_ts_is_resent_once_without_ts_then_fails(): void {
		$this->paid_order();
		$reject = array( array( 'index' => 0, 'reason' => 'invalid_ts' ) );
		$this->w->answer_ok( 0, 0, $reject );
		$this->w->answer_ok( 0, 0, $reject );
		$this->w->runner()->run();

		$this->assertCount( 2, $this->w->transport->requests );
		$this->assertArrayHasKey( 'ts', $this->w->events( 0 )[0] );
		$this->assertArrayNotHasKey( 'ts', $this->w->events( 1 )[0] );
		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertSame( Row::FAILED, $sale->state );
		$this->assertSame( 'invalid_ts', $sale->last_error );
	}

	public function test_unknown_order_on_a_refund_is_final(): void {
		$this->paid_order();
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->w->orders->change(
			101,
			array(
				'refunds' => array(
					array(
						'id'     => 601,
						'amount' => 5.0,
						'ts'     => OrderFixtures::NOW,
					),
				),
			)
		);
		$this->w->reconciler->evaluate( 101 );
		$this->w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'unknown_order' ) ) );
		$this->w->runner()->run();
		$this->w->runner()->run();

		$this->assertCount( 2, $this->w->transport->requests );
		$refund = $this->w->outbox->get( 101, Row::OP_REFUND, '601' );
		$this->assertSame( Row::FAILED, $refund->state );
		$this->assertSame( 'unknown_order', $refund->last_error );
		$this->assertSame( 'unknown_order', $this->w->control()->figures()->last_error );
	}

	public function test_up_to_twenty_events_per_call_and_ten_calls_per_run(): void {
		for ( $id = 1; $id <= 70; $id++ ) {
			$this->w->orders->put( OrderFixtures::order( array( 'id' => $id ) ) );
			$this->w->reconciler->evaluate( $id );
		}
		for ( $i = 0; $i < 20; $i++ ) {
			$this->w->answer_ok( 18 );
		}
		$summary = $this->w->runner()->run();

		$this->assertSame( Limits::MAX_CALLS_PER_RUN, $summary['calls'] );
		$this->assertSame( 'limit', $summary['stopped'] );
		foreach ( array_keys( $this->w->transport->requests ) as $call ) {
			$this->assertLessThanOrEqual( 20, count( $this->w->events( $call ) ) );
		}
		$this->assertSame( 18, count( $this->w->events( 0 ) ), 'whole rows only: six orders of three items' );
		$this->assertSame( OrderFixtures::NOW + Runner::PACE, $this->w->scheduler->last(), 'the next run is paced' );
	}

	public function test_line_items_stop_at_nineteen(): void {
		$lines = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$lines[] = array(
				'id'      => $i,
				'variant' => 0,
				'sku'     => 'S' . $i,
				'name'    => 'Example item ' . $i,
				'qty'     => 1,
				'price'   => 1.0,
				'total'   => 1.0,
				'cat'     => '',
			);
		}
		$this->paid_order( array( 'lines' => $lines ) );
		$this->w->answer_ok( 20 );
		$this->w->runner()->run();
		$this->assertCount( 20, $this->w->events( 0 ) );
		$this->assertSame( 25, $this->w->events( 0 )[0]['p']['lines'] );
	}

	public function test_two_runners_never_overlap(): void {
		$this->paid_order();
		$token = $this->w->lock->acquire( Runner::LOCK, 60 );
		$this->assertNotNull( $token );
		$this->assertSame( 'locked', $this->w->runner()->run()['stopped'] );
		$this->assertSame( array(), $this->w->transport->requests );
		$this->w->lock->release( Runner::LOCK, $token );

		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->assertCount( 1, $this->w->transport->requests );
		$this->assertFalse( $this->w->lock->is_held( Runner::LOCK ), 'the lock is released after a run' );
	}

	public function test_nothing_is_sent_without_api_key(): void {
		$this->paid_order();
		$this->w->options->clear_api_key();
		$this->assertSame( 'not_configured', $this->w->runner()->run()['stopped'] );
		$this->assertSame( array(), $this->w->transport->requests );
		$this->assertSame( Row::DUE, $this->w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( 'not_configured', $this->w->state->last_error()['code'], 'a waiting order cannot be sent: the Status tab says why' );
	}

	public function test_an_unconfigured_run_with_nothing_due_records_no_error(): void {
		// Activation schedules a run; on a fresh install nothing is configured and nothing waits, so the Status tab
		// must not show a "Last error" before the admin entered anything.
		$this->w->options->clear_api_key();
		$this->assertSame( 'not_configured', $this->w->runner()->run()['stopped'] );
		$this->assertSame( '', $this->w->state->last_error()['code'] );

		$this->w->orders->put( OrderFixtures::order( array( 'status' => 'pending' ) ) );
		$this->w->capture( 101 );
		$this->w->runner()->run();
		$this->assertSame( '', $this->w->state->last_error()['code'], 'a held row is not due either' );
	}

	public function test_expired_session_id_is_left_out(): void {
		$this->w->orders->put( OrderFixtures::order() );
		$this->w->capture( 101, OrderFixtures::SID, 0, OrderFixtures::NOW - Limits::SESSION_ID_TTL );
		$this->w->reconciler->evaluate( 101 );
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();

		$this->assertArrayNotHasKey( 'sid', $this->w->events( 0 )[0] );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_SALE )->sid );
	}

	public function test_the_log_holds_codes_only(): void {
		$this->paid_order();
		$this->w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->w->runner()->run();
		$text = var_export( $this->w->log, true );
		$this->assertStringNotContainsString( AgentClientTest::KEY, $text );
		$this->assertStringNotContainsString( 'abcd1234', $text );
		$this->assertStringNotContainsString( OrderFixtures::SID, $text );
		$this->assertStringNotContainsString( $this->w->ref( 101 ), $text );
		$this->assertNotSame( array(), $this->w->log );
	}

	public function test_invalid_body_fails_the_rows(): void {
		$this->paid_order();
		$this->w->answer( new HttpResponse( 400, array(), '{"ok":false,"error":"invalid_body"}' ) );
		$this->w->runner()->run();
		$this->assertSame( Row::FAILED, $this->w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( AgentResult::KIND_INVALID, AgentResult::from_response( new HttpResponse( 400, array(), '{"error":"invalid_body"}' ), 1, 0 )->kind );
	}

	public function test_unlisted_currency_is_not_sent(): void {
		$this->paid_order( array( 'currency' => 'XYZ' ) );
		$this->w->runner()->run();
		$this->assertSame( array(), $this->w->transport->requests );
		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertSame( Row::SKIPPED, $sale->state );
		$this->assertSame( 'unlisted_currency', $sale->last_error );
		$this->assertSame( 1, $this->w->control()->figures()->unlisted_currency, 'counted for the Status tab and the admin notice' );
	}

	public function test_renewal_is_one_purchase_without_session(): void {
		$this->w->orders->put(
			OrderFixtures::order(
				array(
					'id'          => 202,
					'created_via' => 'subscription',
					'type'        => 'renewal',
				)
			)
		);
		$this->w->reconciler->evaluate( 202 );
		$this->w->reconciler->evaluate( 202 );
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->w->reconciler->evaluate( 202 );
		$this->w->runner()->run();

		$this->assertCount( 1, $this->w->transport->requests );
		$purchase = $this->w->events( 0 )[0];
		$this->assertSame( 'renewal', $purchase['p']['type'] );
		$this->assertArrayNotHasKey( 'sid', $purchase );
	}

	public function test_admin_order_is_not_reported_by_default(): void {
		$this->w->orders->put( OrderFixtures::order( array( 'created_via' => 'admin' ) ) );
		$this->w->reconciler->evaluate( 101 );
		$this->w->runner()->run();
		$this->assertSame( array(), $this->w->transport->requests );
		$this->assertSame( array(), $this->w->outbox->rows );
	}

	public function test_zero_value_order_is_reported(): void {
		$this->paid_order(
			array(
				'total'    => 0.0,
				'tax'      => 0.0,
				'shipping' => 0.0,
			)
		);
		$this->w->answer_ok( 3 );
		$this->w->runner()->run();
		$this->assertSame( 0.0, $this->w->events( 0 )[0]['val'] );
	}
}
