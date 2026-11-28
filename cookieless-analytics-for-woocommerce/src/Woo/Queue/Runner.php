<?php
/**
 * Sends due outbox rows through the keyed endpoint.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\AgentClient;
use Infinitnet\CookielessAnalyticsWP\Engine\AgentResult;
use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Support\Logger;
use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderSnapshot;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\PayloadBuilder;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Reconciler;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;

/**
 * The `cawp_flush` action. One runner at a time (single flight lock), up to 10 calls of up to 20 items per run.
 * Each due row is checked again against the live order (Reconciler::need()), built into items and packed into a
 * call; a row's items always share one call, so a purchase, its `purchase_item` events and its checkout steps may
 * travel together, while a refund or void only becomes due after its purchase was acknowledged.
 *
 * Answers:
 *
 * - stored or duplicate: row sent, reported state updated, session id removed;
 * - `invalid_sid`: session id removed, sent again in the same run (with a recorded privacy signal the shopper
 *   counts as objected, so the objection policy applies);
 * - `invalid_ts`: sent once more without `ts`, then failed;
 * - any other per item reason (`unknown_order` among them): failed, final;
 * - 429: wait `Retry-After`, not an attempt;
 * - configuration problem (404, `unknown_site`, `site_not_allowed`, 401/403, redirect): queue paused, rows kept;
 *   a paused run repeats the "Send test" key check one hour after the pause, then at doubling intervals up to a
 *   day, and resumes on a pass; a pause less than an hour after such a resume continues the doubling instead of
 *   starting at one hour again (`QueueState::resume_after_probe()`);
 * - network error, timeout, 5xx: retried with growing delays, given up after 7 days; checkout steps and
 *   `purchase_item` events are not retried, because the first attempt may have been stored.
 *
 * Every run first deletes session ids reported 24 hours ago or earlier, whatever stops it later (pause, missing
 * configuration, a 429 wait, another runner), and keeps a run scheduled for the moment the next session id
 * expires, so an id never waits longer than that, also on a quiet store or with a paused queue.
 */
final class Runner {

	/** Lock name of the runner. */
	public const LOCK = 'flush';

	/** Lock time to live in seconds; extended after every call. */
	public const LOCK_TTL = 120;

	/** Rows read per run. */
	public const BATCH_ROWS = 200;

	/** Pause before the next run after a run used all its calls, so the engine's default rate is kept. */
	public const PACE = 10;

	/**
	 * Outbox.
	 *
	 * @var OutboxStore
	 */
	private OutboxStore $outbox;

	/**
	 * Orders.
	 *
	 * @var OrderStore
	 */
	private OrderStore $orders;

	/**
	 * Keyed client.
	 *
	 * @var AgentClient
	 */
	private AgentClient $client;

	/**
	 * Payload builder.
	 *
	 * @var PayloadBuilder
	 */
	private PayloadBuilder $builder;

	/**
	 * Order filter.
	 *
	 * @var OrderFilter
	 */
	private OrderFilter $filter;

	/**
	 * Reconciler, run again for every order whose report changed.
	 *
	 * @var Reconciler
	 */
	private Reconciler $reconciler;

	/**
	 * Queue state.
	 *
	 * @var QueueState
	 */
	private QueueState $state;

	/**
	 * Scheduling.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Single flight lock.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Debug log; codes and counts only.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param OutboxStore    $outbox     Outbox.
	 * @param OrderStore     $orders     Orders.
	 * @param AgentClient    $client     Keyed client.
	 * @param PayloadBuilder $builder    Payload builder.
	 * @param OrderFilter    $filter     Order filter.
	 * @param Reconciler     $reconciler Reconciler.
	 * @param QueueState     $state      Queue state.
	 * @param Scheduler      $scheduler  Scheduling.
	 * @param Lock           $lock       Lock.
	 * @param Clock          $clock      Time source.
	 * @param Logger         $logger     Debug log.
	 */
	public function __construct( OutboxStore $outbox, OrderStore $orders, AgentClient $client, PayloadBuilder $builder, OrderFilter $filter, Reconciler $reconciler, QueueState $state, Scheduler $scheduler, Lock $lock, Clock $clock, Logger $logger ) {
		$this->outbox     = $outbox;
		$this->orders     = $orders;
		$this->client     = $client;
		$this->builder    = $builder;
		$this->filter     = $filter;
		$this->reconciler = $reconciler;
		$this->state      = $state;
		$this->scheduler  = $scheduler;
		$this->lock       = $lock;
		$this->clock      = $clock;
		$this->logger     = $logger;
	}

	/**
	 * One run. Hook callback of `cawp_flush`.
	 *
	 * @return array{calls: int, sent: int, failed: int, stopped: string} Summary.
	 */
	public function run(): array {
		$summary = array(
			'calls'   => 0,
			'sent'    => 0,
			'failed'  => 0,
			'stopped' => '',
		);
		$now     = $this->clock->now();
		$this->outbox->expire_sids( self::sid_cutoff( $now ) );
		$this->scheduler->ensure_cleanup( $now );
		if ( $this->state->paused() && ! ( $this->state->probe_at() <= $now && $this->client->configured() && $this->probe( $now ) ) ) {
			$summary['stopped'] = 'paused';
			$this->keep_expiry( $this->state->probe_at() > $now ? $this->state->probe_at() : null );
			return $summary;
		}
		if ( ! $this->client->configured() ) {
			// Only a row that waits for sending makes the missing connection an error: on a fresh install (activation
			// schedules a run) the Status tab shows no error before anything was entered.
			if ( null !== $this->outbox->next_due_at() ) {
				$this->state->error( 'not_configured', $now );
			}
			$summary['stopped'] = 'not_configured';
			$this->keep_expiry( null );
			return $summary;
		}
		$wait = $this->state->wait_until();
		if ( $wait > $now ) {
			$this->keep_expiry( $wait );
			$summary['stopped'] = 'waiting';
			return $summary;
		}
		$token = $this->lock->acquire( self::LOCK, self::LOCK_TTL );
		if ( null === $token ) {
			$summary['stopped'] = 'locked';
			return $summary;
		}
		try {
			$summary = $this->send_rows( $summary, $token );
		} finally {
			$this->lock->release( self::LOCK, $token );
		}
		$this->reschedule( $summary );
		$this->logger->debug( 'Order queue run.', $summary );
		return $summary;
	}

	/**
	 * Session ids reported before this time are deleted: an id reported exactly 24 hours ago is expired, as in
	 * `PayloadBuilder::session()`.
	 *
	 * @param int $now Current time.
	 * @return int
	 */
	public static function sid_cutoff( int $now ): int {
		return $now - Limits::SESSION_ID_TTL + 1;
	}

	/**
	 * The "Send test" key check of a paused queue. A pass resumes the queue.
	 *
	 * @param int $now Current time.
	 * @return bool Whether the queue was resumed.
	 */
	private function probe( int $now ): bool {
		$result = $this->client->send_test();
		if ( $result->test_passed() ) {
			$this->state->record_test( 'ok', $now );
			$this->state->resume_after_probe( $now );
			return true;
		}
		$this->state->record_test( Control::test_code( $result ), $now );
		$this->state->probe_failed( $now );
		return false;
	}

	/**
	 * Schedules the next run at the given time or when the next session id expires, whichever comes first.
	 *
	 * @param int|null $at Time of a run that is needed anyway, or null.
	 */
	private function keep_expiry( ?int $at ): void {
		$oldest = $this->outbox->oldest_sid_at();
		$expiry = null === $oldest ? null : $oldest + Limits::SESSION_ID_TTL;
		$times  = array_filter( array( $at, $expiry ), static fn( ?int $t ): bool => null !== $t );
		if ( array() !== $times ) {
			$this->scheduler->flush_at( min( $times ), true );
		}
	}

	/**
	 * Sends rows until nothing is due, the call limit is reached or an answer stops the run.
	 *
	 * @param array{calls: int, sent: int, failed: int, stopped: string} $summary Summary so far.
	 * @param string                                                     $token   Lock token.
	 * @return array{calls: int, sent: int, failed: int, stopped: string}
	 */
	private function send_rows( array $summary, string $token ): array {
		$queue   = $this->outbox->due( $this->clock->now(), self::BATCH_ROWS );
		$reloads = 0;
		while ( true ) {
			if ( array() === $queue ) {
				// Rows released by this run (refunds and voids whose purchase was just acknowledged) go in a later
				// call of the same run.
				if ( $reloads >= 3 || 0 === $summary['calls'] || $summary['calls'] >= Limits::MAX_CALLS_PER_RUN ) {
					break;
				}
				++$reloads;
				$queue = $this->outbox->due( $this->clock->now(), self::BATCH_ROWS );
				if ( array() === $queue ) {
					break;
				}
			}
			if ( $summary['calls'] >= Limits::MAX_CALLS_PER_RUN ) {
				$summary['stopped'] = 'limit';
				break;
			}
			$now    = $this->clock->now();
			$batch  = array();
			$events = array();
			while ( array() !== $queue ) {
				$prepared = $this->prepare( $queue[0], $now );
				if ( null === $prepared ) {
					array_shift( $queue );
					continue;
				}
				if ( count( $events ) + count( $prepared['items'] ) > Limits::MAX_EVENTS_PER_CALL ) {
					break;
				}
				array_shift( $queue );
				$prepared['start'] = count( $events );
				foreach ( $prepared['items'] as $item ) {
					$events[] = $item['item'];
				}
				$batch[] = $prepared;
			}
			if ( array() === $events ) {
				break;
			}
			$result = $this->client->send( $events );
			++$summary['calls'];
			$resend = $this->handle( $result, $batch, $summary );
			if ( '' !== $summary['stopped'] ) {
				break;
			}
			$queue = array_merge( $resend, $queue );
			$this->lock->extend( self::LOCK, $token, self::LOCK_TTL );
		}
		return $summary;
	}

	/**
	 * Checks a row against the live order and builds its items. Rows that need no call are finished here.
	 *
	 * @param Row $row Row.
	 * @param int $now Current time.
	 * @return array{row: Row, order: OrderSnapshot|null, reported: ReportedState, items: list<array{item: array<string, mixed>, role: string}>, start: int}|null Null when the row needs no call.
	 */
	private function prepare( Row $row, int $now ): ?array {
		$order              = $this->orders->snapshot( $row->order_id );
		$reported           = null === $order ? new ReportedState() : $this->orders->reported( $row->order_id );
		list( $need, $why ) = Reconciler::need( $row, $order, $reported, $this->filter, $now );
		if ( Reconciler::NEED_DONE === $need ) {
			$this->finish( $row, Row::SENT, '', $now );
			return null;
		}
		if ( Reconciler::NEED_HOLD === $need ) {
			$this->finish( $row, Row::HELD, '', $now );
			return null;
		}
		if ( Reconciler::NEED_SKIP === $need ) {
			$this->finish( $row, Row::SKIPPED, $why, $now );
			return null;
		}
		$items = $this->items( $row, $order, $reported, $now );
		if ( array() === $items ) {
			$this->finish( $row, Row::SKIPPED, 'no_session', $now );
			return null;
		}
		return array(
			'row'      => $row,
			'order'    => $order,
			'reported' => $reported,
			'items'    => $items,
			'start'    => 0,
		);
	}

	/**
	 * Items of a row that must be sent.
	 *
	 * @param Row                $row      Row.
	 * @param OrderSnapshot|null $order    Order.
	 * @param ReportedState      $reported Reported state.
	 * @param int                $now      Current time.
	 * @return list<array{item: array<string, mixed>, role: string}>
	 */
	private function items( Row $row, ?OrderSnapshot $order, ReportedState $reported, int $now ): array {
		$main = static fn( array $item ): array => array(
			array(
				'item' => $item,
				'role' => PayloadBuilder::ROLE_MAIN,
			),
		);
		switch ( $row->op ) {
			case Row::OP_SALE:
				return null === $order ? array() : $this->builder->sale( $row, $order, ! $reported->reported(), $now );
			case Row::OP_REFUND:
				$refund = null === $order ? null : $order->refund( (int) $row->ref );
				return null === $refund ? array() : $main( $this->builder->refund( $row, $reported, (float) $refund['amount'], (int) $refund['ts'], $now ) );
			case Row::OP_VOID:
				if ( $reported->reported() ) {
					return $main( $this->builder->void( $reported->name, $reported->ref ) );
				}
				$parts = explode( '|', $row->meta );
				return 2 === count( $parts ) && Limits::is_event_name( $parts[0] ) && Limits::is_oid( $parts[1] ) ? $main( $this->builder->void( $parts[0], $parts[1] ) ) : array();
			case Row::OP_PLACED:
				$out = array();
				foreach ( null === $order ? array() : $this->builder->placed( $row, $order, $now ) as $item ) {
					$out[] = array(
						'item' => $item,
						'role' => PayloadBuilder::ROLE_EXTRA,
					);
				}
				return $out;
		}
		return array();
	}

	/**
	 * Acts on the answer of one call.
	 *
	 * @param AgentResult                                                $result  Answer.
	 * @param list<array<string, mixed>>                                 $batch   Prepared rows of the call.
	 * @param array{calls: int, sent: int, failed: int, stopped: string} $summary Summary, updated.
	 * @return list<Row> Rows to send again in this run.
	 */
	private function handle( AgentResult $result, array $batch, array &$summary ): array {
		$now = $this->clock->now();
		switch ( $result->kind ) {
			case AgentResult::KIND_OK:
				return $this->handle_ok( $result, $batch, $summary, $now );
			case AgentResult::KIND_RATE_LIMITED:
				$this->state->wait( $now + (int) $result->retry_after, $now );
				$summary['stopped'] = 'rate_limited';
				return array();
			case AgentResult::KIND_CONFIG:
				$this->state->pause( $result->code, $now );
				$summary['stopped'] = 'paused';
				return array();
			case AgentResult::KIND_NOT_CONFIGURED:
				$this->state->error( 'not_configured', $now );
				$summary['stopped'] = 'not_configured';
				return array();
			case AgentResult::KIND_INVALID:
				$this->state->error( $result->code, $now );
				foreach ( $batch as $entry ) {
					$this->finish( $entry['row'], Row::FAILED, $result->code, $now );
					++$summary['failed'];
				}
				return array();
		}
		// Network error, timeout, 5xx or an answer that is not the engine's.
		$this->state->error( $result->code, $now );
		foreach ( $batch as $entry ) {
			$this->retry_later( $entry['row'], count( $entry['items'] ) > 1, $result->code, $now, $summary );
		}
		$summary['stopped'] = 'retry';
		return array();
	}

	/**
	 * Acts on per item results.
	 *
	 * @param AgentResult                                                $result  Answer.
	 * @param list<array<string, mixed>>                                 $batch   Prepared rows.
	 * @param array{calls: int, sent: int, failed: int, stopped: string} $summary Summary, updated.
	 * @param int                                                        $now     Current time.
	 * @return list<Row> Rows to send again.
	 */
	private function handle_ok( AgentResult $result, array $batch, array &$summary, int $now ): array {
		$resend  = array();
		$touched = array();
		foreach ( $batch as $entry ) {
			$row = $entry['row'];
			if ( Row::OP_PLACED === $row->op ) {
				// Sent at most once, whatever the answer.
				$reported         = $this->orders->reported( $row->order_id );
				$reported->placed = true;
				$this->orders->save_reported( $row->order_id, $reported );
				$this->finish( $row, Row::SENT, '', $now );
				++$summary['sent'];
				continue;
			}
			$reason = $result->rejection( (int) $entry['start'] );
			if ( null === $reason ) {
				$this->acknowledge( $entry, $now );
				$touched[ $row->order_id ] = true;
				++$summary['sent'];
				continue;
			}
			if ( 'invalid_sid' === $reason && null !== $row->sid ) {
				$row->sid    = null;
				$row->sid_at = null;
				if ( $row->has( Row::FLAG_SIGNAL ) ) {
					$row->flags |= Row::FLAG_OBJECTED;
					// Kept on the order too, for renewals and for a sale row written after this one is gone.
					$this->orders->save_objected( $row->order_id );
				}
				$row->last_error = $reason;
				$this->outbox->update( $row );
				$resend[] = $row;
				continue;
			}
			if ( 'invalid_ts' === $reason && ! $row->has( Row::FLAG_NO_TS ) ) {
				$row->flags     |= Row::FLAG_NO_TS;
				$row->last_error = $reason;
				$this->outbox->update( $row );
				$resend[] = $row;
				continue;
			}
			$this->state->error( $reason, $now );
			$this->finish( $row, Row::FAILED, $reason, $now );
			++$summary['failed'];
		}
		// A purchase that is now reported releases its held refunds and voids; a change made while it was in
		// flight is queued again.
		foreach ( array_keys( $touched ) as $order_id ) {
			$this->reconciler->evaluate( (int) $order_id );
		}
		return $resend;
	}

	/**
	 * Records a stored or duplicate main item.
	 *
	 * @param array<string, mixed> $entry Prepared row.
	 * @param int                  $now   Current time.
	 */
	private function acknowledge( array $entry, int $now ): void {
		$row  = $entry['row'];
		$main = $entry['items'][0]['item'];
		// Read again: the reported state may have changed since the row was prepared (an earlier row of this call).
		$reported = $this->orders->reported( $row->order_id );
		switch ( $row->op ) {
			case Row::OP_SALE:
				$first = ! $reported->reported();
				$reported->record_sale( (string) $main['name'], (string) $main['oid'], (float) $main['val'], (string) $main['cur'], $now );
				if ( $first ) {
					$this->state->count_purchase( isset( $main['sid'] ), $now );
				}
				break;
			case Row::OP_REFUND:
				$reported->record_refund( $row->ref, $now );
				break;
			case Row::OP_VOID:
				if ( $reported->reported() ) {
					$reported->record_void( $now );
				}
				break;
		}
		if ( $reported->reported() ) {
			$this->orders->save_reported( $row->order_id, $reported );
		}
		$this->finish( $row, Row::SENT, '', $now );
	}

	/**
	 * Schedules a failed send again, or gives it up.
	 *
	 * @param Row                                                        $row       Row.
	 * @param bool                                                       $had_items Whether the send carried more than the main item.
	 * @param string                                                     $code      Error code.
	 * @param int                                                        $now       Current time.
	 * @param array{calls: int, sent: int, failed: int, stopped: string} $summary   Summary, updated.
	 */
	private function retry_later( Row $row, bool $had_items, string $code, int $now, array &$summary ): void {
		if ( Row::OP_PLACED === $row->op ) {
			$this->finish( $row, Row::SKIPPED, $code, $now );
			return;
		}
		if ( Row::OP_SALE === $row->op && $had_items ) {
			$row->flags |= Row::FLAG_NO_ITEMS;
		}
		++$row->attempts;
		if ( Backoff::give_up( $row->created, $now ) ) {
			$this->finish( $row, Row::FAILED, $code, $now );
			++$summary['failed'];
			return;
		}
		$row->last_error = $code;
		$row->next_at    = $now + Backoff::delay( $row->attempts );
		$row->updated    = $now;
		$this->outbox->update( $row );
	}

	/**
	 * Ends a row's current send: new state, error code; a finished row forgets its session id.
	 *
	 * @param Row    $row   Row.
	 * @param string $state New state.
	 * @param string $error Error code.
	 * @param int    $now   Current time.
	 */
	private function finish( Row $row, string $state, string $error, int $now ): void {
		$row->state      = $state;
		$row->last_error = $error;
		$row->updated    = $now;
		$row->next_at    = $now;
		if ( Row::HELD !== $state ) {
			$row->sid    = null;
			$row->sid_at = null;
		}
		$this->outbox->update( $row );
	}

	/**
	 * Schedules the next run.
	 *
	 * @param array{calls: int, sent: int, failed: int, stopped: string} $summary Summary of this run.
	 */
	private function reschedule( array $summary ): void {
		$now = $this->clock->now();
		if ( 'paused' === $summary['stopped'] ) {
			$this->keep_expiry( $this->state->probe_at() );
			return;
		}
		if ( 'not_configured' === $summary['stopped'] ) {
			$this->keep_expiry( null );
			return;
		}
		if ( 'rate_limited' === $summary['stopped'] ) {
			$this->keep_expiry( $this->state->wait_until() );
			return;
		}
		$next = $this->outbox->next_due_at();
		if ( null === $next ) {
			$this->keep_expiry( null );
			return;
		}
		$earliest = 'limit' === $summary['stopped'] ? $now + self::PACE : $now;
		$this->keep_expiry( max( $next, $earliest ) );
	}
}
