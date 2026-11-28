<?php
/**
 * Feature probe and fixtures of the Playground suites. Loaded by the test harness must-use plugin only.
 *
 * Fixtures go through the plugin's own core API (Options, Http, Contract), so a fixture that configures the
 * plugin also proves that the core reaches the mock engine over real HTTP.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;

require_once __DIR__ . '/store.php';

const CAWP_TEST_NS            = 'Infinitnet\\CookielessAnalyticsWP\\';
const CAWP_TEST_MOCK          = 'http://127.0.0.1:8787';
const CAWP_TEST_SITE_KEY      = 'abcdefghij0123456789';
const CAWP_TEST_PROXY_SECRET  = 'Pr0xySecretForTestsOnly_abcdefghijklmnopqrs';
const CAWP_TEST_API_KEY       = 'testkey1.ApiKeySecretForTestsOnly_abcdefghijklmnopqr';
const CAWP_TEST_SHORTCODE     = 'cookieless_analytics_optout';
const CAWP_TEST_BLOCK_JSON    = 'assets/blocks/opt-out/block.json';
const CAWP_TEST_PENDING_LANEA = 'needs lane A (milestone 3: src/Frontend/, assets/blocks/), not merged yet';
const CAWP_TEST_PENDING_LANEB = 'needs lane B (milestone 4: src/Admin/, assets/admin/), not merged yet';

/**
 * The engine mock origin: the runner may move it to another port.
 *
 * @return string
 */
function cawp_test_mock(): string {
	$file = '/cawp-run/mock-url';
	$url  = is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test file.
	return '' !== $url ? $url : CAWP_TEST_MOCK;
}

/**
 * Changes the mock engine's configuration (merged).
 *
 * @param array<string, mixed> $config Partial configuration.
 * @return bool Whether the mock accepted it.
 */
function cawp_test_mock_config( array $config ): bool {
	$r = wp_remote_post(
		cawp_test_mock() . '/__mock/config',
		array(
			'body'    => (string) wp_json_encode( $config ),
			'timeout' => 10,
		)
	);
	return ! is_wp_error( $r ) && 200 === wp_remote_retrieve_response_code( $r );
}

/**
 * Requests the mock engine recorded, optionally for one path.
 *
 * @param string $path Path filter.
 * @return list<array<string, mixed>>
 */
function cawp_test_mock_log( string $path = '' ): array {
	$r = wp_remote_get( cawp_test_mock() . '/__mock/log' . ( '' !== $path ? '?path=' . rawurlencode( $path ) : '' ), array( 'timeout' => 10 ) );
	if ( is_wp_error( $r ) ) {
		return array();
	}
	$data = json_decode( wp_remote_retrieve_body( $r ), true );
	return is_array( $data ) ? $data : array();
}

/**
 * Name of the opt-out block from its block.json, or an empty string while the file does not exist.
 *
 * @return string
 */
function cawp_test_block_name(): string {
	$file = WP_PLUGIN_DIR . '/cookieless-analytics-for-woocommerce/' . CAWP_TEST_BLOCK_JSON;
	if ( ! is_readable( $file ) ) {
		return '';
	}
	$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
	return is_array( $data ) && is_string( $data['name'] ?? null ) ? $data['name'] : '';
}

/**
 * Which parts of the plugin exist in this build. Suites mark checks as pending while their part is missing.
 *
 * @return array<string, mixed>
 */
function cawp_test_features(): array {
	$block = cawp_test_block_name();
	$reg   = get_registered_settings();
	return array(
		'core'               => class_exists( CAWP_TEST_NS . 'Plugin' ),
		'frontend'           => class_exists( CAWP_TEST_NS . 'Frontend\\Boot' ),
		'script_tag'         => class_exists( CAWP_TEST_NS . 'Frontend\\ScriptTag' ),
		'admin'              => class_exists( CAWP_TEST_NS . 'Admin\\Boot' ),
		'woo_module'         => class_exists( CAWP_TEST_NS . 'Woo\\Module' ),
		'shortcode'          => shortcode_exists( CAWP_TEST_SHORTCODE ),
		'block_name'         => $block,
		'block_registered'   => '' !== $block && WP_Block_Type_Registry::get_instance()->is_registered( $block ),
		'setting_registered' => isset( $reg['cawp_settings'] ),
		'environment'        => wp_get_environment_type(),
		'allow_local'        => class_exists( CAWP_TEST_NS . 'Plugin' ) && Plugin::allow_local(),
	) + cawp_test_store_features();
}

/**
 * Which store parts (milestones 6 and 7) exist and are hooked in this request.
 *
 * @return array<string, mixed>
 */
function cawp_test_store_features(): array {
	global $wpdb, $wp_filter;
	$hooked = static function ( string $hook ): bool {
		return function_exists( 'cawp_test_plugin_callbacks' ) && cawp_test_plugin_callbacks( $hook ) > 0;
	};
	$send_test = '';
	foreach ( array_keys( (array) $wp_filter ) as $hook ) {
		if ( is_string( $hook ) && 1 === preg_match( '/^(admin_post|wp_ajax)_cawp_.*send_test/', $hook ) ) {
			$send_test = $hook;
			break;
		}
	}
	$wc = class_exists( 'WooCommerce', false );
	return array(
		'woocommerce'      => $wc,
		'woo_loaded'       => $wc && class_exists( CAWP_TEST_NS . 'Plugin' ) && null !== Plugin::instance()->module( CAWP_TEST_NS . 'Woo\\Module' ) && array() !== Plugin::instance()->module( CAWP_TEST_NS . 'Woo\\Module' )->loaded(),
		'woo_page'         => class_exists( CAWP_TEST_NS . 'Woo\\Page\\Boot' ),
		'cart_diff'        => class_exists( CAWP_TEST_NS . 'Woo\\Page\\CartDiff' ),
		'sync_endpoint'    => $hooked( 'wc_ajax_cawp_sync' ),
		'page_events'      => class_exists( CAWP_TEST_NS . 'Woo\\Page\\PageEvents' ),
		'woo_orders'       => class_exists( CAWP_TEST_NS . 'Woo\\Orders\\Boot' ),
		'reconciler'       => class_exists( CAWP_TEST_NS . 'Woo\\Orders\\Reconciler' ),
		'subscriptions'    => class_exists( CAWP_TEST_NS . 'Woo\\Orders\\Subscriptions' ),
		'agent_client'     => class_exists( CAWP_TEST_NS . 'Engine\\AgentClient' ),
		'outbox_class'     => class_exists( CAWP_TEST_NS . 'Woo\\Queue\\Outbox' ),
		'outbox_table'     => function_exists( 'cawp_test_table_exists' ) && cawp_test_table_exists( $wpdb->prefix . 'cawp_outbox' ),
		'flush_hook'       => $hooked( 'cawp_flush' ),
		'refund_hook'      => $hooked( 'woocommerce_order_refunded' ),
		'send_test'        => $send_test,
		'clock_offset'     => (int) get_option( 'cawp_test_clock_offset', 0 ),
		'mutations'        => array_values( (array) get_option( 'cawp_test_mutation', array() ) ),
	);
}

/**
 * Versions read back from the runtime.
 *
 * @return array<string, string|null>
 */
function cawp_test_versions(): array {
	return array(
		'php'   => PHP_VERSION,
		'wp'    => (string) get_bloginfo( 'version' ),
		'wc'    => defined( 'WC_VERSION' ) ? WC_VERSION : null,
		'theme' => get_stylesheet(),
		'block' => wp_is_block_theme() ? 'yes' : 'no',
	);
}

/**
 * Removes every plugin option, so a fixture starts from an unconfigured plugin.
 */
function cawp_test_reset_options(): void {
	foreach ( array( 'cawp_settings', 'cawp_contract', 'cawp_proxy_check', 'cawp_api_key', 'cawp_proxy_secret' ) as $name ) {
		delete_option( $name );
	}
}

/**
 * Configures the plugin through its core API and the mock engine.
 *
 * Arguments (all optional): `settings` (merged over engine_url and site_key of the mock), `discover` (default
 * true: read discovery from the engine and store it), `proxy_secret`, `proxy_check` (run the proxy check and
 * store its result), `api_key`.
 *
 * @param array<string, mixed> $args Arguments.
 * @return array<string, mixed>
 */
function cawp_test_configure( array $args ): array {
	cawp_test_reset_options();
	$plugin   = Plugin::instance();
	$options  = $plugin->options();
	$engine   = cawp_test_mock();
	$settings = array_merge(
		array(
			'engine_url' => $engine,
			'site_key'   => CAWP_TEST_SITE_KEY,
		),
		is_array( $args['settings'] ?? null ) ? $args['settings'] : array()
	);
	$out      = array( 'errors' => $options->update( $settings ) );
	$origin   = (string) $options->get( 'engine_url' );

	if ( false !== ( $args['discover'] ?? true ) ) {
		$response                  = $plugin->http()->get( $origin, Contract::DISCOVERY_PATH );
		list( $contract, $error )  = Contract::parse( $response->body );
		$out['discovery_status']   = $response->status;
		$out['discovery_error']    = '' !== $response->error ? $response->error : $error;
		$out['contract']           = null === $contract ? null : $contract->to_array();
		if ( null !== $contract ) {
			$options->save_contract( $contract, time() );
		}
	}
	if ( is_string( $args['proxy_secret'] ?? null ) ) {
		$out['proxy_secret_error'] = $options->set_proxy_secret( $args['proxy_secret'] );
	}
	if ( true === ( $args['proxy_check'] ?? false ) ) {
		$key                 = (string) $options->get( 'site_key' );
		$response            = $plugin->http()->get( $origin, Contract::proxy_check_path( $key ), array( Contract::HEADER_PROXY_KEY => $options->proxy_secret() ) );
		$out['proxy_check']  = Contract::proxy_check_result( $response->status, $response->body );
		$out['proxy_status'] = $response->status;
		$options->save_proxy_check( $out['proxy_check'], $key, time() );
	}
	if ( is_string( $args['api_key'] ?? null ) ) {
		$out['api_key_error'] = $options->set_api_key( $args['api_key'] );
	}
	$out['configured']           = $options->is_configured();
	$out['effective_tag_source'] = $options->effective_tag_source();
	$out['settings']             = $options->all();
	return $out;
}

/**
 * Pages the suites visit, created once by slug. The block page exists only when the block's name is known.
 *
 * @return array<string, string> Slug to URL.
 */
function cawp_test_pages(): array {
	$pages = array(
		'optout-shortcode'        => '<!-- wp:shortcode -->[' . CAWP_TEST_SHORTCODE . ']<!-- /wp:shortcode -->',
		'optout-shortcode-custom' => '<!-- wp:shortcode -->[' . CAWP_TEST_SHORTCODE . ' label="Pause counting" label_out="Resume counting" class="cawp-test-extra"]<!-- /wp:shortcode -->',
		'plain-page'              => '<!-- wp:paragraph --><p>Plain page for the tag checks.</p><!-- /wp:paragraph -->',
	);
	$block = cawp_test_block_name();
	if ( '' !== $block ) {
		$pages['optout-block'] = '<!-- wp:' . $block . ' /-->';
	}
	$out = array();
	foreach ( $pages as $slug => $content ) {
		$page = get_page_by_path( $slug );
		$id   = $page ? $page->ID : wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => $slug,
				'post_title'   => ucfirst( str_replace( '-', ' ', $slug ) ),
				'post_content' => $content,
			)
		);
		if ( $page && $page->post_content !== $content ) {
			wp_update_post(
				array(
					'ID'           => $page->ID,
					'post_content' => $content,
				)
			);
		}
		$out[ $slug ] = (string) get_permalink( (int) $id );
	}
	return $out;
}
