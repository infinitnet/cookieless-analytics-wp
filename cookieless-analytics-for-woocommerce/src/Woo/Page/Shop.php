<?php
/**
 * What the page events read from WordPress and WooCommerce.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

/**
 * One small seam between the page events and the running shop, so every decision runs in unit tests against a
 * fake. WcShop is the WooCommerce implementation.
 */
interface Shop {

	/**
	 * The visitor's session, when WooCommerce built one for this request (it may not exist yet).
	 *
	 * @return SessionStore|null
	 */
	public function session(): ?SessionStore;

	/**
	 * The current cart.
	 *
	 * @return CartSnapshot|null Null when no cart is loaded.
	 */
	public function cart(): ?CartSnapshot;

	/**
	 * The cart total the shopper would pay now (`WC_Cart::get_total( 'edit' )`).
	 *
	 * @return float
	 */
	public function cart_value(): float;

	/**
	 * What the current page shows. Call it after the main query ran.
	 *
	 * @return PageContext
	 */
	public function page(): PageContext;

	/**
	 * Whether the request is a visitor's front end, AJAX or Store API request (not admin, cron, CLI or another REST
	 * route).
	 *
	 * @return bool
	 */
	public function request_allowed(): bool;

	/**
	 * Whether the browser runs this response as a page: a navigation, not a document a script fetched. The classic
	 * cart script (`cart.js`) fetches the cart page with jQuery AJAX for "Update cart", remove and undo, and keeps
	 * only the cart form of the answer, so nothing printed in that answer's footer ever runs.
	 *
	 * @return bool
	 */
	public function renders_document(): bool;

	/**
	 * Roles of the current user; a super admin of a network counts as `administrator`.
	 *
	 * @return list<string>
	 */
	public function roles(): array;

	/**
	 * Sends the no-cache headers and defines `DONOTCACHEPAGE`.
	 *
	 * @return bool Whether the headers could still be sent.
	 */
	public function nocache(): bool;

	/**
	 * URL of the sync endpoint, relative to the site root (`/?wc-ajax=cawp_sync`).
	 *
	 * @return string
	 */
	public function sync_url(): string;

	/**
	 * A product or variation (`wc_get_product()`).
	 *
	 * @param int $id Product id.
	 * @return object|null
	 */
	public function product( int $id ): ?object;

	/**
	 * The price shown to the shopper (`wc_get_price_to_display()`).
	 *
	 * @param object $product Product.
	 * @return float
	 */
	public function price( object $product ): float;

	/**
	 * Name of the product's first category; empty without one.
	 *
	 * @param int $product_id Product id (the parent for a variation).
	 * @return string
	 */
	public function category( int $product_id ): string;

	/**
	 * The shop currency.
	 *
	 * @return string
	 */
	public function currency(): string;

	/**
	 * Discount type of a coupon (`percent`, `fixed_cart`, `fixed_product`, ...); empty when unknown.
	 *
	 * @param string $code Coupon code.
	 * @return string
	 */
	public function coupon_type( string $code ): string;
}
