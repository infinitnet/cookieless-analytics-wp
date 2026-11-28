<?php
/**
 * Proxy state in the object cache or in transients.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * With a persistent object cache the state lives there (group `cawp_proxy`), so a proxied post writes nothing to
 * the database. Without one it lives in transients named `cawp_px_<key>`, which expire on their own and are listed
 * for uninstall under that prefix.
 */
final class WpStateStore implements StateStore {

	/** Transient name prefix. */
	public const PREFIX = 'cawp_px_';

	/** Object cache group. */
	public const GROUP = 'cawp_proxy';

	/**
	 * Reads a value.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( string $key ): mixed {
		if ( wp_using_ext_object_cache() ) {
			$found = false;
			$value = wp_cache_get( $key, self::GROUP, false, $found );
			return $found ? $value : null;
		}
		$value = get_transient( self::PREFIX . $key );
		return false === $value ? null : $value;
	}

	/**
	 * Stores a value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param int    $ttl   Lifetime in seconds.
	 */
	public function set( string $key, mixed $value, int $ttl ): void {
		$ttl = max( 1, $ttl );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $key, $value, self::GROUP, $ttl );
			return;
		}
		set_transient( self::PREFIX . $key, $value, $ttl );
	}

	/**
	 * Deletes a value.
	 *
	 * @param string $key Key.
	 */
	public function delete( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, self::GROUP );
			return;
		}
		delete_transient( self::PREFIX . $key );
	}
}
