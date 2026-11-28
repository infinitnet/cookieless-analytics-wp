<?php
/**
 * Compares an order with what was reported and queues the difference.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\OrderPolicy;
use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\OutboxStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;

/**
 * One function decides what an order still needs in the engine: `decide()` compares the order with its reported
 * state and its outbox rows and returns the operations to queue or the waiting rows to drop. `evaluate()` applies
 * that; it runs from every order hook and is safe to run any number of times (the outbox key and the row states
 * make a repeat a no-op). `need()` repeats the check for one row right before it is sent, because the order may
 * have changed since it was queued.
 *
 * | Situation                                                     | Operation                         |
 * |---------------------------------------------------------------|-----------------------------------|
 * | Countable order, nothing reported                             | `sale` due                        |
 * | Refund of a reported order (or of one whose sale waits)       | `refund` due (held until the sale)|
 * | Reported order cancelled, failed, trashed or deleted          | `void` due                        |
 * | Reported order's total or currency changed, first report < 6 days | `sale` again (engine replaces)|
 * | Voided order countable again, first report < 6 days           | `sale` again                      |
 * | Order never reported (wrong source, role, status, setting)    | nothing, also for its refunds     |
 */
final class Reconciler {

	public const NEED_SEND = 'send';
	public const NEED_DONE = 'done';
	public const NEED_HOLD = 'hold';
	public const NEED_SKIP = 'skip';

	/** Statuses after which an unreported order will not become countable on its own. */
	private const FINAL_UNREPORTED = array( 'cancelled', 'failed', 'refunded', 'trash' );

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
	 * Order filter.
	 *
	 * @var OrderFilter
	 */
	private OrderFilter $filter;

	/**
	 * Runner scheduling.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Whether the connection is set up (engine origin and API key); without it nothing is queued.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $configured;

	/**
	 * Constructor.
	 *
	 * @param OutboxStore $outbox     Outbox.
	 * @param OrderStore  $orders     Orders.
	 * @param OrderFilter $filter     Order filter.
	 * @param Scheduler   $scheduler  Runner scheduling.
	 * @param Clock       $clock      Time source.
	 * @param \Closure    $configured Whether the connection is set up.
	 */
	public function __construct( OutboxStore $outbox, OrderStore $orders, OrderFilter $filter, Scheduler $scheduler, Clock $clock, \Closure $configured ) {
		$this->outbox     = $outbox;
		$this->orders     = $orders;
		$this->filter     = $filter;
		$this->scheduler  = $scheduler;
		$this->clock      = $clock;
		$this->configured = $configured;
	}

	/**
	 * Evaluates an order by id. An order that does not exist is left alone (a deletion is evaluated from the
	 * order object before it goes, see evaluate_snapshot()).
	 *
	 * @param int $order_id Order id.
	 */
	public function evaluate( int $order_id ): void {
		$order = $this->orders->snapshot( $order_id );
		if ( null === $order ) {
			return;
		}
		$this->evaluate_snapshot( $order, $this->orders->reported( $order_id ) );
	}

	/**
	 * Evaluates an order from its values and reported state.
	 *
	 * @param OrderSnapshot $order    Order.
	 * @param ReportedState $reported Reported state.
	 * @return list<array{action: string, op: string, ref: string, state: string, reason: string}> What was applied.
	 */
	public function evaluate_snapshot( OrderSnapshot $order, ReportedState $reported ): array {
		if ( $order->id <= 0 || ! ( $this->configured )() ) {
			return array();
		}
		$now     = $this->clock->now();
		$rows    = $this->outbox->for_order( $order->id );
		$actions = self::decide( $order, $reported, $rows, $this->filter, $now );
		$due     = false;
		foreach ( $actions as $action ) {
			$due = $this->apply( $order, $reported, $rows, $action, $now ) || $due;
		}
		if ( $due ) {
			$this->scheduler->flush_at( $now );
		}
		return $actions;
	}

	/**
	 * What an order still needs.
	 *
	 * @param OrderSnapshot $order    Order.
	 * @param ReportedState $reported Reported state.
	 * @param Row[]         $rows     Outbox rows of the order.
	 * @param OrderFilter   $filter   Order filter.
	 * @param int           $now      Current time.
	 * @return list<array{action: string, op: string, ref: string, state: string, reason: string}> Actions `queue`
	 *         (op, ref, state due or held) and `skip` (a waiting row with its reason).
	 */
	public static function decide( OrderSnapshot $order, ReportedState $reported, array $rows, OrderFilter $filter, int $now ): array {
		$sale     = self::find( $rows, Row::OP_SALE, '' );
		$objected = ( null !== $sale && $sale->has( Row::FLAG_OBJECTED ) ) || $order->objected;
		$rule     = $filter->rule_out( $order, $objected );
		$out      = array();

		if ( ! $reported->reported() ) {
			if ( OrderPolicy::SKIP_NONE !== $rule || in_array( $order->status, self::FINAL_UNREPORTED, true ) || $order->removed() ) {
				$reason = OrderPolicy::SKIP_NONE !== $rule ? $rule : OrderPolicy::SKIP_STATUS;
				foreach ( $rows as $row ) {
					if ( $row->waiting() ) {
						$out[] = self::action( 'skip', $row->op, $row->ref, Row::SKIPPED, $reason );
					}
				}
				return $out;
			}
			if ( ! $filter->countable( $order ) ) {
				// Pending, on hold when not counted, a draft: a held sale row waits for a countable status.
				return $out;
			}
			if ( ! Currencies::listed( $order->currency ) ) {
				return array( self::action( 'queue', Row::OP_SALE, '', Row::SKIPPED, 'unlisted_currency' ) );
			}
			$out[] = self::action( 'queue', Row::OP_SALE, '', Row::DUE );
			foreach ( $order->refunds as $refund ) {
				if ( $refund['amount'] > 0 ) {
					$out[] = self::action( 'queue', Row::OP_REFUND, (string) $refund['id'], Row::HELD );
				}
			}
			return $out;
		}

		if ( OrderPolicy::SKIP_DISABLED === $rule ) {
			return $out;
		}
		$in_window = $now - $reported->at <= Limits::CORRECTION_WINDOW;
		if ( $reported->voided ) {
			if ( ! $order->voids() && $filter->countable( $order ) && OrderPolicy::SKIP_NONE === $rule && $in_window && Currencies::listed( $order->currency ) ) {
				$out[] = self::action( 'queue', Row::OP_SALE, '', Row::DUE );
			}
			return $out;
		}
		if ( $order->voids() ) {
			return array( self::action( 'queue', Row::OP_VOID, '', Row::DUE ) );
		}
		foreach ( $order->refunds as $refund ) {
			if ( $refund['amount'] > 0 && ! $reported->has_refund( (string) $refund['id'] ) ) {
				$out[] = self::action( 'queue', Row::OP_REFUND, (string) $refund['id'], Row::DUE );
			}
		}
		if ( $filter->countable( $order ) && $in_window && Currencies::listed( $order->currency ) && $reported->differs( $order->total, $order->currency ) ) {
			$out[] = self::action( 'queue', Row::OP_SALE, '', Row::DUE );
		}
		return $out;
	}

	/**
	 * Whether a row still has to be sent, right before sending.
	 *
	 * @param Row                $row      Row.
	 * @param OrderSnapshot|null $order    Order; null when it no longer exists.
	 * @param ReportedState      $reported Reported state.
	 * @param OrderFilter        $filter   Order filter.
	 * @param int                $now      Current time.
	 * @return array{0: string, 1: string} A NEED_* constant and a reason for NEED_SKIP.
	 */
	public static function need( Row $row, ?OrderSnapshot $order, ReportedState $reported, OrderFilter $filter, int $now ): array {
		$objected = $row->has( Row::FLAG_OBJECTED ) || ( null !== $order && $order->objected );
		switch ( $row->op ) {
			case Row::OP_PLACED:
				if ( $reported->placed ) {
					return array( self::NEED_DONE, '' );
				}
				if ( null === $order ) {
					return array( self::NEED_SKIP, 'order_missing' );
				}
				$rule = $filter->rule_out( $order, $objected );
				if ( OrderPolicy::SKIP_NONE !== $rule ) {
					return array( self::NEED_SKIP, $rule );
				}
				return null === PayloadBuilder::session( $row, $now ) ? array( self::NEED_SKIP, 'no_session' ) : array( self::NEED_SEND, '' );

			case Row::OP_SALE:
				if ( null === $order ) {
					return array( self::NEED_SKIP, 'order_missing' );
				}
				if ( ! Currencies::listed( $order->currency ) ) {
					return array( self::NEED_SKIP, 'unlisted_currency' );
				}
				$rule = $filter->rule_out( $order, $objected );
				if ( ! $reported->reported() ) {
					if ( OrderPolicy::SKIP_NONE !== $rule ) {
						return array( self::NEED_SKIP, $rule );
					}
					if ( $filter->countable( $order ) ) {
						return array( self::NEED_SEND, '' );
					}
					return in_array( $order->status, self::FINAL_UNREPORTED, true ) || $order->removed() ? array( self::NEED_SKIP, OrderPolicy::SKIP_STATUS ) : array( self::NEED_HOLD, '' );
				}
				if ( ! $filter->countable( $order ) || ( $reported->voided && OrderPolicy::SKIP_NONE !== $rule ) ) {
					return array( self::NEED_SKIP, OrderPolicy::SKIP_STATUS );
				}
				if ( ! $reported->voided && ! $reported->differs( $order->total, $order->currency ) ) {
					return array( self::NEED_DONE, '' );
				}
				return $now - $reported->at <= Limits::CORRECTION_WINDOW ? array( self::NEED_SEND, '' ) : array( self::NEED_SKIP, 'window' );

			case Row::OP_REFUND:
				if ( ! $reported->reported() ) {
					return array( self::NEED_HOLD, '' );
				}
				if ( $reported->has_refund( $row->ref ) ) {
					return array( self::NEED_DONE, '' );
				}
				if ( $reported->voided ) {
					return array( self::NEED_SKIP, 'voided' );
				}
				$refund = null === $order ? null : $order->refund( (int) $row->ref );
				return null === $refund || $refund['amount'] <= 0 ? array( self::NEED_SKIP, 'refund_missing' ) : array( self::NEED_SEND, '' );

			case Row::OP_VOID:
				if ( null === $order ) {
					return '' !== $row->meta ? array( self::NEED_SEND, '' ) : array( self::NEED_SKIP, 'order_missing' );
				}
				if ( ! $reported->reported() ) {
					return '' !== $row->meta && $order->deleted ? array( self::NEED_SEND, '' ) : array( self::NEED_SKIP, 'not_reported' );
				}
				if ( $reported->voided ) {
					return array( self::NEED_DONE, '' );
				}
				return $order->voids() ? array( self::NEED_SEND, '' ) : array( self::NEED_SKIP, 'restored' );
		}
		return array( self::NEED_SKIP, 'unknown_op' );
	}

	/**
	 * Applies one action.
	 *
	 * @param OrderSnapshot                                                                 $order    Order.
	 * @param ReportedState                                                                 $reported Reported state.
	 * @param Row[]                                                                         $rows     Rows of the order.
	 * @param array{action: string, op: string, ref: string, state: string, reason: string} $action   Action.
	 * @param int                                                                           $now      Current time.
	 * @return bool Whether a row became due.
	 */
	private function apply( OrderSnapshot $order, ReportedState $reported, array $rows, array $action, int $now ): bool {
		$existing = self::find( $rows, $action['op'], $action['ref'] );
		if ( 'skip' === $action['action'] ) {
			if ( null !== $existing ) {
				$this->outbox->move( $existing->id, array( Row::HELD, Row::DUE ), Row::SKIPPED, $now, $action['reason'] );
			}
			return false;
		}
		$meta = Row::OP_VOID === $action['op'] && $order->deleted && $reported->reported() ? $reported->name . '|' . $reported->ref : '';
		if ( Row::SKIPPED === $action['state'] && null !== $existing ) {
			$this->outbox->move( $existing->id, array( Row::HELD, Row::DUE ), Row::SKIPPED, $now, $action['reason'] );
			return false;
		}
		if ( null === $existing ) {
			$row             = new Row( $order->id, $action['op'], $action['ref'], $action['state'], $now );
			$row->event_ts   = self::event_time( $order, $action['op'], $action['ref'], $now );
			$row->last_error = $action['reason'];
			$row->meta       = $meta;
			if ( Row::OP_SALE === $action['op'] && $order->objected ) {
				// A sale row written after the placement row is gone (or for an order that never had one, such as a
				// renewal) keeps the objection stored on the order.
				$row->flags |= Row::FLAG_OBJECTED;
			}
			return $this->outbox->insert( $row ) && Row::DUE === $action['state'];
		}
		if ( Row::DUE !== $action['state'] ) {
			return false;
		}
		if ( Row::OP_SALE === $existing->op && $order->objected && ! $existing->has( Row::FLAG_OBJECTED ) ) {
			$existing->flags |= Row::FLAG_OBJECTED;
			$existing->sid    = null;
			$existing->sid_at = null;
			$this->outbox->update( $existing );
		}
		if ( '' !== $meta && $meta !== $existing->meta ) {
			$existing->meta = $meta;
			$this->outbox->update( $existing );
		}
		if ( Row::HELD === $existing->state ) {
			return $this->outbox->move( $existing->id, array( Row::HELD ), Row::DUE, $now );
		}
		// A sale (correction, report after a void, a failed payment paid later, a pending order paid after its held
		// row expired) and a void (after a restore) can be needed again after they were sent or skipped; a refund id
		// and the checkout steps are sent once. Failed rows wait for "Retry failed".
		if ( in_array( $existing->state, array( Row::SENT, Row::SKIPPED ), true ) && in_array( $existing->op, array( Row::OP_SALE, Row::OP_VOID ), true ) ) {
			return $this->outbox->move( $existing->id, array( Row::SENT, Row::SKIPPED ), Row::DUE, $now, '', true );
		}
		return false;
	}

	/**
	 * Event time stored with a new row.
	 *
	 * @param OrderSnapshot $order Order.
	 * @param string        $op    Operation.
	 * @param string        $ref   Reference.
	 * @param int           $now   Current time.
	 * @return int
	 */
	private static function event_time( OrderSnapshot $order, string $op, string $ref, int $now ): int {
		if ( Row::OP_REFUND === $op ) {
			$refund = $order->refund( (int) $ref );
			return null === $refund || $refund['ts'] <= 0 ? $now : $refund['ts'];
		}
		if ( Row::OP_VOID === $op ) {
			return $now;
		}
		return $order->created > 0 ? $order->created : $now;
	}

	/**
	 * A row of an order by operation and reference.
	 *
	 * @param Row[]  $rows Rows.
	 * @param string $op   Operation.
	 * @param string $ref  Reference.
	 * @return Row|null
	 */
	public static function find( array $rows, string $op, string $ref ): ?Row {
		foreach ( $rows as $row ) {
			if ( $row->op === $op && $row->ref === $ref ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Builds an action.
	 *
	 * @param string $action `queue` or `skip`.
	 * @param string $op     Operation.
	 * @param string $ref    Reference.
	 * @param string $state  Target state.
	 * @param string $reason Reason.
	 * @return array{action: string, op: string, ref: string, state: string, reason: string}
	 */
	private static function action( string $action, string $op, string $ref, string $state, string $reason = '' ): array {
		return array(
			'action' => $action,
			'op'     => $op,
			'ref'    => $ref,
			'state'  => $state,
			'reason' => $reason,
		);
	}
}
