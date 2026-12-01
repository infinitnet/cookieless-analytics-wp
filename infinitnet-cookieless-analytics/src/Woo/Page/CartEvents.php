<?php
/**
 * Cart events of one request, from a cart difference.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

/**
 * The request side of plan 4.5:
 *
 * 1. `woocommerce_cart_loaded_from_session` takes a snapshot (loaded()).
 * 2. derive() compares the current cart with the snapshot, keeps the changes as pending events and moves the
 *    snapshot forward. It runs before the page is rendered, in the footer and at `shutdown`.
 * 3. After `woocommerce_cart_emptied` (the cart is cleared after an order) nothing is derived any more and the
 *    pending events of this request are dropped.
 *
 * Without a snapshot nothing is derived either: then the cart was never loaded in this request, and every
 * difference would be a guess.
 */
final class CartEvents {

	/**
	 * Cart at the last comparison.
	 *
	 * @var CartSnapshot|null
	 */
	private ?CartSnapshot $snapshot = null;

	/**
	 * Whether the cart was emptied in this request.
	 *
	 * @var bool
	 */
	private bool $emptied = false;

	/**
	 * Changes derived and not handed on yet.
	 *
	 * @var list<array{type: string, product: int, variation: int, qty: int, coupon: string}>
	 */
	private array $pending = array();

	/**
	 * Hook callback of `woocommerce_cart_loaded_from_session`: the start of the comparison. A later load (for
	 * example after a sign-in merged two carts) starts it again, so a merge is not taken for a shopper's change.
	 *
	 * @param CartSnapshot $cart Cart as loaded.
	 */
	public function loaded( CartSnapshot $cart ): void {
		$this->snapshot = $cart;
	}

	/**
	 * Hook callback of `woocommerce_cart_emptied`.
	 */
	public function emptied(): void {
		$this->emptied = true;
		$this->pending = array();
	}

	/**
	 * Whether the cart was emptied in this request.
	 *
	 * @return bool
	 */
	public function was_emptied(): bool {
		return $this->emptied;
	}

	/**
	 * Whether a snapshot exists, so derive() can compare.
	 *
	 * @return bool
	 */
	public function has_snapshot(): bool {
		return null !== $this->snapshot;
	}

	/**
	 * Compares the cart with the snapshot and keeps the changes.
	 *
	 * @param CartSnapshot $current Cart now.
	 * @return int Changes found.
	 */
	public function derive( CartSnapshot $current ): int {
		if ( $this->emptied || null === $this->snapshot ) {
			return 0;
		}
		$changes        = CartDiff::changes( $this->snapshot, $current );
		$this->snapshot = $current;
		foreach ( $changes as $change ) {
			$this->pending[] = $change;
		}
		return count( $changes );
	}

	/**
	 * The pending changes, without removing them.
	 *
	 * @return list<array{type: string, product: int, variation: int, qty: int, coupon: string}>
	 */
	public function pending(): array {
		return $this->pending;
	}

	/**
	 * Puts a change back that could not be handed on, so the end of the request queues it.
	 *
	 * @param array{type: string, product: int, variation: int, qty: int, coupon: string} $change A change from take().
	 */
	public function keep( array $change ): void {
		if ( ! $this->emptied ) {
			$this->pending[] = $change;
		}
	}

	/**
	 * Returns the pending changes and forgets them.
	 *
	 * @return list<array{type: string, product: int, variation: int, qty: int, coupon: string}>
	 */
	public function take(): array {
		$out           = $this->pending;
		$this->pending = array();
		return $out;
	}
}
