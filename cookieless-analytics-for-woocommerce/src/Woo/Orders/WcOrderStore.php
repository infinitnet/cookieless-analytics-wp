<?php
/**
 * Orders through the WooCommerce CRUD API.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

/**
 * Reads orders with `wc_get_order()` and keeps the reported state and the objection in protected order meta through
 * `get_meta()`, `update_meta_data()` and `save_meta_data()`, never post meta, so it works with HPOS, HPOS with
 * compatibility mode and the legacy posts storage alike. `save_meta_data()` writes the meta only; it does not save
 * the order and fires no order update hook.
 */
final class WcOrderStore implements OrderStore {

	/**
	 * Order reader.
	 *
	 * @var OrderReader
	 */
	private OrderReader $reader;

	/**
	 * Loads an order by id.
	 *
	 * @var \Closure(int): (object|null)
	 */
	private \Closure $load;

	/**
	 * Constructor.
	 *
	 * @param OrderReader   $reader Order reader.
	 * @param \Closure|null $load   Order loader for tests; `wc_get_order()` when null.
	 */
	public function __construct( OrderReader $reader, ?\Closure $load = null ) {
		$this->reader = $reader;
		$this->load   = $load ?? static function ( int $order_id ): ?object {
			if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
				return null;
			}
			$order = wc_get_order( $order_id );
			// A refund is an order object too; only real orders count.
			return is_object( $order ) && method_exists( $order, 'get_refunds' ) && ! ( method_exists( $order, 'get_type' ) && 'shop_order_refund' === $order->get_type() ) ? $order : null;
		};
	}

	/**
	 * The order object of an id; null for a refund, any other object or a missing order.
	 *
	 * @param int $order_id Order id.
	 * @return object|null `WC_Order`.
	 */
	public function load( int $order_id ): ?object {
		return ( $this->load )( $order_id );
	}

	/**
	 * Current values of an order.
	 *
	 * @param int $order_id Order id.
	 * @return OrderSnapshot|null
	 */
	public function snapshot( int $order_id ): ?OrderSnapshot {
		$order = ( $this->load )( $order_id );
		return null === $order ? null : $this->reader->read( $order );
	}

	/**
	 * Reported state of an order.
	 *
	 * @param int $order_id Order id.
	 * @return ReportedState
	 */
	public function reported( int $order_id ): ReportedState {
		$order = ( $this->load )( $order_id );
		return null === $order ? new ReportedState() : self::reported_of( $order );
	}

	/**
	 * Stores the reported state.
	 *
	 * @param int           $order_id Order id.
	 * @param ReportedState $state    State.
	 * @return bool
	 */
	public function save_reported( int $order_id, ReportedState $state ): bool {
		$order = ( $this->load )( $order_id );
		if ( null === $order ) {
			return false;
		}
		$order->update_meta_data( ReportedState::META_KEY, $state->to_meta() );
		$order->save_meta_data();
		return true;
	}

	/**
	 * Stores the objection on an order (`ReportedState::OBJECTED_KEY`).
	 *
	 * @param int $order_id Order id.
	 * @return bool False when the order does not exist.
	 */
	public function save_objected( int $order_id ): bool {
		$order = ( $this->load )( $order_id );
		if ( null === $order ) {
			return false;
		}
		self::mark_objected( $order, true );
		return true;
	}

	/**
	 * Sets or removes the objection flag of an order object; writes only when it changes.
	 *
	 * @param object $order    `WC_Order`.
	 * @param bool   $objected Whether the shopper objected.
	 */
	public static function mark_objected( object $order, bool $objected ): void {
		$stored = '1' === (string) $order->get_meta( ReportedState::OBJECTED_KEY, true );
		if ( $stored === $objected ) {
			return;
		}
		if ( $objected ) {
			$order->update_meta_data( ReportedState::OBJECTED_KEY, '1' );
		} else {
			$order->delete_meta_data( ReportedState::OBJECTED_KEY );
		}
		$order->save_meta_data();
	}

	/**
	 * Reported state from an order object.
	 *
	 * @param object $order `WC_Order`.
	 * @return ReportedState
	 */
	public static function reported_of( object $order ): ReportedState {
		return ReportedState::from_meta( $order->get_meta( ReportedState::META_KEY, true ) );
	}

	/**
	 * Snapshot from an order object.
	 *
	 * @param object $order   `WC_Order`.
	 * @param bool   $deleted Whether the order is being deleted.
	 * @return OrderSnapshot
	 */
	public function read( object $order, bool $deleted = false ): OrderSnapshot {
		return $this->reader->read( $order, $deleted );
	}
}
