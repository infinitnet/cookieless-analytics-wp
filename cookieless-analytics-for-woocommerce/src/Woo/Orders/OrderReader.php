<?php
/**
 * Reads a WooCommerce order into a snapshot.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;

/**
 * Builds an OrderSnapshot from a `WC_Order` through its CRUD getters only, so it reads the same from both order
 * storages. It reads nothing personal: no name, email, address or payment detail.
 */
final class OrderReader {

	/**
	 * Order types.
	 *
	 * @var Subscriptions
	 */
	private Subscriptions $subscriptions;

	/**
	 * Roles of a user id.
	 *
	 * @var \Closure(int): list<string>
	 */
	private \Closure $roles_of;

	/**
	 * First category name of a product id.
	 *
	 * @var \Closure(int): string
	 */
	private \Closure $category_of;

	/**
	 * Loads an order or a subscription by id, for the objection of a renewal.
	 *
	 * @var \Closure(int): (object|null)
	 */
	private \Closure $load;

	/**
	 * Category names read in this request.
	 *
	 * @var array<int, string>
	 */
	private array $categories = array();

	/**
	 * Constructor.
	 *
	 * @param Subscriptions $subscriptions Order types.
	 * @param \Closure|null $roles_of      Roles of a user id, for tests.
	 * @param \Closure|null $category_of   First category name of a product, for tests.
	 * @param \Closure|null $load          Order or subscription by id, for tests; `wc_get_order()` when null.
	 */
	public function __construct( Subscriptions $subscriptions, ?\Closure $roles_of = null, ?\Closure $category_of = null, ?\Closure $load = null ) {
		$this->subscriptions = $subscriptions;
		$this->roles_of      = $roles_of ?? static function ( int $user_id ): array {
			return OrderFilter::user_roles( $user_id );
		};
		$this->category_of   = $category_of ?? static function ( int $product_id ): string {
			$terms = function_exists( 'get_the_terms' ) ? get_the_terms( $product_id, 'product_cat' ) : false;
			if ( ! is_array( $terms ) || array() === $terms ) {
				return '';
			}
			$first = reset( $terms );
			return is_object( $first ) && isset( $first->name ) ? (string) $first->name : '';
		};
		$this->load          = $load ?? static function ( int $id ): ?object {
			$found = $id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
			return is_object( $found ) ? $found : null;
		};
	}

	/**
	 * Reads an order.
	 *
	 * @param object $order   `WC_Order`.
	 * @param bool   $deleted Whether the order is being deleted.
	 * @return OrderSnapshot
	 */
	public function read( object $order, bool $deleted = false ): OrderSnapshot {
		$created_via = (string) $order->get_created_via();
		$created     = $order->get_date_created();
		return new OrderSnapshot(
			array(
				'id'           => (int) $order->get_id(),
				'status'       => (string) $order->get_status(),
				'created_via'  => $created_via,
				'roles'        => ( $this->roles_of )( (int) $order->get_customer_id() ),
				'total'        => (float) $order->get_total(),
				'currency'     => (string) $order->get_currency(),
				'tax'          => (float) $order->get_total_tax(),
				'shipping'     => (float) $order->get_shipping_total(),
				'discount'     => (float) $order->get_total_discount(),
				'coupons'      => array_values( array_map( 'strval', (array) $order->get_coupon_codes() ) ),
				'payment'      => (string) $order->get_payment_method(),
				'ship_methods' => $this->ship_methods( $order ),
				'lines'        => $this->lines( $order ),
				'refunds'      => $this->refunds( $order ),
				'created'      => is_object( $created ) && method_exists( $created, 'getTimestamp' ) ? (int) $created->getTimestamp() : 0,
				'type'         => $this->subscriptions->type_of( $order, $created_via ),
				'deleted'      => $deleted,
				'objected'     => $this->objected( $order ),
			)
		);
	}

	/**
	 * Whether the order carries an objection: its own flag, or for a renewal, switch or resubscribe order the flag
	 * of the subscription it is linked to (the meta WooCommerce Subscriptions uses for that link) or of that
	 * subscription's parent order, the order the subscription was bought with.
	 *
	 * @param object $order `WC_Order`.
	 * @return bool
	 */
	private function objected( object $order ): bool {
		if ( self::flagged( $order ) ) {
			return true;
		}
		foreach ( array( '_subscription_renewal', '_subscription_switch', '_subscription_resubscribe' ) as $link ) {
			$subscription_id = (int) $order->get_meta( $link, true );
			$subscription    = $subscription_id > 0 ? ( $this->load )( $subscription_id ) : null;
			if ( null === $subscription ) {
				continue;
			}
			if ( self::flagged( $subscription ) ) {
				return true;
			}
			$parent_id = is_callable( array( $subscription, 'get_parent_id' ) ) ? (int) $subscription->get_parent_id() : 0;
			$parent    = $parent_id > 0 ? ( $this->load )( $parent_id ) : null;
			if ( null !== $parent && self::flagged( $parent ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an order object holds the objection flag.
	 *
	 * @param object $order Order or subscription.
	 * @return bool
	 */
	private static function flagged( object $order ): bool {
		return method_exists( $order, 'get_meta' ) && '1' === (string) $order->get_meta( ReportedState::OBJECTED_KEY, true );
	}

	/**
	 * Shipping method ids.
	 *
	 * @param object $order Order.
	 * @return list<string>
	 */
	private function ship_methods( object $order ): array {
		$out = array();
		foreach ( (array) $order->get_shipping_methods() as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_method_id' ) ) {
				$out[] = (string) $item->get_method_id();
			}
		}
		return $out;
	}

	/**
	 * Order lines.
	 *
	 * @param object $order Order.
	 * @return list<array{id: int, variant: int, sku: string, name: string, qty: int|float, price: float, total: float, cat: string}>
	 */
	private function lines( object $order ): array {
		$out = array();
		foreach ( (array) $order->get_items( 'line_item' ) as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
				continue;
			}
			$product_id = (int) $item->get_product_id();
			$qty        = $item->get_quantity();
			$qty        = is_float( $qty ) && floor( $qty ) !== $qty ? $qty : (int) $qty;
			$product    = $item->get_product();
			$subtotal   = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
			$out[]      = array(
				'id'      => $product_id,
				'variant' => (int) $item->get_variation_id(),
				'sku'     => is_object( $product ) && method_exists( $product, 'get_sku' ) ? (string) $product->get_sku() : '',
				'name'    => (string) $item->get_name(),
				'qty'     => $qty,
				'price'   => 0 == $qty ? 0.0 : round( $subtotal / (float) $qty, 4 ), // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- int 0 and float 0.0 both mean no quantity.
				'total'   => round( (float) $item->get_total() + (float) $item->get_total_tax(), 4 ),
				'cat'     => $this->category( $product_id ),
			);
		}
		return $out;
	}

	/**
	 * Refunds.
	 *
	 * @param object $order Order.
	 * @return list<array{id: int, amount: float, ts: int}>
	 */
	private function refunds( object $order ): array {
		$out = array();
		foreach ( (array) $order->get_refunds() as $refund ) {
			if ( ! is_object( $refund ) || ! method_exists( $refund, 'get_amount' ) ) {
				continue;
			}
			$date  = $refund->get_date_created();
			$out[] = array(
				'id'     => (int) $refund->get_id(),
				'amount' => (float) $refund->get_amount(),
				'ts'     => is_object( $date ) && method_exists( $date, 'getTimestamp' ) ? (int) $date->getTimestamp() : 0,
			);
		}
		return $out;
	}

	/**
	 * First category name of a product, read once per request.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	private function category( int $product_id ): string {
		if ( $product_id <= 0 ) {
			return '';
		}
		if ( ! array_key_exists( $product_id, $this->categories ) ) {
			$this->categories[ $product_id ] = ( $this->category_of )( $product_id );
		}
		return $this->categories[ $product_id ];
	}
}
