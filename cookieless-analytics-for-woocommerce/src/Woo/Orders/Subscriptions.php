<?php
/**
 * Order types from WooCommerce Subscriptions.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

/**
 * Tells a renewal, switch, resubscribe or subscription parent order from a plain checkout order, through the
 * extension's functions when they exist (`function_exists`). A renewal order passes the same status path as any
 * order and is reported once as a `purchase` with `type` renewal, without a session; there is no second hook on
 * the renewal payment, so it cannot be sent twice. Subscription status events are not sent.
 */
final class Subscriptions {

	public const CHECKOUT     = 'checkout';
	public const RENEWAL      = 'renewal';
	public const SUBSCRIPTION = 'subscription';
	public const SWITCH       = 'switch';
	public const RESUBSCRIBE  = 'resubscribe';
	public const OTHER        = 'other';

	/**
	 * Checks by type: a callable that takes the order and returns a boolean, or null when it does not exist.
	 *
	 * @var array<string, callable|null>
	 */
	private array $checks;

	/**
	 * Constructor.
	 *
	 * @param array<string, callable|null>|null $checks Checks for tests; the extension's functions when null.
	 */
	public function __construct( ?array $checks = null ) {
		$this->checks = $checks ?? array(
			self::RENEWAL      => self::fn( 'wcs_order_contains_renewal' ),
			self::SWITCH       => self::fn( 'wcs_order_contains_switch' ),
			self::RESUBSCRIBE  => self::fn( 'wcs_order_contains_resubscribe' ),
			self::SUBSCRIPTION => function_exists( 'wcs_order_contains_subscription' ) ? static fn( object $order ): bool => (bool) wcs_order_contains_subscription( $order, 'parent' ) : null,
		);
	}

	/**
	 * Whether the extension is active.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return null !== ( $this->checks[ self::RENEWAL ] ?? null );
	}

	/**
	 * Type of an order.
	 *
	 * @param object $order       `WC_Order`.
	 * @param string $created_via Order source.
	 * @return string One of the type constants.
	 */
	public function type_of( object $order, string $created_via ): string {
		foreach ( array( self::RENEWAL, self::SWITCH, self::RESUBSCRIBE, self::SUBSCRIPTION ) as $type ) {
			$check = $this->checks[ $type ] ?? null;
			if ( null !== $check && true === (bool) $check( $order ) ) {
				return $type;
			}
		}
		if ( 'subscription' === $created_via ) {
			return self::RENEWAL;
		}
		return in_array( $created_via, array( 'checkout', 'store-api' ), true ) ? self::CHECKOUT : self::OTHER;
	}

	/**
	 * A global function as a callable, or null.
	 *
	 * @param string $name Function name.
	 * @return callable|null
	 */
	private static function fn( string $name ): ?callable {
		return function_exists( $name ) ? static fn( object $order ): bool => (bool) $name( $order ) : null;
	}
}
