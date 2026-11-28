<?php
/**
 * A cart with the getters of `WC_Cart` the snapshot reads.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

final class FakeCart {

	/**
	 * @param array<string, array<string, mixed>> $contents Cart items by key, as `WC_Cart::get_cart_contents()`.
	 * @param list<string>                        $coupons  Applied coupon codes.
	 */
	public function __construct( public array $contents = array(), public array $coupons = array() ) {
	}

	/**
	 * A cart from lines `key => [product, variation, qty]`.
	 *
	 * @param array<string, array{0: int, 1: int, 2: int}> $lines   Lines.
	 * @param list<string>                                 $coupons Coupons.
	 */
	public static function of( array $lines, array $coupons = array() ): self {
		$contents = array();
		foreach ( $lines as $key => $line ) {
			$contents[ $key ] = array(
				'key'          => $key,
				'product_id'   => $line[0],
				'variation_id' => $line[1],
				'quantity'     => $line[2],
				'data'         => new \stdClass(),
			);
		}
		return new self( $contents, $coupons );
	}

	public function get_cart_contents(): array {
		return $this->contents;
	}

	public function get_applied_coupons(): array {
		return $this->coupons;
	}
}
