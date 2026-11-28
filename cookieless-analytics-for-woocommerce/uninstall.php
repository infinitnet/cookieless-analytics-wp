<?php
/**
 * Uninstall: removes the plugin's data on every site, honoring each site's "Remove all plugin data on uninstall".
 *
 * WordPress includes this file when the plugin is deleted, after it was deactivated, so the plugin itself is not
 * loaded here and WooCommerce may be inactive. Per site (every site of a network):
 *
 * - Always removed: the lock rows `cawp_lock_*`, the transients `cawp_*` (among them `cawp_last_check`, the
 *   visitor records `cawp_v_*` and the proxy's state `cawp_px_*`), the proxy's daily WP-Cron event
 *   `cawp_proxy_daily_check`, and the queue's scheduled actions `cawp_flush` and `cawp_cleanup`, through the Action
 *   Scheduler API when it is loaded and directly from the site's Action Scheduler table when it exists, plus their
 *   WP-Cron fallback.
 * - Removed only while "Remove all plugin data on uninstall" is on (the default): the options, the queue options,
 *   the outbox table, the order meta `_cawp_reported` and `_cawp_objected` in both order storages, and the queue's past actions and
 *   their logs.
 *
 * With a persistent object cache, transients live in the cache and cannot be listed: `cawp_last_check` is deleted
 * by name, and so are the proxy's fixed keys (script copy, breaker, site bucket, last problem) in its cache group.
 * The visitor records and the proxy's per visitor buckets, named by a hash, expire on their own within a day.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP;

use Infinitnet\CookielessAnalyticsWP\Admin\ConnectionCheck;
use Infinitnet\CookielessAnalyticsWP\Proxy\EventRoute;
use Infinitnet\CookielessAnalyticsWP\Proxy\Recheck;
use Infinitnet\CookielessAnalyticsWP\Proxy\ScriptRoute;
use Infinitnet\CookielessAnalyticsWP\Proxy\WpStateStore;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\WpdbLockStore;
use Infinitnet\CookielessAnalyticsWP\Support\WpOptionStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\ActionScheduler;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\QueueState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Schema;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Autoloader.php';
if ( ! class_exists( Plugin::class ) ) {
	Autoloader::register( __NAMESPACE__, __DIR__ . '/src' );
}

/**
 * Whether a table of the current site exists.
 *
 * @param string $table Table name with prefix.
 * @return bool
 */
$cawp_table_exists = static function ( string $table ): bool {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall, one look per table.
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
};

/**
 * Deletes option rows of the current site whose name starts with a prefix.
 *
 * @param string $prefix Option name prefix.
 */
$cawp_delete_option_prefix = static function ( string $prefix ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall; no API deletes options by prefix.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
};

/**
 * Removes the queue's actions from the current site's Action Scheduler table: the pending ones, or every one.
 *
 * @param bool $all Whether past actions (complete, failed, canceled) and their logs go too.
 */
$cawp_delete_actions = static function ( bool $all ) use ( $cawp_table_exists ): void {
	global $wpdb;
	$actions = $wpdb->prefix . 'actionscheduler_actions';
	if ( ! $cawp_table_exists( $actions ) ) {
		return;
	}
	$select = $all
		? $wpdb->prepare( 'SELECT action_id FROM %i WHERE hook IN (%s, %s)', $actions, Scheduler::FLUSH, Scheduler::CLEANUP )
		: $wpdb->prepare( 'SELECT action_id FROM %i WHERE hook IN (%s, %s) AND status = %s', $actions, Scheduler::FLUSH, Scheduler::CLEANUP, 'pending' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- uninstall; prepared above.
	$ids  = array_map( 'intval', (array) $wpdb->get_col( $select ) );
	$logs = $wpdb->prefix . 'actionscheduler_logs';
	$logs = $cawp_table_exists( $logs ) ? $logs : '';
	foreach ( array_chunk( $ids, 500 ) as $chunk ) {
		$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
		foreach ( '' !== $logs ? array( $logs, $actions ) : array( $actions ) as $table ) {
			$values = array_merge( array( $table ), $chunk );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall; no API deletes past actions or their logs; $in holds only %d placeholders.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE action_id IN ({$in})", ...$values ) );
		}
	}
	$groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $all && $cawp_table_exists( $groups ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall; the group holds only this plugin's actions.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE slug = %s', $groups, Scheduler::GROUP ) );
	}
};

/**
 * Uninstalls on the current site.
 */
$cawp_uninstall_site = static function () use ( $cawp_table_exists, $cawp_delete_option_prefix, $cawp_delete_actions ): void {
	global $wpdb;
	$remove = ( new Options( new WpOptionStore(), null, Plugin::allow_local() ) )->remove_data_on_uninstall();

	// Always: scheduled actions, locks and transients.
	if ( $cawp_table_exists( $wpdb->prefix . 'actionscheduler_actions' ) ) {
		ActionScheduler::unschedule_all();
	} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		// No Action Scheduler table on this site: only the WP-Cron fallback can hold the actions.
		wp_clear_scheduled_hook( Scheduler::FLUSH );
		wp_clear_scheduled_hook( Scheduler::CLEANUP );
	}
	$cawp_delete_actions( $remove );
	$cawp_delete_option_prefix( WpdbLockStore::PREFIX );
	$cawp_delete_option_prefix( '_transient_cawp_' );
	$cawp_delete_option_prefix( '_transient_timeout_cawp_' );
	delete_transient( ConnectionCheck::TRANSIENT );
	delete_transient( Schema::RETRY_TRANSIENT );
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( Recheck::HOOK );
	}
	// The proxy's fixed keys, by name: as transients, and in its own group where a persistent object cache holds them.
	foreach ( array( ScriptRoute::CACHE_KEY, ScriptRoute::LOCK_KEY, EventRoute::BREAKER_KEY, EventRoute::SITE_KEY, EventRoute::NOTE_KEY ) as $cawp_key ) {
		delete_transient( WpStateStore::PREFIX . $cawp_key );
		wp_cache_delete( $cawp_key, WpStateStore::GROUP );
	}

	if ( $remove ) {
		foreach ( array_merge( Options::option_names(), array( QueueState::OPTION, Schema::VERSION_OPTION ) ) as $option ) {
			delete_option( $option );
		}
		$outbox = Schema::table( (string) $wpdb->prefix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall drops the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $outbox ) );

		// Order meta in both order storages: the HPOS meta table and post meta (legacy storage and the HPOS copy).
		$orders_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $cawp_table_exists( $orders_meta ) ) {
			foreach ( ReportedState::META_KEYS as $cawp_meta_key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall; no API deletes order meta by key.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $orders_meta, $cawp_meta_key ) );
			}
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
				wp_cache_flush_group( 'orders' );
			}
		}
		foreach ( ReportedState::META_KEYS as $cawp_meta_key ) {
			delete_post_meta_by_key( $cawp_meta_key );
		}
	}

	// The rows above were deleted around the options API; drop what this request cached of them.
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields'                 => 'ids',
			'number'                 => 0,
			'update_site_meta_cache' => false,
		)
	) as $cawp_site_id ) {
		switch_to_blog( (int) $cawp_site_id );
		$cawp_uninstall_site();
		restore_current_blog();
	}
} else {
	$cawp_uninstall_site();
}
