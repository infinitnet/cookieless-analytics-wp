<?php
/**
 * Event properties built from WooCommerce products, lists and carts.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * Properties of plan 3.2. A variation reports its parent product as `id` and itself as `variant`, so all variants
 * of a product add up under one id. No property is a value that could count as revenue: prices travel as `price`,
 * cart totals as `value`, never as the engine's `val`. Strings are cut to 128 characters later by the queue.
 */
final class ProductData {

	/**
	 * The shop.
	 *
	 * @var Shop
	 */
	private Shop $shop;

	/**
	 * Constructor.
	 *
	 * @param Shop $shop The shop.
	 */
	public function __construct( Shop $shop ) {
		$this->shop = $shop;
	}

	/**
	 * `view_item`: `id`, `sku`, `name`, `price`, `cur`, `cat`, `type`.
	 *
	 * @param int $product_id Product id of the page.
	 * @return array<string, string|int|float|bool>|null Null when the product does not exist.
	 */
	public function view_item( int $product_id ): ?array {
		$product = $product_id > 0 ? $this->shop->product( $product_id ) : null;
		if ( null === $product ) {
			return null;
		}
		$parent = self::parent_id( $product );
		$id     = $parent > 0 ? $parent : self::int_of( $product, 'get_id' );
		return self::compact(
			array(
				'id'    => $id,
				'sku'   => self::string_of( $product, 'get_sku' ),
				'name'  => self::string_of( $product, 'get_name' ),
				'price' => self::money( $this->shop->price( $product ) ),
				'cur'   => $this->shop->currency(),
				'cat'   => $this->shop->category( $id ),
				'type'  => self::string_of( $product, 'get_type' ),
			)
		);
	}

	/**
	 * `add_to_cart` and `remove_from_cart`: `id`, `variant`, `sku`, `name`, `qty`, `price`, `cur`, `cat`.
	 *
	 * @param int $product_id   Product id of the cart line.
	 * @param int $variation_id Variation id, 0 for a simple product.
	 * @param int $qty          Size of the change.
	 * @return array<string, string|int|float|bool>
	 */
	public function cart_line( int $product_id, int $variation_id, int $qty ): array {
		$product = $this->shop->product( $variation_id > 0 ? $variation_id : $product_id );
		if ( null === $product && $variation_id > 0 ) {
			$product = $this->shop->product( $product_id );
		}
		$props = array(
			'id'      => $product_id,
			'variant' => $variation_id > 0 ? $variation_id : null,
			'sku'     => null === $product ? '' : self::string_of( $product, 'get_sku' ),
			'name'    => null === $product ? '' : self::string_of( $product, 'get_name' ),
			'qty'     => $qty,
			'price'   => null === $product ? null : self::money( $this->shop->price( $product ) ),
			'cur'     => $this->shop->currency(),
			'cat'     => $this->shop->category( $product_id ),
		);
		return self::compact( $props );
	}

	/**
	 * `view_item_list`: `list`, `list_id`, `count`, `page`, `ids`.
	 *
	 * @param PageContext $page A list page.
	 * @return array<string, string|int|float|bool>
	 */
	public function item_list( PageContext $page ): array {
		return self::compact(
			array(
				'list'    => $page->list,
				'list_id' => $page->list_id,
				'count'   => count( $page->ids ),
				'page'    => $page->page,
				'ids'     => self::ids( $page->ids ),
			)
		);
	}

	/**
	 * `view_cart` and `begin_checkout`: `lines`, `units`, `value`, `cur`, `coupon` (whether a coupon is applied).
	 *
	 * @param CartSnapshot $cart  The cart.
	 * @param float        $value Cart total.
	 * @return array<string, string|int|float|bool>
	 */
	public function cart( CartSnapshot $cart, float $value ): array {
		return self::compact(
			array(
				'lines'  => $cart->count_lines(),
				'units'  => $cart->units(),
				'value'  => self::money( $value ),
				'cur'    => $this->shop->currency(),
				'coupon' => array() !== $cart->coupons,
			)
		);
	}

	/**
	 * `apply_coupon` and `remove_coupon`: `coupon` (the code, only when the setting allows codes) and `type`.
	 *
	 * @param string $code       Coupon code.
	 * @param bool   $with_codes Whether coupon codes are sent as values.
	 * @return array<string, string|int|float|bool>
	 */
	public function coupon( string $code, bool $with_codes ): array {
		return self::compact(
			array(
				'coupon' => $with_codes ? $code : '',
				'type'   => $this->shop->coupon_type( $code ),
			)
		);
	}

	/**
	 * The leading product ids, joined with commas, that fit 128 characters.
	 *
	 * @param int[] $ids Product ids in display order.
	 * @return string
	 */
	public static function ids( array $ids ): string {
		$out = '';
		foreach ( $ids as $id ) {
			$next = '' === $out ? (string) $id : $out . ',' . $id;
			if ( strlen( $next ) > Limits::MAX_PROP_STRING ) {
				break;
			}
			$out = $next;
		}
		return $out;
	}

	/**
	 * A price or total rounded to four decimals; null for a value that is not a finite, non-negative number.
	 *
	 * @param float $value Amount.
	 * @return float|null
	 */
	public static function money( float $value ): ?float {
		return is_finite( $value ) && $value >= 0 ? round( $value, 4 ) : null;
	}

	/**
	 * Leaves out empty strings and nulls, keeps the order.
	 *
	 * @param array<string, mixed> $props Properties.
	 * @return array<string, string|int|float|bool>
	 */
	private static function compact( array $props ): array {
		$out = array();
		foreach ( $props as $key => $value ) {
			if ( null === $value || '' === $value ) {
				continue;
			}
			if ( is_string( $value ) || is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Parent id of a variation, 0 for anything else.
	 *
	 * @param object $product Product.
	 * @return int
	 */
	private static function parent_id( object $product ): int {
		$is_variation = method_exists( $product, 'is_type' ) ? true === $product->is_type( 'variation' ) : 'variation' === self::string_of( $product, 'get_type' );
		return $is_variation ? self::int_of( $product, 'get_parent_id' ) : 0;
	}

	/**
	 * A string from a getter; empty when the method is missing or returns something else.
	 *
	 * @param object $product Product.
	 * @param string $method  Getter.
	 * @return string
	 */
	private static function string_of( object $product, string $method ): string {
		if ( ! method_exists( $product, $method ) ) {
			return '';
		}
		$value = $product->{$method}();
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		return is_string( $value ) ? self::plain( $value ) : '';
	}

	/**
	 * Plain text: tags removed, entities decoded, white space collapsed.
	 *
	 * @param string $value Text that may hold markup, as product names may.
	 * @return string
	 */
	public static function plain( string $value ): string {
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : strip_tags( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback for unit tests without WordPress.
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * An integer from a getter; 0 when missing.
	 *
	 * @param object $product Product.
	 * @param string $method  Getter.
	 * @return int
	 */
	private static function int_of( object $product, string $method ): int {
		if ( ! method_exists( $product, $method ) ) {
			return 0;
		}
		$value = $product->{$method}();
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}
}
