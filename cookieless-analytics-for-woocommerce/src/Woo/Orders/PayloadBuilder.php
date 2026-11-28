<?php
/**
 * Builds the keyed endpoint items of one outbox row.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;

/**
 * Pure: turns a row, the live order and its reported state into engine items.
 *
 * - `sale`: `purchase` with `val` (the order total, tax and shipping included), `cur`, `oid`, `ts`, the session
 *   id when valid, and ten properties: `tax`, `shipping`, `discount`, `coupon`, `lines`, `units`, `payment`,
 *   `ship_method`, `item_ids`, `type`. On the first report it is followed by one `purchase_item` per order line
 *   (the first 19), each with `id`, `variant`, `sku`, `name`, `qty`, `price`, `total`, `cur`, `cat`. No item but
 *   the purchase carries a value, so nothing else can count as revenue. For a shopper who objected (opt-out flag,
 *   or a privacy signal the plugin honors; flag on the row or on the order, see `OrderSnapshot::$objected`) the
 *   purchase carries `val`, `cur`, `oid` and `ts` only: no session, no properties and no `purchase_item` events.
 * - `refund`: `{ name, oid, rid, refund, cur, ts }` with the event name and reference stored when the purchase was
 *   reported.
 * - `void`: `{ name, oid, void: true }`.
 * - `placed`: `add_shipping_info` (when the order ships) and `add_payment_info`, both with the session id.
 *
 * Strings are cut to 128 characters, properties follow the engine's rules (`Limits::clean_props`). No name,
 * email, address or payment detail is ever part of an item.
 */
final class PayloadBuilder {

	public const PURCHASE      = 'purchase';
	public const PURCHASE_ITEM = 'purchase_item';
	public const SHIPPING_INFO = 'add_shipping_info';
	public const PAYMENT_INFO  = 'add_payment_info';

	/** The item that decides the row's outcome. */
	public const ROLE_MAIN = 'main';

	/** An item sent at most once whose answer changes nothing. */
	public const ROLE_EXTRA = 'extra';

	/**
	 * Order reference.
	 *
	 * @var OrderRef
	 */
	private OrderRef $ref;

	/**
	 * Whether `purchase_item` events are sent.
	 *
	 * @var bool
	 */
	private bool $line_items;

	/**
	 * Whether coupon codes are sent as values (otherwise a boolean).
	 *
	 * @var bool
	 */
	private bool $coupon_codes;

	/**
	 * Event name of a default name; a filter may rename.
	 *
	 * @var \Closure(string): string
	 */
	private \Closure $names;

	/**
	 * Constructor.
	 *
	 * @param OrderRef      $ref          Order reference.
	 * @param bool          $line_items   Whether `purchase_item` events are sent.
	 * @param bool          $coupon_codes Whether coupon codes are sent as values.
	 * @param \Closure|null $names        Name mapping; the filter `cawp_event_name` when null.
	 */
	public function __construct( OrderRef $ref, bool $line_items = true, bool $coupon_codes = true, ?\Closure $names = null ) {
		$this->ref          = $ref;
		$this->line_items   = $line_items;
		$this->coupon_codes = $coupon_codes;
		$this->names        = $names ?? static function ( string $event ): string {
			return function_exists( 'apply_filters' ) ? (string) apply_filters( 'cawp_event_name', $event, $event ) : $event;
		};
	}

	/**
	 * Event name for a default name; an invalid answer of the filter keeps the default.
	 *
	 * @param string $event Default name.
	 * @return string
	 */
	public function name( string $event ): string {
		$name = ( $this->names )( $event );
		return Limits::is_event_name( $name ) ? $name : $event;
	}

	/**
	 * Order reference of an order.
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	public function reference( int $order_id ): string {
		return $this->ref->for_order( $order_id );
	}

	/**
	 * The session id a row may send: present, reported less than 24 hours ago, shopper not objected.
	 *
	 * @param Row $row Row.
	 * @param int $now Current time.
	 * @return string|null
	 */
	public static function session( Row $row, int $now ): ?string {
		if ( null === $row->sid || null === $row->sid_at || $row->has( Row::FLAG_OBJECTED ) || ! Limits::is_sid( $row->sid ) ) {
			return null;
		}
		return $now - $row->sid_at < Limits::SESSION_ID_TTL && $row->sid_at <= $now + 60 ? $row->sid : null;
	}

	/**
	 * Items of a sale row.
	 *
	 * @param Row           $row   Row.
	 * @param OrderSnapshot $order Order.
	 * @param bool          $first Whether this is the order's first report (line items ride only with it).
	 * @param int           $now   Current time.
	 * @return list<array{item: array<string, mixed>, role: string}>
	 */
	public function sale( Row $row, OrderSnapshot $order, bool $first, int $now ): array {
		$amount_only = $row->has( Row::FLAG_OBJECTED ) || $order->objected;
		$sid         = $amount_only ? null : self::session( $row, $now );
		$ts          = $row->has( Row::FLAG_NO_TS ) ? null : self::ts( $order->created, $now );
		$main        = array(
			'name' => $this->name( self::PURCHASE ),
			'val'  => self::money( $order->total ),
			'cur'  => $order->currency,
			'oid'  => $this->reference( $order->id ),
		);
		self::add_context( $main, $sid, $ts );
		if ( $amount_only ) {
			// The amount only: what the settings, the readme and the suggested privacy policy promise. The flag comes
			// from the row (set at placement) or from the order meta (a row written later, a renewal).
			return array(
				array(
					'item' => $main,
					'role' => self::ROLE_MAIN,
				),
			);
		}
		$main['p'] = Limits::clean_props(
			array(
				'tax'         => self::money( $order->tax ),
				'shipping'    => self::money( $order->shipping ),
				'discount'    => self::money( $order->discount ),
				'coupon'      => $this->coupon( $order->coupons ),
				'lines'       => count( $order->lines ),
				'units'       => self::units( $order->lines ),
				'payment'     => $order->payment,
				'ship_method' => implode( ',', array_unique( $order->ship_methods ) ),
				'item_ids'    => self::item_ids( $order->lines ),
				'type'        => $order->type,
			)
		);
		$out       = array(
			array(
				'item' => $main,
				'role' => self::ROLE_MAIN,
			),
		);
		if ( ! $first || ! $this->line_items || $row->has( Row::FLAG_NO_ITEMS ) ) {
			return $out;
		}
		$name = $this->name( self::PURCHASE_ITEM );
		foreach ( array_slice( $order->lines, 0, Limits::MAX_LINE_ITEMS ) as $line ) {
			$item = array( 'name' => $name );
			self::add_context( $item, $sid, $ts );
			$item['p'] = Limits::clean_props(
				array(
					'id'      => (int) $line['id'],
					'variant' => (int) $line['variant'] > 0 ? (int) $line['variant'] : null,
					'sku'     => (string) $line['sku'],
					'name'    => (string) $line['name'],
					'qty'     => $line['qty'],
					'price'   => self::money( (float) $line['price'] ),
					'total'   => self::money( (float) $line['total'] ),
					'cur'     => $order->currency,
					'cat'     => (string) $line['cat'],
				)
			);
			$out[]     = array(
				'item' => $item,
				'role' => self::ROLE_EXTRA,
			);
		}
		return $out;
	}

	/**
	 * Item of a refund row.
	 *
	 * @param Row           $row      Row; its reference is the refund id.
	 * @param ReportedState $reported Reported state of the order.
	 * @param float         $amount   Refund amount, positive.
	 * @param int           $ts       Refund time.
	 * @param int           $now      Current time.
	 * @return array<string, mixed>
	 */
	public function refund( Row $row, ReportedState $reported, float $amount, int $ts, int $now ): array {
		$item = array(
			'name'   => $reported->name,
			'oid'    => $reported->ref,
			'rid'    => $row->ref,
			'refund' => self::money( $amount ),
			'cur'    => $reported->cur,
		);
		if ( ! $row->has( Row::FLAG_NO_TS ) ) {
			$item['ts'] = self::ts( $ts > 0 ? $ts : $now, $now );
		}
		return $item;
	}

	/**
	 * Item of a void row.
	 *
	 * @param string $name Event name the purchase was reported with.
	 * @param string $oid  Order reference the purchase was reported with.
	 * @return array<string, mixed>
	 */
	public function void( string $name, string $oid ): array {
		return array(
			'name' => $name,
			'oid'  => $oid,
			'void' => true,
		);
	}

	/**
	 * Items of a placed row: checkout steps, only with a valid session id.
	 *
	 * @param Row           $row   Row.
	 * @param OrderSnapshot $order Order.
	 * @param int           $now   Current time.
	 * @return list<array<string, mixed>> Empty when there is no valid session id.
	 */
	public function placed( Row $row, OrderSnapshot $order, int $now ): array {
		$sid = self::session( $row, $now );
		if ( null === $sid ) {
			return array();
		}
		$ts  = self::ts( $order->created > 0 ? $order->created : $now, $now );
		$out = array();
		if ( array() !== $order->ship_methods ) {
			$item      = array(
				'name' => $this->name( self::SHIPPING_INFO ),
				'sid'  => $sid,
				'ts'   => $ts,
			);
			$item['p'] = Limits::clean_props(
				array(
					'method'   => implode( ',', array_unique( $order->ship_methods ) ),
					'shipping' => self::money( $order->shipping ),
					'cur'      => $order->currency,
				)
			);
			$out[]     = $item;
		}
		if ( '' !== $order->payment ) {
			$out[] = array(
				'name' => $this->name( self::PAYMENT_INFO ),
				'sid'  => $sid,
				'ts'   => $ts,
				'p'    => Limits::clean_props( array( 'method' => $order->payment ) ),
			);
		}
		return $out;
	}

	/**
	 * Adds the session id and the time to an item.
	 *
	 * @param array<string, mixed> $item Item.
	 * @param string|null          $sid  Session id.
	 * @param int|null             $ts   Time.
	 */
	private static function add_context( array &$item, ?string $sid, ?int $ts ): void {
		if ( null !== $sid ) {
			$item['sid'] = $sid;
		}
		if ( null !== $ts ) {
			$item['ts'] = $ts;
		}
	}

	/**
	 * An event time the engine accepts: never in the future.
	 *
	 * @param int $ts  Time.
	 * @param int $now Current time.
	 * @return int
	 */
	private static function ts( int $ts, int $now ): int {
		return $ts <= 0 || $ts > $now ? $now : $ts;
	}

	/**
	 * A money amount without binary noise.
	 *
	 * @param float $value Amount.
	 * @return float
	 */
	public static function money( float $value ): float {
		return round( $value, 4 );
	}

	/**
	 * The coupon property: codes joined (cut to 128 characters), or a boolean when codes are not sent.
	 *
	 * @param string[] $codes Coupon codes.
	 * @return string|bool|null Null when no coupon was used and codes are sent.
	 */
	private function coupon( array $codes ): string|bool|null {
		$codes = array_values( array_filter( array_map( 'strval', $codes ), static fn( string $c ): bool => '' !== trim( $c ) ) );
		if ( ! $this->coupon_codes ) {
			return array() !== $codes;
		}
		return array() === $codes ? null : Limits::cut( implode( ',', $codes ) );
	}

	/**
	 * Units over all lines.
	 *
	 * @param list<array<string, mixed>> $lines Lines.
	 * @return int|float
	 */
	private static function units( array $lines ): int|float {
		$units = 0;
		foreach ( $lines as $line ) {
			$units += $line['qty'];
		}
		return $units;
	}

	/**
	 * Leading product ids that fit 128 characters, comma separated.
	 *
	 * @param list<array<string, mixed>> $lines Lines.
	 * @return string
	 */
	private static function item_ids( array $lines ): string {
		$out = '';
		foreach ( $lines as $line ) {
			$id = (string) (int) $line['id'];
			if ( '0' === $id || in_array( $id, explode( ',', $out ), true ) ) {
				continue;
			}
			$next = '' === $out ? $id : $out . ',' . $id;
			if ( strlen( $next ) > Limits::MAX_PROP_STRING ) {
				break;
			}
			$out = $next;
		}
		return $out;
	}
}
