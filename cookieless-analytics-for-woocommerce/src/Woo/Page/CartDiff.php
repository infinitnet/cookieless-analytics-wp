<?php
/**
 * Cart changes between two snapshots.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

/**
 * Pure logic (plan 4.5): a higher quantity or a new line is an add with the change, a lower quantity or a missing
 * line is a removal with the change, and coupon codes that appear or disappear are coupon changes. Two hooks that
 * fire for one change cannot count twice, an undo restores the same cart item key and counts as an add, and a cart
 * that is filled and emptied between the two snapshots gives nothing.
 */
final class CartDiff {

	public const ADD           = 'add';
	public const REMOVE        = 'remove';
	public const APPLY_COUPON  = 'apply_coupon';
	public const REMOVE_COUPON = 'remove_coupon';

	/**
	 * The changes from one snapshot to the next: line changes in the order of the later cart (removed lines in the
	 * order of the earlier one, after it), then coupon changes.
	 *
	 * @param CartSnapshot $before Earlier state.
	 * @param CartSnapshot $after  Later state.
	 * @return list<array{type: string, product: int, variation: int, qty: int, coupon: string}>
	 */
	public static function changes( CartSnapshot $before, CartSnapshot $after ): array {
		$out = array();
		foreach ( $after->lines as $key => $line ) {
			$old   = $before->lines[ $key ]['qty'] ?? 0;
			$delta = $line['qty'] - $old;
			if ( 0 !== $delta ) {
				$out[] = self::line( $delta > 0 ? self::ADD : self::REMOVE, $line['product'], $line['variation'], abs( $delta ) );
			}
		}
		foreach ( $before->lines as $key => $line ) {
			if ( ! isset( $after->lines[ $key ] ) ) {
				$out[] = self::line( self::REMOVE, $line['product'], $line['variation'], $line['qty'] );
			}
		}
		foreach ( array_diff( $after->coupons, $before->coupons ) as $code ) {
			$out[] = self::coupon( self::APPLY_COUPON, $code );
		}
		foreach ( array_diff( $before->coupons, $after->coupons ) as $code ) {
			$out[] = self::coupon( self::REMOVE_COUPON, $code );
		}
		return $out;
	}

	/**
	 * A line change.
	 *
	 * @param string $type      ADD or REMOVE.
	 * @param int    $product   Product id.
	 * @param int    $variation Variation id.
	 * @param int    $qty       Size of the change.
	 * @return array{type: string, product: int, variation: int, qty: int, coupon: string}
	 */
	private static function line( string $type, int $product, int $variation, int $qty ): array {
		return array(
			'type'      => $type,
			'product'   => $product,
			'variation' => $variation,
			'qty'       => $qty,
			'coupon'    => '',
		);
	}

	/**
	 * A coupon change.
	 *
	 * @param string $type APPLY_COUPON or REMOVE_COUPON.
	 * @param string $code Coupon code.
	 * @return array{type: string, product: int, variation: int, qty: int, coupon: string}
	 */
	private static function coupon( string $type, string $code ): array {
		return array(
			'type'      => $type,
			'product'   => 0,
			'variation' => 0,
			'qty'       => 0,
			'coupon'    => $code,
		);
	}
}
