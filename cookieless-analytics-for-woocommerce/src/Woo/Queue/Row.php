<?php
/**
 * One row of the outbox.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

/**
 * An operation waiting for, or done by, the keyed endpoint. One row per (order, operation, reference); the
 * payload is built from the live order when the row is sent, so a retry always sends current data.
 *
 * Operations: `placed` (checkout steps at order placement), `sale` (the purchase), `refund` (reference: the
 * refund id), `void`. States: `held` (waits for a condition: a sale for an order that is not countable yet, a
 * refund or void for an order whose sale is not acknowledged), `due`, `sent`, `failed`, `skipped`.
 */
final class Row {

	public const OP_PLACED = 'placed';
	public const OP_SALE   = 'sale';
	public const OP_REFUND = 'refund';
	public const OP_VOID   = 'void';

	public const OPS = array( self::OP_PLACED, self::OP_SALE, self::OP_REFUND, self::OP_VOID );

	public const HELD    = 'held';
	public const DUE     = 'due';
	public const SENT    = 'sent';
	public const FAILED  = 'failed';
	public const SKIPPED = 'skipped';

	public const STATES = array( self::HELD, self::DUE, self::SENT, self::FAILED, self::SKIPPED );

	/** The shopper opted out, or sent a privacy signal and no opt-out state was reported. */
	public const FLAG_OBJECTED = 1;

	/** A privacy signal (`Sec-GPC: 1` or `DNT: 1`) was seen on the sync call or on the request that placed the order. */
	public const FLAG_SIGNAL = 2;

	/** The engine refused the event time once; the next send leaves `ts` out. */
	public const FLAG_NO_TS = 4;

	/** A send of this sale may have been stored: its `purchase_item` events are not sent again. */
	public const FLAG_NO_ITEMS = 8;

	/**
	 * Row id, 0 before insert.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Order id.
	 *
	 * @var int
	 */
	public int $order_id;

	/**
	 * One of the OP_* constants.
	 *
	 * @var string
	 */
	public string $op;

	/**
	 * Refund id for a refund, empty otherwise.
	 *
	 * @var string
	 */
	public string $ref;

	/**
	 * Time of the event.
	 *
	 * @var int
	 */
	public int $event_ts = 0;

	/**
	 * Page session id captured at checkout, null when none (or after it was used or expired).
	 *
	 * @var string|null
	 */
	public ?string $sid = null;

	/**
	 * Time the page reported the session id.
	 *
	 * @var int|null
	 */
	public ?int $sid_at = null;

	/**
	 * Bit set of the FLAG_* constants.
	 *
	 * @var int
	 */
	public int $flags = 0;

	/**
	 * One of the state constants.
	 *
	 * @var string
	 */
	public string $state;

	/**
	 * Failed sends counted for the backoff.
	 *
	 * @var int
	 */
	public int $attempts = 0;

	/**
	 * Earliest time of the next send.
	 *
	 * @var int
	 */
	public int $next_at = 0;

	/**
	 * Last error code, empty when none.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Extra data a row needs when the order is gone: `<event name>|<order reference>` for the void of a deleted order.
	 *
	 * @var string
	 */
	public string $meta = '';

	/**
	 * Creation time.
	 *
	 * @var int
	 */
	public int $created = 0;

	/**
	 * Time of the last state change.
	 *
	 * @var int
	 */
	public int $updated = 0;

	/**
	 * Constructor.
	 *
	 * @param int    $order_id Order id.
	 * @param string $op       Operation.
	 * @param string $ref      Reference.
	 * @param string $state    State.
	 * @param int    $now      Creation time, also the first send time.
	 */
	public function __construct( int $order_id, string $op, string $ref = '', string $state = self::DUE, int $now = 0 ) {
		$this->order_id = $order_id;
		$this->op       = $op;
		$this->ref      = $ref;
		$this->state    = $state;
		$this->created  = $now;
		$this->updated  = $now;
		$this->next_at  = $now;
	}

	/**
	 * Whether a flag is set.
	 *
	 * @param int $flag One of the FLAG_* constants.
	 * @return bool
	 */
	public function has( int $flag ): bool {
		return ( $this->flags & $flag ) === $flag;
	}

	/**
	 * Whether the row still waits (held or due).
	 *
	 * @return bool
	 */
	public function waiting(): bool {
		return self::HELD === $this->state || self::DUE === $this->state;
	}

	/**
	 * Builds a row from a database record.
	 *
	 * @param array<string, mixed> $record Columns.
	 * @return self
	 */
	public static function from_record( array $record ): self {
		$row             = new self( (int) ( $record['order_id'] ?? 0 ), (string) ( $record['op'] ?? '' ), (string) ( $record['ref'] ?? '' ), (string) ( $record['state'] ?? self::DUE ), (int) ( $record['created'] ?? 0 ) );
		$row->id         = (int) ( $record['id'] ?? 0 );
		$row->event_ts   = (int) ( $record['event_ts'] ?? 0 );
		$row->sid        = isset( $record['sid'] ) && '' !== $record['sid'] ? (string) $record['sid'] : null;
		$row->sid_at     = isset( $record['sid_at'] ) ? (int) $record['sid_at'] : null;
		$row->flags      = (int) ( $record['flags'] ?? 0 );
		$row->attempts   = (int) ( $record['attempts'] ?? 0 );
		$row->next_at    = (int) ( $record['next_at'] ?? 0 );
		$row->last_error = (string) ( $record['last_error'] ?? '' );
		$row->meta       = (string) ( $record['meta'] ?? '' );
		$row->updated    = (int) ( $record['updated'] ?? 0 );
		return $row;
	}
}
