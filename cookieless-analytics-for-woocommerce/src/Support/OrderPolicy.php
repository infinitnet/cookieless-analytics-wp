<?php
/**
 * Which orders the plugin reports.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * The order filter shared by the order module (what to queue), the admin module (what the settings mean) and the
 * front end (excluded roles). It works on plain values; `Woo\OrderFilter` reads them from a `WC_Order`.
 */
interface OrderPolicy {

	public const SKIP_NONE     = '';
	public const SKIP_STATUS   = 'status';
	public const SKIP_SOURCE   = 'source';
	public const SKIP_ROLE     = 'role';
	public const SKIP_OBJECTED = 'objected';
	public const SKIP_DISABLED = 'disabled';

	/**
	 * Whether orders are reported at all (the orders event group).
	 *
	 * @return bool
	 */
	public function enabled(): bool;

	/**
	 * Whether an order status counts as a purchase.
	 *
	 * @param string $status Status with or without the `wc-` prefix.
	 * @return bool
	 */
	public function counts_status( string $status ): bool;

	/**
	 * Whether an order source (`created_via`) is reported.
	 *
	 * @param string $created_via Order source, for example `checkout`, `store-api`, `admin`.
	 * @return bool
	 */
	public function accepts_source( string $created_via ): bool;

	/**
	 * Whether any of a user's roles is excluded from counting.
	 *
	 * @param string[] $roles Role slugs; empty for a guest.
	 * @return bool
	 */
	public function excludes_roles( array $roles ): bool;

	/**
	 * Whether orders of visitors who objected are skipped completely.
	 *
	 * @return bool
	 */
	public function skips_objected(): bool;

	/**
	 * Why an order is not reported.
	 *
	 * @param string   $status      Status.
	 * @param string   $created_via Order source.
	 * @param string[] $roles       Roles of the customer; empty for a guest.
	 * @param bool     $objected    Whether the shopper opted out or sent a privacy signal.
	 * @return string One of the SKIP_* constants; SKIP_NONE when the order is reported.
	 */
	public function skip_reason( string $status, string $created_via, array $roles, bool $objected ): string;
}
