<?php
/**
 * Short lived proxy state.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * Storage of the rate limit buckets, the breaker state, the script cache and the last problem seen. Values are
 * small arrays that expire on their own; losing one only resets a limit. Keys are short ASCII names.
 */
interface StateStore {

	/**
	 * Reads a value.
	 *
	 * @param string $key Key.
	 * @return mixed Null when absent or expired.
	 */
	public function get( string $key ): mixed;

	/**
	 * Stores a value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param int    $ttl   Lifetime in seconds.
	 */
	public function set( string $key, mixed $value, int $ttl ): void;

	/**
	 * Deletes a value.
	 *
	 * @param string $key Key.
	 */
	public function delete( string $key ): void;
}
