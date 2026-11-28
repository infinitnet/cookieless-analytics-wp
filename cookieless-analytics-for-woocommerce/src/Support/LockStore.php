<?php
/**
 * Atomic storage for locks.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Three atomic operations on one named row. WpdbLockStore uses the options table; tests use an array.
 */
interface LockStore {

	/**
	 * Stores a value only when the name is free.
	 *
	 * @param string $name  Lock name.
	 * @param string $value Value.
	 * @return bool True when this call created the row.
	 */
	public function add( string $name, string $value ): bool;

	/**
	 * Replaces a value only when it still equals the expected one.
	 *
	 * @param string $name     Lock name.
	 * @param string $expected Value read before.
	 * @param string $value    New value.
	 * @return bool True when this call replaced it.
	 */
	public function replace( string $name, string $expected, string $value ): bool;

	/**
	 * Deletes the row only when it still holds the expected value.
	 *
	 * @param string $name     Lock name.
	 * @param string $expected Value to match.
	 * @return bool True when this call deleted it.
	 */
	public function remove( string $name, string $expected ): bool;

	/**
	 * Reads the current value without any cache.
	 *
	 * @param string $name Lock name.
	 * @return string|null Null when the name is free.
	 */
	public function read( string $name ): ?string;
}
