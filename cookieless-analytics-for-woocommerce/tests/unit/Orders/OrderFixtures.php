<?php
/**
 * Synthetic orders and policies for the order tests.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\OrderRules;
use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderSnapshot;

final class OrderFixtures {

	public const NOW = 1800000000;

	public const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	public const SID = 'abcdefghij0123456789';

	/**
	 * A paid checkout order with two lines.
	 *
	 * @param array<string, mixed> $changes Values to change.
	 */
	public static function order( array $changes = array() ): OrderSnapshot {
		return new OrderSnapshot(
			array_merge(
				array(
					'id'           => 101,
					'status'       => 'processing',
					'created_via'  => 'checkout',
					'roles'        => array(),
					'total'        => 59.9,
					'currency'     => 'EUR',
					'tax'          => 9.56,
					'shipping'     => 4.9,
					'discount'     => 5.0,
					'coupons'      => array( 'spring10' ),
					'payment'      => 'cod',
					'ship_methods' => array( 'flat_rate' ),
					'lines'        => array(
						array(
							'id'      => 11,
							'variant' => 0,
							'sku'     => 'SKU-11',
							'name'    => 'Example mug',
							'qty'     => 2,
							'price'   => 12.5,
							'total'   => 22.5,
							'cat'     => 'Kitchen',
						),
						array(
							'id'      => 12,
							'variant' => 31,
							'sku'     => 'SKU-12-RED',
							'name'    => 'Example shirt',
							'qty'     => 1,
							'price'   => 30.0,
							'total'   => 30.0,
							'cat'     => 'Clothing',
						),
					),
					'refunds'      => array(),
					'created'      => self::NOW - 600,
					'type'         => 'checkout',
				),
				$changes
			)
		);
	}

	/**
	 * Order filter from settings on top of the defaults.
	 *
	 * @param array<string, mixed> $settings Settings to change.
	 * @param string[]|null        $sources  Sources after the filter; null derives them from the settings.
	 */
	public static function filter( array $settings = array(), ?array $sources = null ): OrderFilter {
		return new OrderFilter( OrderRules::from_settings( array_merge( Options::defaults(), $settings ), array( 'processing', 'completed' ), $sources ) );
	}
}
