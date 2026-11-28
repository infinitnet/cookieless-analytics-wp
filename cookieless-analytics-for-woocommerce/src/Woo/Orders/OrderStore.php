<?php
/**
 * Access to orders and their reported state.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

/**
 * The reconciler and the queue runner read orders and write the reported state through this interface;
 * `WcOrderStore` implements it with the WooCommerce order CRUD API, tests with an array.
 */
interface OrderStore {

	/**
	 * The current values of an order.
	 *
	 * @param int $order_id Order id.
	 * @return OrderSnapshot|null Null when the order does not exist.
	 */
	public function snapshot( int $order_id ): ?OrderSnapshot;

	/**
	 * What was reported for an order.
	 *
	 * @param int $order_id Order id.
	 * @return ReportedState Empty when nothing was reported or the order does not exist.
	 */
	public function reported( int $order_id ): ReportedState;

	/**
	 * Stores what was reported for an order.
	 *
	 * @param int           $order_id Order id.
	 * @param ReportedState $state    State.
	 * @return bool False when the order does not exist.
	 */
	public function save_reported( int $order_id, ReportedState $state ): bool;

	/**
	 * Stores that the shopper of an order objected, for later reports of the order and of its renewals.
	 *
	 * @param int $order_id Order id.
	 * @return bool False when the order does not exist.
	 */
	public function save_objected( int $order_id ): bool;
}
