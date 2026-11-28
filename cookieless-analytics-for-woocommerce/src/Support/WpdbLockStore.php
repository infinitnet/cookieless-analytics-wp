<?php
/**
 * Lock storage in the options table.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Each lock is one row `cawp_lock_<name>` in the site's options table, not autoloaded. The operations are single
 * SQL statements, so they are atomic on MySQL, MariaDB and SQLite. `add_option()` cannot be used: it upserts,
 * so two processes would both believe they created the row. The option cache is bypassed and cleared, because
 * another process changes these rows.
 */
final class WpdbLockStore implements LockStore {

	public const PREFIX = 'cawp_lock_';

	/**
	 * Stores a value only when the name is free.
	 *
	 * @param string $name  Lock name.
	 * @param string $value Value.
	 * @return bool
	 */
	public function add( string $name, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic insert-if-absent; no WordPress API offers it.
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::PREFIX . $name, $value ) );
		$this->forget( $name );
		return 1 === $rows;
	}

	/**
	 * Replaces a value only when it still equals the expected one.
	 *
	 * @param string $name     Lock name.
	 * @param string $expected Value read before.
	 * @param string $value    New value.
	 * @return bool
	 */
	public function replace( string $name, string $expected, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare and swap in one statement.
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::PREFIX . $name, $expected ) );
		$this->forget( $name );
		return 1 === $rows;
	}

	/**
	 * Deletes the row only when it still holds the expected value.
	 *
	 * @param string $name     Lock name.
	 * @param string $expected Value to match.
	 * @return bool
	 */
	public function remove( string $name, string $expected ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional delete in one statement.
		$rows = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::PREFIX . $name, $expected ) );
		$this->forget( $name );
		return 1 === $rows;
	}

	/**
	 * Reads the current value without any cache.
	 *
	 * @param string $name Lock name.
	 * @return string|null
	 */
	public function read( string $name ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another process writes this row; a cached read would be wrong.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $name ) );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Clears the option caches for one lock.
	 *
	 * @param string $name Lock name.
	 */
	private function forget( string $name ): void {
		wp_cache_delete( self::PREFIX . $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
