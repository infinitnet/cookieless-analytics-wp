<?php
/**
 * Activation smoke check, run inside Playground by scripts/playground.mjs --smoke.
 * Writes /cawp-out/smoke.json; `ok` is true only when every check passed.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

require_once ABSPATH . 'wp-admin/includes/plugin.php';

$cawp_file   = 'cookieless-analytics-for-woocommerce/cookieless-analytics-for-woocommerce.php';
$cawp_checks = array();

$cawp_checks['plugin_active']      = is_plugin_active( $cawp_file );
$cawp_checks['version_constant']   = defined( 'Infinitnet\\CookielessAnalyticsWP\\VERSION' );
$cawp_checks['requirements_met']   = function_exists( 'Infinitnet\\CookielessAnalyticsWP\\requirement_problem' ) && '' === \Infinitnet\CookielessAnalyticsWP\requirement_problem();
$cawp_checks['autoloader_loads']   = class_exists( 'Infinitnet\\CookielessAnalyticsWP\\Plugin' );

$cawp_hpos = null;
$cawp_wc   = defined( 'WC_VERSION' ) ? WC_VERSION : null;
if ( null !== $cawp_wc ) {
	$cawp_features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
	foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $cawp_feature ) {
		$cawp_list = $cawp_features->get_compatible_plugins_for_feature( $cawp_feature, true );
		$cawp_checks[ 'compatible_' . $cawp_feature ] = in_array( $cawp_file, (array) ( $cawp_list['compatible'] ?? array() ), true );
	}
	$cawp_hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

// Core services on a real WordPress: options, secrets under the site's salts, the lock on the real database,
// the HTTP wrapper through the WordPress HTTP API, discovery parsing and the WooCommerce gate.
$cawp_notices = array();
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- collects notices of the plugin during the checks.
	static function ( int $no, string $text, string $file = '', int $line = 0 ) use ( &$cawp_notices ): bool {
		if ( str_contains( $file, 'cookieless-analytics-for-woocommerce' ) ) {
			$cawp_notices[] = "{$no} {$text} {$file}:{$line}";
		}
		return false;
	}
);
$cawp_plugin  = \Infinitnet\CookielessAnalyticsWP\Plugin::instance();
$cawp_options = $cawp_plugin->options();
$cawp_checks['core_remove_data_default_on'] = true === $cawp_options->remove_data_on_uninstall();
$cawp_checks['core_ref_secret_on_activation'] = 1 === preg_match( '/^[0-9a-f]{64}$/D', (string) get_option( 'cawp_ref_secret' ) );
$cawp_checks['core_crypto_available']       = \Infinitnet\CookielessAnalyticsWP\Support\Crypto::available();

$cawp_secret = 'ab12cd34.' . str_repeat( 'Zz_-9', 8 ) . 'abc';
$cawp_checks['core_api_key_stored'] = '' === $cawp_options->set_api_key( $cawp_secret );
$cawp_fresh                         = new \Infinitnet\CookielessAnalyticsWP\Support\Options( new \Infinitnet\CookielessAnalyticsWP\Support\WpOptionStore(), \Infinitnet\CookielessAnalyticsWP\Support\Crypto::from_salts() );
$cawp_checks['core_api_key_round_trip']   = $cawp_secret === $cawp_fresh->api_key() && ! str_contains( (string) get_option( 'cawp_api_key' ), 'Zz_-9' );
$cawp_options->clear_api_key();
$cawp_checks['core_api_key_cleared'] = false === get_option( 'cawp_api_key' );

$cawp_lock  = $cawp_plugin->lock();
$cawp_token = $cawp_lock->acquire( 'smoke', 60 );
$cawp_checks['core_lock_single_flight'] = null !== $cawp_token && null === $cawp_lock->acquire( 'smoke', 60 ) && $cawp_lock->is_held( 'smoke' );
$cawp_checks['core_lock_release']       = null !== $cawp_token && $cawp_lock->release( 'smoke', $cawp_token ) && ! $cawp_lock->is_held( 'smoke' );
$cawp_again                             = $cawp_lock->acquire( 'smoke', 60 );
$cawp_checks['core_lock_reacquire']     = null !== $cawp_again && $cawp_lock->release( 'smoke', $cawp_again );

$cawp_http_seen = array();
add_filter(
	'pre_http_request',
	static function ( $pre, array $args, string $url ) use ( &$cawp_http_seen ) {
		$cawp_http_seen = array(
			'url'  => $url,
			'args' => $args,
		);
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => '{"v":1,"pluginId":"cookieless-analytics","collectPath":"/_/e","scriptPath":"/_/e.js","namespace":"__ec","proxy":true}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
$cawp_response               = $cawp_plugin->http()->get( 'https://engine.example.com', \Infinitnet\CookielessAnalyticsWP\Engine\Contract::DISCOVERY_PATH );
$cawp_checks['core_http']    = $cawp_response->ok() && 'https://engine.example.com/_emdash/api/plugins/cookieless-analytics/contract' === ( $cawp_http_seen['url'] ?? '' )
	&& 0 === ( $cawp_http_seen['args']['redirection'] ?? null ) && true === ( $cawp_http_seen['args']['sslverify'] ?? null )
	&& str_starts_with( (string) ( $cawp_http_seen['args']['user-agent'] ?? '' ), 'CookielessAnalyticsWP/' );
list( $cawp_contract )       = \Infinitnet\CookielessAnalyticsWP\Engine\Contract::parse( $cawp_response->body );
$cawp_checks['core_contract'] = null !== $cawp_contract && $cawp_contract->supports_proxy() && '__ecq' === $cawp_contract->names()->queue;

$cawp_woo                       = $cawp_plugin->module( \Infinitnet\CookielessAnalyticsWP\Woo\Module::class );
$cawp_checks['core_woo_gate']   = $cawp_woo instanceof \Infinitnet\CookielessAnalyticsWP\Woo\Module
	&& ( null === $cawp_wc ? 'missing' : 'active' ) === $cawp_woo->status();
$cawp_checks['core_order_policy'] = $cawp_plugin->order_policy()->counts_status( 'wc-processing' ) && ! $cawp_plugin->order_policy()->counts_status( 'pending' );

// Scheduled jobs: activation schedules the daily queue cleanup (with WooCommerce), deactivation removes every job.
if ( null !== $cawp_wc && function_exists( 'as_next_scheduled_action' ) ) {
	$cawp_group = \Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler::GROUP;
	$cawp_checks['jobs_cleanup_on_activation'] = is_int( as_next_scheduled_action( 'cawp_cleanup', array(), $cawp_group ) );
	wp_schedule_event( time() + 3600, 'daily', 'cawp_proxy_daily_check' );
	deactivate_plugins( $cawp_file );
	$cawp_checks['jobs_removed_on_deactivation'] = false === as_next_scheduled_action( 'cawp_cleanup', array(), $cawp_group )
		&& false === as_next_scheduled_action( 'cawp_flush', array(), $cawp_group )
		&& false === wp_next_scheduled( 'cawp_proxy_daily_check' );
	$cawp_checks['jobs_reactivated'] = null === activate_plugin( $cawp_file ) && is_int( as_next_scheduled_action( 'cawp_cleanup', array(), $cawp_group ) );
}
restore_error_handler();
$cawp_checks['core_no_plugin_notice'] = array() === $cawp_notices;

$cawp_last = error_get_last();
$cawp_checks['no_plugin_php_error'] = ! ( is_array( $cawp_last ) && str_contains( (string) $cawp_last['file'], 'cookieless-analytics-for-woocommerce' ) );

file_put_contents(
	'/cawp-out/smoke.json',
	(string) wp_json_encode(
		array(
			'ok'       => ! in_array( false, $cawp_checks, true ),
			'php'      => PHP_VERSION,
			'wp'       => get_bloginfo( 'version' ),
			'wc'       => $cawp_wc,
			'hpos'     => $cawp_hpos,
			'memory'   => ini_get( 'memory_limit' ),
			'peak_php' => memory_get_peak_usage( true ),
			'checks'   => $cawp_checks,
			'last_err' => $cawp_last,
			'notices'  => $cawp_notices,
		)
	)
);
