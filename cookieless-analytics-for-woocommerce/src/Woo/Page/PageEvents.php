<?php
/**
 * The store events a page sends: names and properties.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * Turns a page context into its one page event and cart changes into cart events (plan 3.1 and 3.2).
 *
 * - `view_item`: product page; `view_item_list`: shop, product taxonomy or product search (setting "Product and
 *   list views").
 * - `view_cart`: cart page; `add_to_cart`, `remove_from_cart`, `apply_coupon`, `remove_coupon`: cart changes
 *   (setting "Cart events").
 * - `begin_checkout`: checkout page with a cart that is not empty, not order received or order pay (setting
 *   "Checkout steps").
 *
 * Every name passes the filter `cawp_event_name` (`string $name`, `string $event`): a valid event name renames
 * the event, anything else keeps the default.
 */
final class PageEvents {

	public const VIEW_ITEM        = 'view_item';
	public const VIEW_ITEM_LIST   = 'view_item_list';
	public const VIEW_CART        = 'view_cart';
	public const BEGIN_CHECKOUT   = 'begin_checkout';
	public const ADD_TO_CART      = 'add_to_cart';
	public const REMOVE_FROM_CART = 'remove_from_cart';
	public const APPLY_COUPON     = 'apply_coupon';
	public const REMOVE_COUPON    = 'remove_coupon';

	/**
	 * Property builder.
	 *
	 * @var ProductData
	 */
	private ProductData $data;

	/**
	 * Returns the filtered name of an event.
	 *
	 * @var \Closure(string): mixed
	 */
	private \Closure $rename;

	/**
	 * Names already resolved.
	 *
	 * @var array<string, string>
	 */
	private array $names = array();

	/**
	 * Constructor.
	 *
	 * @param ProductData   $data   Property builder.
	 * @param \Closure|null $rename Returns the filtered name for a default name; defaults to `cawp_event_name`.
	 */
	public function __construct( ProductData $data, ?\Closure $rename = null ) {
		$this->data   = $data;
		$this->rename = $rename ?? static function ( string $event ): mixed {
			/**
			 * Name of a store event sent by the page.
			 *
			 * @param string $name  Default name, for example `add_to_cart`.
			 * @param string $event The default name again, as a stable key.
			 */
			return apply_filters( 'cawp_event_name', $event, $event );
		};
	}

	/**
	 * The event name to send for a default name.
	 *
	 * @param string $event One of the constants.
	 * @return string
	 */
	public function name( string $event ): string {
		if ( ! isset( $this->names[ $event ] ) ) {
			$name                  = ( $this->rename )( $event );
			$this->names[ $event ] = is_string( $name ) && Limits::is_event_name( $name ) ? $name : $event;
		}
		return $this->names[ $event ];
	}

	/**
	 * The page event of a page.
	 *
	 * @param PageContext          $page     What the page shows.
	 * @param array<string, mixed> $settings Settings (`Options::all()`).
	 * @param CartSnapshot|null    $cart     The cart, for cart and checkout pages.
	 * @param float                $value    Cart total.
	 * @return array{0: string, 1: array<string, string|int|float|bool>}|null Name and properties, or null.
	 */
	public function for_page( PageContext $page, array $settings, ?CartSnapshot $cart, float $value ): ?array {
		switch ( $page->kind ) {
			case PageContext::PRODUCT:
				if ( true !== ( $settings['send_views'] ?? true ) ) {
					return null;
				}
				$props = $this->data->view_item( $page->product_id );
				return null === $props ? null : array( $this->name( self::VIEW_ITEM ), $props );
			case PageContext::LIST:
				if ( true !== ( $settings['send_views'] ?? true ) ) {
					return null;
				}
				return array( $this->name( self::VIEW_ITEM_LIST ), $this->data->item_list( $page ) );
			case PageContext::CART:
				if ( true !== ( $settings['send_cart'] ?? true ) ) {
					return null;
				}
				return array( $this->name( self::VIEW_CART ), $this->data->cart( $cart ?? new CartSnapshot(), $value ) );
			case PageContext::CHECKOUT:
				if ( true !== ( $settings['send_checkout'] ?? true ) || null === $cart || 0 === $cart->count_lines() ) {
					return null;
				}
				return array( $this->name( self::BEGIN_CHECKOUT ), $this->data->cart( $cart, $value ) );
		}
		return null;
	}

	/**
	 * Cart events for cart changes.
	 *
	 * @param list<array{type: string, product: int, variation: int, qty: int, coupon: string}> $changes    From CartDiff::changes().
	 * @param bool                                                                              $with_codes Whether coupon codes are sent as values.
	 * @return list<array{0: string, 1: array<string, string|int|float|bool>}>
	 */
	public function for_changes( array $changes, bool $with_codes ): array {
		$out = array();
		foreach ( $changes as $change ) {
			switch ( $change['type'] ) {
				case CartDiff::ADD:
					$out[] = array( $this->name( self::ADD_TO_CART ), $this->data->cart_line( $change['product'], $change['variation'], $change['qty'] ) );
					break;
				case CartDiff::REMOVE:
					$out[] = array( $this->name( self::REMOVE_FROM_CART ), $this->data->cart_line( $change['product'], $change['variation'], $change['qty'] ) );
					break;
				case CartDiff::APPLY_COUPON:
					$out[] = array( $this->name( self::APPLY_COUPON ), $this->data->coupon( $change['coupon'], $with_codes ) );
					break;
				case CartDiff::REMOVE_COUPON:
					$out[] = array( $this->name( self::REMOVE_COUPON ), $this->data->coupon( $change['coupon'], $with_codes ) );
					break;
			}
		}
		return $out;
	}
}
