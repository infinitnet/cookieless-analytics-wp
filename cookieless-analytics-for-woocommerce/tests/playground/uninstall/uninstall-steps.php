<?php
/**
 * Steps of the uninstall runs (scripts/playground-uninstall.mjs), each run in its own request by a blueprint
 * `runPHP` step after `wp-load.php`. The step and its arguments come from the global `$cawp_step`
 * (`array( 'run' => <run>, 'name' => <step>, 'label' => <result key>, 'args' => array() )`). Every step adds its
 * facts to `/cawp-out/<run>.json` under its label; the runner asserts on them. Facts are read with SQL where a
 * cached read could hide a leftover.
 *
 * The snapshot and uninstall steps use no plugin class: the plugin is not loaded there, and uninstall.php must
 * load what it needs itself. Test only, never part of the plugin ZIP.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.AlternativeFunctions -- test steps.

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Infinitnet\CookielessAnalyticsWP\Admin\ConnectionCheck;
use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\WpOptionStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\TransientStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\ActionScheduler;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\QueueState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Schema;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;

const CAWP_UNINSTALL_FILE    = 'cookieless-analytics-for-woocommerce/cookieless-analytics-for-woocommerce.php';
const CAWP_UNINSTALL_SITEKEY = 'abcdefghij0123456789';

require_once ABSPATH . 'wp-admin/includes/plugin.php';

/**
 * Adds facts to the run's result file.
 *
 * @param string $label Result key.
 * @param mixed  $data  Facts.
 */
function cawp_uninstall_record( string $label, mixed $data ): void {
	global $cawp_step;
	$file = '/cawp-out/' . $cawp_step['run'] . '.json';
	$all  = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
	$all  = is_array( $all ) ? $all : array();
	$all[ $label ] = $data;
	file_put_contents( $file, (string) wp_json_encode( $all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
}

/**
 * Whether a table of the current site exists.
 *
 * @param string $table Table with prefix.
 * @return bool
 */
function cawp_uninstall_table( string $table ): bool {
	global $wpdb;
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * What the current site holds of the plugin's data, read with SQL.
 *
 * @return array<string, mixed>
 */
function cawp_uninstall_snapshot(): array {
	global $wpdb;
	$options = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'cawp%' OR option_name LIKE '\\_transient\\_%cawp%' ORDER BY option_name" );
	$out     = array(
		'blog_id'  => get_current_blog_id(),
		'prefix'   => $wpdb->prefix,
		'options'  => array_values( $options ),
		'outbox'   => cawp_uninstall_table( $wpdb->prefix . 'cawp_outbox' ),
		'cron'     => array(),
		'settings' => maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cawp_settings' ) ) ),
		'ref'      => $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cawp_ref_secret' ) ),
	);
	foreach ( (array) _get_cron_array() as $hooks ) {
		foreach ( array_keys( (array) $hooks ) as $hook ) {
			if ( str_starts_with( (string) $hook, 'cawp_' ) ) {
				$out['cron'][] = $hook;
			}
		}
	}
	$actions = $wpdb->prefix . 'actionscheduler_actions';
	if ( cawp_uninstall_table( $actions ) ) {
		$out['actions'] = $wpdb->get_results( "SELECT hook, status, COUNT(*) AS n FROM {$actions} WHERE SUBSTR(hook, 1, 5) = 'cawp_' OR hook = 'example_other_hook' GROUP BY hook, status ORDER BY hook, status", ARRAY_A );
		$out['logs']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_logs l JOIN {$actions} a ON a.action_id = l.action_id WHERE SUBSTR(a.hook, 1, 5) = 'cawp_'" );
		$out['orphan_logs'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_logs l LEFT JOIN {$actions} a ON a.action_id = l.action_id WHERE a.action_id IS NULL" );
		$out['group']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", 'cookieless-analytics' ) );
	}
	$meta = array();
	if ( cawp_uninstall_table( $wpdb->prefix . 'wc_orders_meta' ) ) {
		$meta['hpos'] = $wpdb->get_results( "SELECT meta_key, COUNT(*) AS n FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key IN ('_cawp_reported', '_cawp_objected', '_other_meta') GROUP BY meta_key ORDER BY meta_key", ARRAY_A );
	}
	$meta['posts'] = $wpdb->get_results( "SELECT meta_key, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key IN ('_cawp_reported', '_cawp_objected', '_other_meta') GROUP BY meta_key ORDER BY meta_key", ARRAY_A );
	$out['meta']   = $meta;
	return $out;
}

/**
 * Facts about the plugin as booted in this request.
 *
 * @return array<string, mixed>
 */
function cawp_uninstall_boot_facts(): array {
	global $wpdb;
	$woo = class_exists( Plugin::class ) ? Plugin::instance()->module( 'Infinitnet\\CookielessAnalyticsWP\\Woo\\Module' ) : null;
	return array(
		'blog_id'        => get_current_blog_id(),
		'prefix'         => $wpdb->prefix,
		'active'         => is_plugin_active( CAWP_UNINSTALL_FILE ),
		'network_active' => is_multisite() && is_plugin_active_for_network( CAWP_UNINSTALL_FILE ),
		'plugin_loaded'  => class_exists( Plugin::class, false ),
		'woo'            => null === $woo ? null : $woo->status(),
		'wc'             => defined( 'WC_VERSION' ) ? WC_VERSION : null,
		'site_key'       => class_exists( Plugin::class, false ) ? Plugin::instance()->options()->get( 'site_key' ) : null,
		'outbox'         => cawp_uninstall_table( $wpdb->prefix . 'cawp_outbox' ),
		'outbox_version' => get_option( 'cawp_outbox_version', null ),
		'ref'            => get_option( 'cawp_ref_secret', null ),
		'hpos'           => class_exists( OrderUtil::class ) ? OrderUtil::custom_orders_table_usage_is_enabled() : null,
		'sync'           => class_exists( DataSynchronizer::class ) ? get_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION ) : null,
	);
}

/**
 * Seeds every kind of plugin data on the current site, plus data of WordPress and other code that must stay.
 *
 * @param array<string, mixed> $args `remove` (true, false or null for the default), `site_key`.
 * @return array<string, mixed>
 */
function cawp_uninstall_seed( array $args ): array {
	global $wpdb;
	$plugin   = Plugin::instance();
	$options  = $plugin->options();
	$now      = time();
	$settings = array(
		'engine_url' => 'https://engine.example.com',
		'site_key'   => (string) ( $args['site_key'] ?? CAWP_UNINSTALL_SITEKEY ),
	);
	if ( array_key_exists( 'remove', $args ) && null !== $args['remove'] ) {
		$settings['remove_data'] = (bool) $args['remove'];
	}
	// Written raw: without `remove_data` the stored array has no such key, as on a site whose settings predate it.
	update_option( 'cawp_settings', $settings, true );
	list( $contract ) = Contract::parse( '{"v":1,"pluginId":"cookieless-analytics","collectPath":"/_/e","scriptPath":"/_/e.js","namespace":"__ec","proxy":true}' );
	$options->save_contract( $contract, $now );
	$errors = array(
		'api_key'      => $options->set_api_key( 'ab12cd34.' . str_repeat( 'Zz_-9', 8 ) . 'abc' ),
		'proxy_secret' => $options->set_proxy_secret( 'Qk' . str_repeat( 'x9_-', 10 ) . 'z' ),
	);
	$options->save_proxy_check( Contract::PROXY_CHECK_OK, $settings['site_key'], $now );
	$options->ref_secret();
	set_transient( ConnectionCheck::TRANSIENT, array( 'steps' => array() ), ConnectionCheck::TRANSIENT_TTL );
	set_transient( TransientStore::PREFIX . str_repeat( 'ab', 16 ), array( 'sid' => 'abcdefghij0123456789' ), 3600 );
	$lock = $plugin->lock()->acquire( 'flush', 600 );
	( new QueueState( new WpOptionStore() ) )->pause( 'unknown_site', $now );
	// WP-Cron fallback events, as the queue schedules them while Action Scheduler is not loaded.
	$cron = new ActionScheduler( false );
	$cron->flush_at( $now + 3600, true );
	$cron->ensure_cleanup( $now );

	// Data of WordPress and other code that must survive.
	update_option( 'cawpother', 'keep', false );
	set_transient( 'cawpother', 'keep', 3600 );

	$woo = array();
	if ( defined( 'WC_VERSION' ) ) {
		$table = Schema::table( $wpdb->prefix );
		$woo['outbox_before_seed'] = cawp_uninstall_table( $table );
		$wpdb->insert(
			$table,
			array(
				'order_id' => 1,
				'op'       => 'sale',
				'state'    => 'held',
				'created'  => $now,
				'updated'  => $now,
			)
		);
		$queue = new ActionScheduler( true );
		$queue->flush_at( $now + 3600, true );
		$queue->ensure_cleanup( $now );
		$past = as_schedule_single_action( $now + 7200, Scheduler::FLUSH, array( 'past' ), Scheduler::GROUP );
		ActionScheduler_Store::instance()->mark_complete( $past );
		as_schedule_single_action( $now + 3600, 'example_other_hook', array(), 'example' );
		$ids = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$order = wc_create_order();
			$order->set_total( '12.50' );
			$order->update_meta_data(
				'_cawp_reported',
				array(
					'name' => 'purchase',
					'ref'  => 'x.0123456789',
				)
			);
			$order->update_meta_data( '_cawp_objected', '1' );
			$order->update_meta_data( '_other_meta', 'keep' );
			$order->save();
			$ids[] = $order->get_id();
		}
		$woo['orders'] = $ids;
	}
	return array(
		'errors' => $errors,
		'lock'   => null !== $lock,
		'woo'    => $woo,
		'boot'   => cawp_uninstall_boot_facts(),
	);
}

/**
 * Order storage of the current site: `posts`, `hpos` or `hpos-sync`.
 *
 * @param string $mode Mode.
 * @return array<string, mixed>
 */
function cawp_uninstall_storage( string $mode ): array {
	$sync = wc_get_container()->get( DataSynchronizer::class );
	if ( ! $sync->check_orders_table_exists() ) {
		$sync->create_database_tables();
	}
	update_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, 'hpos-sync' === $mode ? 'yes' : 'no' );
	update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'posts' === $mode ? 'no' : 'yes' );
	return array( 'mode' => $mode );
}

$cawp_args   = (array) ( $cawp_step['args'] ?? array() );
$cawp_errors = array();
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- collects notices of plugin files.
	static function ( int $no, string $text, string $file = '', int $line = 0 ) use ( &$cawp_errors ): bool {
		if ( str_contains( $file, '/plugins/cookieless-analytics-for-woocommerce/' ) ) {
			$cawp_errors[] = "{$no} {$text} {$file}:{$line}";
		}
		return false;
	}
);
try {
	switch ( $cawp_step['name'] ) {
		case 'sites':
			$cawp_network = get_network();
			$cawp_sites   = array( 1 => get_site( 1 )->path );
			foreach ( array( 2, 3 ) as $cawp_n ) {
				$cawp_id = wp_insert_site(
					array(
						'domain'  => $cawp_network->domain,
						'path'    => $cawp_network->path . 'site' . $cawp_n . '/',
						'title'   => 'Site ' . $cawp_n,
						'user_id' => 1,
					)
				);
				$cawp_sites[ is_wp_error( $cawp_id ) ? 0 : $cawp_id ] = $cawp_network->path . 'site' . $cawp_n . '/';
			}
			file_put_contents(
				'/cawp-out/sites.json',
				(string) wp_json_encode(
					array(
						'domain' => $cawp_network->domain,
						'sites'  => $cawp_sites,
					)
				)
			);
			$cawp_result = array(
				'domain' => $cawp_network->domain,
				'sites'  => $cawp_sites,
			);
			break;
		case 'activate':
			$cawp_done   = activate_plugin( (string) $cawp_args['file'], '', true === ( $cawp_args['network'] ?? false ) );
			$cawp_result = array(
				'error' => is_wp_error( $cawp_done ) ? $cawp_done->get_error_message() : '',
				'ref'   => get_option( 'cawp_ref_secret', null ),
			);
			break;
		case 'deactivate':
			deactivate_plugins( CAWP_UNINSTALL_FILE, false, true === ( $cawp_args['network'] ?? false ) );
			$cawp_result = array( 'active' => is_plugin_active( CAWP_UNINSTALL_FILE ) );
			break;
		case 'storage':
			$cawp_result = cawp_uninstall_storage( (string) $cawp_args['mode'] );
			break;
		case 'boot':
			$cawp_result = cawp_uninstall_boot_facts();
			break;
		case 'seed':
			$cawp_result = cawp_uninstall_seed( $cawp_args );
			break;
		case 'uninstall':
			$cawp_result = array(
				'plugin_loaded_before' => class_exists( Plugin::class, false ),
				'active_before'        => is_plugin_active( CAWP_UNINSTALL_FILE ),
			);
			uninstall_plugin( CAWP_UNINSTALL_FILE );
			$cawp_result['blog_after'] = get_current_blog_id();
			break;
		case 'snapshot':
			$cawp_result = array();
			foreach ( is_multisite() ? get_sites( array( 'fields' => 'ids' ) ) : array( 1 ) as $cawp_id ) {
				if ( is_multisite() ) {
					switch_to_blog( (int) $cawp_id );
				}
				$cawp_result[ (string) $cawp_id ] = cawp_uninstall_snapshot();
				if ( is_multisite() ) {
					restore_current_blog();
				}
			}
			break;
		default:
			$cawp_result = array( 'error' => 'unknown step ' . $cawp_step['name'] );
	}
} catch ( Throwable $cawp_e ) {
	$cawp_result = array( 'exception' => get_class( $cawp_e ) . ': ' . $cawp_e->getMessage() . ' at ' . $cawp_e->getFile() . ':' . $cawp_e->getLine() );
}
restore_error_handler();
$cawp_last = error_get_last();
if ( is_array( $cawp_last ) && str_contains( (string) $cawp_last['file'], '/plugins/cookieless-analytics-for-woocommerce/' ) ) {
	$cawp_errors[] = 'last: ' . $cawp_last['message'] . ' ' . $cawp_last['file'] . ':' . $cawp_last['line'];
}
cawp_uninstall_record(
	(string) $cawp_step['label'],
	array(
		'result'  => $cawp_result,
		'notices' => $cawp_errors,
		'php'     => PHP_VERSION,
		'wp'      => get_bloginfo( 'version' ),
	)
);
