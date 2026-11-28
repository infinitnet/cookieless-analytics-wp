<?php
/**
 * The order filter applied to WooCommerce orders.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo;

use Infinitnet\CookielessAnalyticsWP\Support\OrderPolicy;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderSnapshot;

/**
 * Applies `Support\OrderPolicy` (built from the settings, the paid statuses and the filter `cawp_order_sources`)
 * to an order: orders created in the admin, by the REST API or by imports are left out unless the setting or the
 * filter includes their source; orders of a customer with an excluded role are left out; countable statuses are
 * the paid statuses plus on-hold; draft, pending and failed orders never count. The filter
 * `cawp_report_order` (`bool $report`, `int $order_id`, `string $type`) can only remove an order: only `false`
 * leaves it out, and it is asked only when no rule left the order out already.
 */
final class OrderFilter {

	/** Skip reason when the filter `cawp_report_order` removed the order. */
	public const SKIP_FILTER = 'filter';

	/**
	 * Order policy.
	 *
	 * @var OrderPolicy
	 */
	private OrderPolicy $policy;

	/**
	 * Constructor.
	 *
	 * @param OrderPolicy $policy Order policy.
	 */
	public function __construct( OrderPolicy $policy ) {
		$this->policy = $policy;
	}

	/**
	 * The policy behind this filter.
	 *
	 * @return OrderPolicy
	 */
	public function policy(): OrderPolicy {
		return $this->policy;
	}

	/**
	 * Why an order is not reported with its current status.
	 *
	 * @param OrderSnapshot $order    Order.
	 * @param bool          $objected Whether the shopper objected.
	 * @return string An `OrderPolicy::SKIP_*` constant, SKIP_FILTER, or empty when the order is reported.
	 */
	public function skip_reason( OrderSnapshot $order, bool $objected ): string {
		$reason = $this->policy->skip_reason( $order->status, $order->created_via, $order->roles, $objected );
		if ( OrderPolicy::SKIP_NONE !== $reason ) {
			return $reason;
		}
		if ( function_exists( 'apply_filters' ) && false === apply_filters( 'cawp_report_order', true, $order->id, $order->type ) ) {
			return self::SKIP_FILTER;
		}
		return OrderPolicy::SKIP_NONE;
	}

	/**
	 * Why an order would not be reported whatever its status: everything but the status rule.
	 *
	 * @param OrderSnapshot $order    Order.
	 * @param bool          $objected Whether the shopper objected.
	 * @return string
	 */
	public function rule_out( OrderSnapshot $order, bool $objected ): string {
		$reason = $this->skip_reason( $order, $objected );
		return OrderPolicy::SKIP_STATUS === $reason ? OrderPolicy::SKIP_NONE : $reason;
	}

	/**
	 * Whether the status of an order counts as a purchase.
	 *
	 * @param OrderSnapshot $order Order.
	 * @return bool
	 */
	public function countable( OrderSnapshot $order ): bool {
		return ! $order->removed() && $this->policy->counts_status( $order->status );
	}

	/**
	 * Roles of a user; a super admin of a network counts as `administrator`, because a network admin often has no
	 * role on the site itself.
	 *
	 * @param int $user_id User id; 0 for a guest.
	 * @return list<string>
	 */
	public static function user_roles( int $user_id ): array {
		if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
			return array();
		}
		$user  = get_userdata( $user_id );
		$roles = is_object( $user ) && isset( $user->roles ) && is_array( $user->roles ) ? array_values( array_map( 'strval', $user->roles ) ) : array();
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) && ! in_array( 'administrator', $roles, true ) ) {
			$roles[] = 'administrator';
		}
		return $roles;
	}
}
