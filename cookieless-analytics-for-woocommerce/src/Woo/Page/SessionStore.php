<?php
/**
 * The visitor's record of the page events, next to the WooCommerce session.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

/**
 * One small key value record per WooCommerce session (TransientStore). It exists only while the visitor has a
 * WooCommerce session; the plugin never starts one and never sets a cookie. Keys: `cawp_sid` (Attribution),
 * `cawp_q` (SessionQueue), `cawp_rl` (the sync call counter).
 */
interface SessionStore {

	/**
	 * Whether the visitor already has a session (a session cookie, or a signed-in user).
	 *
	 * @return bool
	 */
	public function exists(): bool;

	/**
	 * A value of this request's copy, read once per request.
	 *
	 * @param string $key Key.
	 * @return mixed Null when missing.
	 */
	public function get( string $key ): mixed;

	/**
	 * Sets a value of this request's copy; null removes it. commit() stores the change.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function set( string $key, mixed $value ): void;

	/**
	 * The value as stored right now, read again, so a write can build on what a concurrent request saved meanwhile.
	 *
	 * @param string $key Key.
	 * @return mixed Null when missing.
	 */
	public function fresh( string $key ): mixed;

	/**
	 * Stores the keys this request changed on top of the stored record; other keys keep their stored value.
	 */
	public function commit(): void;
}
