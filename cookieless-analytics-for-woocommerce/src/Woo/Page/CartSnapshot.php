<?php
/**
 * The state of a cart at one moment: quantity per line and the applied coupons.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

/**
 * Plain values, so the cart difference runs without WooCommerce. from_cart() reads a `WC_Cart`.
 */
final class CartSnapshot {

	/**
	 * Lines by cart item key: product id, variation id (0 for a simple product) and quantity.
	 *
	 * @var array<string, array{product: int, variation: int, qty: int}>
	 */
	public readonly array $lines;

	/**
	 * Applied coupon codes, lowercase, without duplicates, in cart order.
	 *
	 * @var list<string>
	 */
	public readonly array $coupons;

	/**
	 * Constructor. Lines without a product or with a quantity below 1 are left out.
	 *
	 * @param array<mixed, mixed> $lines   Lines by cart item key.
	 * @param array<mixed, mixed> $coupons Coupon codes.
	 */
	public function __construct( array $lines = array(), array $coupons = array() ) {
		$clean = array();
		foreach ( $lines as $key => $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$product   = self::int( $line['product'] ?? 0 );
			$variation = self::int( $line['variation'] ?? 0 );
			$qty       = self::int( $line['qty'] ?? 0 );
			if ( $product < 1 || $qty < 1 ) {
				continue;
			}
			$clean[ (string) $key ] = array(
				'product'   => $product,
				'variation' => max( 0, $variation ),
				'qty'       => $qty,
			);
		}
		$codes = array();
		foreach ( $coupons as $code ) {
			if ( is_string( $code ) && '' !== trim( $code ) ) {
				$codes[] = strtolower( trim( $code ) );
			}
		}
		$this->lines   = $clean;
		$this->coupons = array_values( array_unique( $codes ) );
	}

	/**
	 * Reads a cart object (`WC_Cart`): `get_cart_contents()` and `get_applied_coupons()`. Neither loads the cart
	 * from the session again, so this is safe inside `woocommerce_cart_loaded_from_session`.
	 *
	 * @param mixed $cart Cart.
	 * @return self An empty snapshot when the value is not a cart.
	 */
	public static function from_cart( mixed $cart ): self {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart_contents' ) ) {
			return new self();
		}
		$lines = array();
		foreach ( (array) $cart->get_cart_contents() as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$lines[ (string) $key ] = array(
				'product'   => $item['product_id'] ?? 0,
				'variation' => $item['variation_id'] ?? 0,
				'qty'       => $item['quantity'] ?? 0,
			);
		}
		$coupons = method_exists( $cart, 'get_applied_coupons' ) ? (array) $cart->get_applied_coupons() : array();
		return new self( $lines, $coupons );
	}

	/**
	 * Number of lines.
	 *
	 * @return int
	 */
	public function count_lines(): int {
		return count( $this->lines );
	}

	/**
	 * Sum of the quantities.
	 *
	 * @return int
	 */
	public function units(): int {
		return (int) array_sum( array_column( $this->lines, 'qty' ) );
	}

	/**
	 * A non-negative integer from a scalar; anything else is 0.
	 *
	 * @param mixed $value Candidate.
	 * @return int
	 */
	private static function int( mixed $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_float( $value ) && is_finite( $value ) ) {
			return (int) floor( $value );
		}
		if ( is_string( $value ) && 1 === preg_match( '/^\d{1,9}$/D', $value ) ) {
			return (int) $value;
		}
		return 0;
	}
}
