<?php
/**
 * Tests of backoff, queue state, cleanup, queue control and scheduling.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Proxy\Recheck;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\QueueFigures;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders\OrderFixtures;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\ActionScheduler;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Backoff;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Cleanup;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\QueueState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Runner;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/scheduler-stubs.php';

final class QueuePartsTest extends TestCase {

	private const NOW = OrderFixtures::NOW;

	protected function setUp(): void {
		SchedulerCalls::reset();
	}

	public function test_backoff_grows_from_a_minute_to_a_day(): void {
		$this->assertSame( 60, Backoff::delay( 0 ) );
		$this->assertSame( 60, Backoff::delay( 1 ) );
		$this->assertSame( 120, Backoff::delay( 2 ) );
		$this->assertSame( 3840, Backoff::delay( 7 ) );
		$this->assertSame( 86400, Backoff::delay( 12 ) );
		$this->assertSame( 86400, Backoff::delay( 500 ) );
		$this->assertFalse( Backoff::give_up( self::NOW - Limits::RETRY_GIVE_UP + 1, self::NOW ) );
		$this->assertTrue( Backoff::give_up( self::NOW - Limits::RETRY_GIVE_UP, self::NOW ) );
	}

	public function test_queue_state(): void {
		$store = new ArrayOptionStore();
		$state = new QueueState( $store );
		$this->assertFalse( $state->paused() );
		$this->assertSame( array( 'code' => '', 'at' => null ), $state->last_error() );

		$state->pause( '404', self::NOW );
		$this->assertTrue( $state->paused() );
		$this->assertSame( array( 'code' => '404', 'at' => self::NOW ), $state->last_error() );
		$this->assertFalse( $store->autoload[ QueueState::OPTION ] );
		$state->resume();
		$this->assertFalse( $state->paused() );

		$state->wait( self::NOW + 30, self::NOW );
		$this->assertSame( self::NOW + 30, $state->wait_until() );
		$this->assertSame( '429', $state->last_error()['code'] );
		$state->error( "bad code\n<b>", self::NOW );
		$this->assertSame( 'error', $state->last_error()['code'], 'only safe codes are stored' );

		$state->count_purchase( true, self::NOW - 40 * 86400 );
		$state->count_purchase( true, self::NOW );
		$state->count_purchase( false, self::NOW );
		$state->count_purchase( false, self::NOW - 86400 );
		$this->assertSame( array( 'reported' => 3, 'unattributed' => 2 ), $state->purchase_counts( self::NOW ) );

		$this->assertNull( $state->last_test() );
		$state->record_test( 'ok', self::NOW );
		$this->assertSame( array( 'code' => 'ok', 'at' => self::NOW ), $state->last_test() );
	}

	public function test_cleanup_purges_and_expires(): void {
		$w   = new QueueWorld();
		$old = self::NOW - Limits::SENT_ROW_TTL - 1;
		foreach ( array( Row::SENT, Row::SKIPPED, Row::FAILED ) as $i => $state ) {
			$row          = new Row( 1 + $i, Row::OP_SALE, '', $state, $old );
			$w->outbox->insert( $row );
		}
		$failed_recent = new Row( 9, Row::OP_SALE, '', Row::FAILED, self::NOW - 86400 );
		$w->outbox->insert( $failed_recent );
		$held = new Row( 10, Row::OP_SALE, '', Row::HELD, self::NOW - Limits::RETRY_GIVE_UP - 1 );
		$w->outbox->insert( $held );
		$sid         = new Row( 11, Row::OP_SALE, '', Row::HELD, self::NOW - 90000 );
		$sid->sid    = OrderFixtures::SID;
		$sid->sid_at = self::NOW - 90000;
		$w->outbox->insert( $sid );
		$w->locks->rows[ Runner::LOCK ] = ( self::NOW - 5 ) . ':abc';

		$done = ( new Cleanup( $w->outbox, $w->lock, $w->clock ) )->run();

		$this->assertSame(
			array(
				'sent'    => 1,
				'skipped' => 1,
				'failed'  => 0,
				'sids'    => 1,
				'held'    => 1,
				'lock'    => 1,
			),
			$done
		);
		$this->assertNotNull( $w->outbox->get( 3, Row::OP_SALE ), 'failed rows stay 90 days' );
		$this->assertSame( Row::SKIPPED, $w->outbox->get( 10, Row::OP_SALE )->state );
		$this->assertNull( $w->outbox->get( 11, Row::OP_SALE )->sid );
		$this->assertSame( array(), $w->locks->rows );
	}

	public function test_control_figures_retry_and_send_test(): void {
		$w       = new QueueWorld();
		$control = $w->control();
		$this->assertInstanceOf( QueueFigures::class, $control );

		$failed             = new Row( 5, Row::OP_SALE, '', Row::FAILED, self::NOW - 999 );
		$failed->last_error = '500';
		$w->outbox->insert( $failed );
		$w->outbox->insert( new Row( 6, Row::OP_SALE, '', Row::DUE, self::NOW - 300 ) );
		$w->state->pause( '404', self::NOW - 10 );
		$w->state->count_purchase( false, self::NOW );

		$figures = $control->figures();
		$this->assertSame( 1, $figures->counts['failed'] );
		$this->assertSame( 1, $figures->counts['due'] );
		$this->assertSame( self::NOW - 300, $figures->oldest_waiting );
		$this->assertTrue( $figures->paused );
		$this->assertSame( '404', $figures->last_error );
		$this->assertSame( 1.0, $figures->unattributed_share() );

		$this->assertSame( 1, $control->retry_failed() );
		$this->assertSame( array(), $w->scheduler->flushes, 'a paused queue is not scheduled' );
		$this->assertSame( Row::DUE, $w->outbox->get( 5, Row::OP_SALE )->state );

		$w->answer( new HttpResponse( 404, array(), '{}' ) );
		$this->assertFalse( $control->send_test()->test_passed() );
		$this->assertTrue( $w->state->paused() );
		$this->assertSame( '404', $control->last_test()['code'] );

		$w->answer_ok( 1 );
		$control->send_test();
		$this->assertSame( 'test_stored', $control->last_test()['code'], 'a stored test item is not a pass' );

		$w->answer_ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
		$this->assertTrue( $control->send_test()->test_passed() );
		$this->assertFalse( $w->state->paused() );
		$this->assertSame( 'ok', $control->last_test()['code'] );
		$this->assertSame( array( self::NOW ), $w->scheduler->flushes );
		$this->assertSame( 0, $control->retry_failed() );
	}

	public function test_action_scheduler_schedules_one_flush_and_moves_a_later_one(): void {
		$s = new ActionScheduler( true );
		$s->flush_at( self::NOW );
		$s->flush_at( self::NOW + 5 );
		$this->assertSame(
			array(
				array( 'as_next', Scheduler::FLUSH, Scheduler::GROUP ),
				array( 'as_single', Scheduler::FLUSH, self::NOW, Scheduler::GROUP, true ),
			),
			SchedulerCalls::$calls,
			'one lookup per request'
		);

		SchedulerCalls::reset();
		SchedulerCalls::$next[ Scheduler::FLUSH ] = self::NOW + 3600;
		( new ActionScheduler( true ) )->flush_at( self::NOW );
		$this->assertSame( 'as_unschedule', SchedulerCalls::$calls[1][0] );
		$this->assertSame( self::NOW, SchedulerCalls::$next[ Scheduler::FLUSH ] );

		SchedulerCalls::reset();
		SchedulerCalls::$next[ Scheduler::FLUSH ] = self::NOW - 5;
		( new ActionScheduler( true ) )->flush_at( self::NOW );
		$this->assertCount( 1, SchedulerCalls::$calls, 'an earlier pending flush is kept' );

		SchedulerCalls::reset();
		SchedulerCalls::$next[ Scheduler::FLUSH ] = true;
		$running = new ActionScheduler( true );
		$running->flush_at( self::NOW );
		$this->assertSame( array( 'as_get', Scheduler::FLUSH, 'pending', self::NOW, '<=' ), SchedulerCalls::$calls[1], 'a running flush: look for a pending successor' );
		$this->assertSame( array( 'as_single', Scheduler::FLUSH, self::NOW, Scheduler::GROUP, false ), SchedulerCalls::$calls[2], 'a running flush gets a successor, not unique' );
		$running->flush_at( self::NOW, true );
		$this->assertCount( 4, SchedulerCalls::$calls, 'force skips the request memo' );
	}

	public function test_requests_during_a_running_flush_add_one_successor_only(): void {
		// Action Scheduler answers true while a flush runs, also when its successor is already pending.
		SchedulerCalls::$next[ Scheduler::FLUSH ] = true;
		( new ActionScheduler( true ) )->flush_at( self::NOW );
		SchedulerCalls::$next[ Scheduler::FLUSH ] = true;
		( new ActionScheduler( true ) )->flush_at( self::NOW + 10 );
		SchedulerCalls::$next[ Scheduler::FLUSH ] = true;
		( new ActionScheduler( true ) )->flush_at( self::NOW );
		$singles = array_values( array_filter( SchedulerCalls::$calls, static fn( array $c ): bool => 'as_single' === $c[0] ) );
		$this->assertSame( array( array( 'as_single', Scheduler::FLUSH, self::NOW, Scheduler::GROUP, false ) ), $singles, 'one successor for three requests' );

		// A pending successor later than the asked time does not hold back an earlier flush.
		SchedulerCalls::reset();
		SchedulerCalls::$next[ Scheduler::FLUSH ]    = true;
		SchedulerCalls::$pending[ Scheduler::FLUSH ] = array( self::NOW + 3600 );
		( new ActionScheduler( true ) )->flush_at( self::NOW );
		$this->assertSame( array( self::NOW + 3600, self::NOW ), SchedulerCalls::$pending[ Scheduler::FLUSH ] );
	}

	public function test_cleanup_is_daily_and_wp_cron_is_the_fallback(): void {
		$s = new ActionScheduler( true );
		$s->ensure_cleanup( self::NOW );
		$s->ensure_cleanup( self::NOW );
		$this->assertSame( array( 'as_recurring', Scheduler::CLEANUP, self::NOW + 3600, 86400, Scheduler::GROUP, true ), SchedulerCalls::$calls[1] );
		$this->assertCount( 2, SchedulerCalls::$calls );

		SchedulerCalls::reset();
		$cron = new ActionScheduler( false );
		$cron->flush_at( self::NOW + 60 );
		$cron->ensure_cleanup( self::NOW );
		$this->assertSame(
			array(
				array( 'cron_next', Scheduler::FLUSH ),
				array( 'cron_single', Scheduler::FLUSH, self::NOW + 60 ),
				array( 'cron_next', Scheduler::CLEANUP ),
				array( 'cron_recurring', Scheduler::CLEANUP, self::NOW + 3600, 'daily' ),
			),
			SchedulerCalls::$calls
		);
		$cron->flush_at( self::NOW );
		$this->assertSame( array( 'cron_clear', Scheduler::FLUSH ), SchedulerCalls::$calls[5] );

		SchedulerCalls::reset();
		ActionScheduler::unschedule_all();
		$this->assertCount( 4, SchedulerCalls::$calls );
	}

	public function test_deactivation_removes_every_scheduled_job(): void {
		Plugin::deactivate();
		$this->assertSame(
			array(
				array( 'as_unschedule', Scheduler::FLUSH, Scheduler::GROUP ),
				array( 'as_unschedule', Scheduler::CLEANUP, Scheduler::GROUP ),
				array( 'cron_clear', Scheduler::FLUSH ),
				array( 'cron_clear', Scheduler::CLEANUP ),
				array( 'cron_clear', Recheck::HOOK ),
			),
			SchedulerCalls::$calls
		);
	}

	public function test_network_deactivation_removes_the_jobs_of_every_site(): void {
		// Sites 1 and 2 have Action Scheduler tables (WooCommerce active there), site 3 has none: there only the
		// WP-Cron fallback can hold the jobs.
		SchedulerCalls::$sites    = array( 1, 2, 3 );
		SchedulerCalls::$as_sites = array( 1, 2 );
		$wpdb_before              = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']          = new class() {
			public string $prefix = 'wp_';
			public function esc_like( string $text ): string {
				return $text;
			}
			public function prepare( string $query, mixed ...$args ): string {
				return str_replace( '%s', (string) $args[0], $query );
			}
			public function get_var( string $query ): ?string {
				$table = trim( substr( $query, (int) strrpos( $query, ' ' ) + 1 ), "'" );
				foreach ( SchedulerCalls::$as_sites as $id ) {
					if ( ( 1 === $id ? 'wp_' : 'wp_' . $id . '_' ) . 'actionscheduler_actions' === $table ) {
						return $table;
					}
				}
				return null;
			}
		};
		try {
			Plugin::deactivate( true );
		} finally {
			$GLOBALS['wpdb']          = $wpdb_before;
			SchedulerCalls::$sites    = null;
			SchedulerCalls::$as_sites = array();
		}
		$expected = array();
		foreach ( array( 1, 2, 3 ) as $id ) {
			$expected[] = array( 'switch_to_blog', $id );
			if ( 3 !== $id ) {
				$expected[] = array( 'as_unschedule', Scheduler::FLUSH, Scheduler::GROUP );
				$expected[] = array( 'as_unschedule', Scheduler::CLEANUP, Scheduler::GROUP );
			}
			$expected[] = array( 'cron_clear', Scheduler::FLUSH );
			$expected[] = array( 'cron_clear', Scheduler::CLEANUP );
			$expected[] = array( 'cron_clear', Recheck::HOOK );
			$expected[] = array( 'restore_current_blog' );
		}
		$this->assertSame( $expected, SchedulerCalls::$calls );
	}

	public function test_deactivation_on_one_site_of_a_network_stays_on_that_site(): void {
		SchedulerCalls::$sites = array( 1, 2, 3 );
		try {
			Plugin::deactivate( false );
		} finally {
			SchedulerCalls::$sites = null;
		}
		$this->assertNotContains( array( 'switch_to_blog', 2 ), SchedulerCalls::$calls );
		$this->assertContains( array( 'cron_clear', Recheck::HOOK ), SchedulerCalls::$calls );
	}

	public function test_queue_state_probe_times(): void {
		$state = new QueueState( new ArrayOptionStore() );
		$this->assertSame( 0, $state->probe_at() );
		$state->pause( '404', self::NOW );
		$this->assertSame( self::NOW + QueueState::PROBE_FIRST, $state->probe_at() );
		$state->probe_failed( self::NOW );
		$this->assertSame( self::NOW + 2 * QueueState::PROBE_FIRST, $state->probe_at() );
		$state->probe_failed( self::NOW );
		$this->assertSame( self::NOW + 4 * QueueState::PROBE_FIRST, $state->probe_at() );
		for ( $i = 0; $i < 30; $i++ ) {
			$state->probe_failed( self::NOW );
		}
		$this->assertSame( self::NOW + QueueState::PROBE_MAX, $state->probe_at() );
		$state->resume();
		$this->assertFalse( $state->paused() );
		$this->assertSame( 0, $state->probe_at() );
	}

	public function test_queue_state_pause_after_a_probe_resume(): void {
		$store = new ArrayOptionStore();
		$state = new QueueState( $store );
		$state->pause( '404', self::NOW );
		$at = $state->probe_at();

		// Resumed by the automatic key check and refused again within the hour: the backoff continues.
		$state->resume_after_probe( $at );
		$this->assertFalse( $state->paused() );
		$this->assertSame( 0, $state->probe_at() );
		$this->assertSame( $at, $store->get( QueueState::OPTION )['probe_resumed_at'] );
		$state->pause( '404', $at + QueueState::PROBE_FIRST - 1 );
		$this->assertSame( $at + QueueState::PROBE_FIRST - 1 + 2 * QueueState::PROBE_FIRST, $state->probe_at() );
		$this->assertArrayNotHasKey( 'probe_resumed_at', $store->get( QueueState::OPTION ), 'used once' );
		$state->resume_after_probe( $at );
		$state->pause( '404', $at );
		$this->assertSame( $at + 4 * QueueState::PROBE_FIRST, $state->probe_at() );
		for ( $i = 0; $i < 30; $i++ ) {
			$state->resume_after_probe( $at );
			$state->pause( '404', $at );
		}
		$this->assertSame( $at + QueueState::PROBE_MAX, $state->probe_at() );

		// Refused one hour or more after that resume: a new problem, one hour again.
		$state->resume_after_probe( $at );
		$state->pause( '404', $at + QueueState::PROBE_FIRST );
		$this->assertSame( $at + 2 * QueueState::PROBE_FIRST, $state->probe_at() );

		// A clock that went back does not continue the backoff.
		$state->resume_after_probe( $at );
		$state->pause( '404', $at - 1 );
		$this->assertSame( $at - 1 + QueueState::PROBE_FIRST, $state->probe_at() );

		// After a manual resume ("Send test") the next pause starts at one hour, and nothing is left behind.
		$state->resume_after_probe( $at );
		$state->resume();
		$this->assertSame( array( 'paused' => false ), array_intersect_key( $store->get( QueueState::OPTION ), array( 'paused' => 1, 'probes' => 1, 'probe_at' => 1, 'probe_resumed_at' => 1 ) ) );
		$state->pause( '404', $at );
		$this->assertSame( $at + QueueState::PROBE_FIRST, $state->probe_at() );
	}
}
