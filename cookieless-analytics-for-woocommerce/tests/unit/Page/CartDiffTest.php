<?php
/**
 * Cart snapshots, the cart difference and the request side of it.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Woo\Page\CartDiff;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\CartEvents;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\CartSnapshot;
use PHPUnit\Framework\TestCase;

final class CartDiffTest extends TestCase {

	private static function cart( array $lines, array $coupons = array() ): CartSnapshot {
		return CartSnapshot::from_cart( FakeCart::of( $lines, $coupons ) );
	}

	/**
	 * Changes as short strings: `add:12/0x2`, `apply_coupon:save10`.
	 */
	private static function short( array $changes ): array {
		return array_map(
			static fn( array $c ): string => '' !== $c['coupon'] ? $c['type'] . ':' . $c['coupon'] : $c['type'] . ':' . $c['product'] . '/' . $c['variation'] . 'x' . $c['qty'],
			$changes
		);
	}

	public function test_snapshot_reads_lines_and_coupons(): void {
		$snap = self::cart(
			array(
				'k1' => array( 12, 0, 2 ),
				'k2' => array( 20, 21, 1 ),
			),
			array( 'SAVE10', 'save10', ' Spring ' )
		);
		self::assertSame(
			array(
				'k1' => array( 'product' => 12, 'variation' => 0, 'qty' => 2 ),
				'k2' => array( 'product' => 20, 'variation' => 21, 'qty' => 1 ),
			),
			$snap->lines
		);
		self::assertSame( array( 'save10', 'spring' ), $snap->coupons );
		self::assertSame( 2, $snap->count_lines() );
		self::assertSame( 3, $snap->units() );
	}

	public function test_snapshot_drops_invalid_lines_and_reads_numeric_strings(): void {
		$cart = new FakeCart(
			array(
				'a' => array( 'product_id' => '7', 'variation_id' => '', 'quantity' => '3' ),
				'b' => array( 'product_id' => 0, 'quantity' => 1 ),
				'c' => array( 'product_id' => 5, 'quantity' => 0 ),
				'd' => 'not a line',
				'e' => array( 'product_id' => 9, 'quantity' => 1.5 ),
				'f' => array( 'product_id' => 4, 'quantity' => '1e3' ),
				'g' => array( 'product_id' => 3, 'variation_id' => -4, 'quantity' => 1 ),
			),
			array( '', 5, 'x' )
		);
		$snap = CartSnapshot::from_cart( $cart );
		self::assertSame( array( 'a', 'e', 'g' ), array_keys( $snap->lines ) );
		self::assertSame( 3, $snap->lines['a']['qty'] );
		self::assertSame( 1, $snap->lines['e']['qty'], 'a decimal quantity is floored' );
		self::assertSame( 0, $snap->lines['g']['variation'] );
		self::assertSame( array( 'x' ), $snap->coupons );
	}

	public function test_snapshot_of_something_else_is_empty(): void {
		self::assertSame( array(), CartSnapshot::from_cart( null )->lines );
		self::assertSame( array(), CartSnapshot::from_cart( new \stdClass() )->lines );
	}

	public function test_new_line_and_quantity_up_are_adds_with_the_change(): void {
		$before = self::cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$after  = self::cart(
			array(
				'k1' => array( 12, 0, 3 ),
				'k2' => array( 20, 21, 1 ),
			)
		);
		self::assertSame( array( 'add:12/0x2', 'add:20/21x1' ), self::short( CartDiff::changes( $before, $after ) ) );
	}

	public function test_quantity_down_and_missing_line_are_removals(): void {
		$before = self::cart(
			array(
				'k1' => array( 12, 0, 3 ),
				'k2' => array( 20, 21, 2 ),
			)
		);
		$after  = self::cart( array( 'k1' => array( 12, 0, 1 ) ) );
		self::assertSame( array( 'remove:12/0x2', 'remove:20/21x2' ), self::short( CartDiff::changes( $before, $after ) ) );
	}

	public function test_undo_restores_the_line_as_an_add(): void {
		$full    = self::cart( array( 'k1' => array( 12, 0, 2 ) ) );
		$removed = self::cart( array() );
		self::assertSame( array( 'remove:12/0x2' ), self::short( CartDiff::changes( $full, $removed ) ) );
		self::assertSame( array( 'add:12/0x2' ), self::short( CartDiff::changes( $removed, $full ) ) );
	}

	public function test_coupons_applied_and_removed(): void {
		$before = self::cart( array(), array( 'old' ) );
		$after  = self::cart( array(), array( 'new' ) );
		self::assertSame( array( 'apply_coupon:new', 'remove_coupon:old' ), self::short( CartDiff::changes( $before, $after ) ) );
	}

	public function test_same_cart_gives_nothing(): void {
		$cart = self::cart( array( 'k1' => array( 12, 0, 2 ) ), array( 'x' ) );
		self::assertSame( array(), CartDiff::changes( $cart, self::cart( array( 'k1' => array( 12, 0, 2 ) ), array( 'x' ) ) ) );
	}

	public function test_request_without_snapshot_derives_nothing(): void {
		$events = new CartEvents();
		self::assertFalse( $events->has_snapshot() );
		self::assertSame( 0, $events->derive( self::cart( array( 'k1' => array( 12, 0, 1 ) ) ) ) );
		self::assertSame( array(), $events->pending() );
	}

	public function test_request_moves_the_snapshot_forward_so_nothing_counts_twice(): void {
		$events = new CartEvents();
		$events->loaded( self::cart( array() ) );
		$two = self::cart( array( 'k1' => array( 12, 0, 2 ) ) );
		self::assertSame( 1, $events->derive( $two ) );
		self::assertSame( 0, $events->derive( $two ), 'a second comparison of the same cart finds nothing' );
		self::assertSame( 1, $events->derive( self::cart( array( 'k1' => array( 12, 0, 3 ) ) ) ) );
		self::assertSame( array( 'add:12/0x2', 'add:12/0x1' ), self::short( $events->take() ) );
		self::assertSame( array(), $events->pending() );
	}

	public function test_fill_and_empty_inside_one_request_gives_nothing(): void {
		$events = new CartEvents();
		$events->loaded( self::cart( array() ) );
		self::assertSame( 0, $events->derive( self::cart( array() ) ) );
		self::assertSame( array(), $events->pending() );
	}

	public function test_emptied_cart_drops_pending_and_stops_deriving(): void {
		$events = new CartEvents();
		$events->loaded( self::cart( array( 'k1' => array( 12, 0, 1 ) ) ) );
		$events->derive( self::cart( array( 'k1' => array( 12, 0, 2 ) ) ) );
		$events->emptied();
		self::assertTrue( $events->was_emptied() );
		self::assertSame( array(), $events->pending() );
		self::assertSame( 0, $events->derive( self::cart( array() ) ), 'the order empties the cart: no removal' );
		$events->keep( array( 'type' => CartDiff::ADD, 'product' => 1, 'variation' => 0, 'qty' => 1, 'coupon' => '' ) );
		self::assertSame( array(), $events->pending(), 'nothing is kept after the cart was emptied' );
	}

	public function test_a_later_load_restarts_the_comparison(): void {
		$events = new CartEvents();
		$events->loaded( self::cart( array() ) );
		$events->loaded( self::cart( array( 'merged' => array( 5, 0, 1 ) ) ) );
		self::assertSame( 0, $events->derive( self::cart( array( 'merged' => array( 5, 0, 1 ) ) ) ), 'a sign-in merge is not an add' );
	}

	public function test_kept_change_is_pending_again(): void {
		$events = new CartEvents();
		$change = array( 'type' => CartDiff::ADD, 'product' => 1, 'variation' => 0, 'qty' => 1, 'coupon' => '' );
		$events->keep( $change );
		self::assertSame( array( $change ), $events->pending() );
	}
}
