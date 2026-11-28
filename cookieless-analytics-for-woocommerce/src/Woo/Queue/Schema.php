<?php
/**
 * The outbox table definition.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

use Infinitnet\CookielessAnalyticsWP\Support\OptionStore;

/**
 * Creates and upgrades `{prefix}cawp_outbox` with `dbDelta()`. The table is per site; it is created on first use,
 * so a new site of a network gets it the first time its store module loads. The schema version is kept in the
 * option `cawp_outbox_version` (autoloaded, it is read on every request that loads the store module).
 */
final class Schema {

	/** Table name without the site prefix. */
	public const TABLE = 'cawp_outbox';

	/** Schema version of the code. */
	public const VERSION = '1';

	/** Option holding the installed schema version. */
	public const VERSION_OPTION = 'cawp_outbox_version';

	/** Transient set after a failed create, so the next requests do not repeat it. */
	public const RETRY_TRANSIENT = 'cawp_outbox_retry';

	/** Seconds before a failed create is tried again. */
	public const RETRY_AFTER = 300;

	/**
	 * Table name with prefix.
	 *
	 * @param string $prefix Site table prefix.
	 * @return string
	 */
	public static function table( string $prefix ): string {
		return $prefix . self::TABLE;
	}

	/**
	 * The `CREATE TABLE` statement in the form `dbDelta()` reads (two spaces after PRIMARY KEY, one column per line).
	 *
	 * @param string $prefix  Site table prefix.
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	public static function sql( string $prefix, string $collate = '' ): string {
		$table = self::table( $prefix );
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  op varchar(10) NOT NULL,
  ref varchar(64) NOT NULL DEFAULT '',
  event_ts bigint(20) NOT NULL DEFAULT 0,
  sid char(20) DEFAULT NULL,
  sid_at bigint(20) DEFAULT NULL,
  flags int(10) unsigned NOT NULL DEFAULT 0,
  state varchar(10) NOT NULL,
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  next_at bigint(20) NOT NULL DEFAULT 0,
  last_error varchar(64) NOT NULL DEFAULT '',
  meta varchar(200) NOT NULL DEFAULT '',
  created bigint(20) NOT NULL DEFAULT 0,
  updated bigint(20) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY order_op_ref (order_id,op,ref),
  KEY state_next (state,next_at)
) {$collate};";
	}

	/**
	 * Whether the installed schema is current.
	 *
	 * @param OptionStore $options Option storage.
	 * @return bool
	 */
	public static function current( OptionStore $options ): bool {
		return self::VERSION === $options->get( self::VERSION_OPTION, '' );
	}

	/**
	 * Creates or upgrades the table when the stored version differs. Safe to call on every request: with the stored
	 * version current it reads one autoloaded option and runs no SQL, and after a failed create (a database user
	 * without CREATE) it waits five minutes before the next `dbDelta()`.
	 *
	 * @param OptionStore $options Option storage.
	 * @return bool True when the table is current.
	 */
	public static function ensure( OptionStore $options ): bool {
		if ( self::current( $options ) ) {
			return true;
		}
		if ( function_exists( 'get_transient' ) && false !== get_transient( self::RETRY_TRANSIENT ) ) {
			return false;
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return false;
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			if ( ! defined( 'ABSPATH' ) ) {
				return false;
			}
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( self::sql( (string) $wpdb->prefix, (string) $wpdb->get_charset_collate() ) );
		$table = self::table( (string) $wpdb->prefix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks the table dbDelta just created.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $found !== $table ) {
			if ( function_exists( 'set_transient' ) ) {
				set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_AFTER );
			}
			return false;
		}
		$options->set( self::VERSION_OPTION, self::VERSION, true );
		return true;
	}
}
