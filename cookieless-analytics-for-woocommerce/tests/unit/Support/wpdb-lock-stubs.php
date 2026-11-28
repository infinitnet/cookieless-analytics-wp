<?php
/**
 * The object cache function the lock store calls, in its namespace, for the lock SQL test.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

if ( ! function_exists( __NAMESPACE__ . '\wp_cache_delete' ) ) {
	/**
	 * Records cache deletes.
	 *
	 * @param string $key   Key.
	 * @param string $group Group.
	 * @return bool
	 */
	function wp_cache_delete( string $key, string $group = '' ): bool {
		\Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support\LockSqlTest::$cache_deletes[] = $group . ':' . $key;
		return true;
	}
}
