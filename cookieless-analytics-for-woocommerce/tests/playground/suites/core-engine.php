<?php
/**
 * Suite: the core reaches the mock engine over real HTTP (wp_remote_get / wp_remote_post through the plugin's
 * Http wrapper): discovery with and without the proxy capability, the proxy check, the effective tag source,
 * secrets at rest, and one keyed call. Runs on the merged core (milestone 2); needs no lane code.
 *
 * @package CookielessAnalyticsWP
 * @var Cawp_Test_Checks $t
 */

declare( strict_types=1 );

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;

$cawp_plugin = Plugin::instance();
$t->same( 'environment type is local (mock engine on 127.0.0.1 allowed)', 'local', wp_get_environment_type() );
$t->ok( 'Plugin::allow_local() is true in the test site', Plugin::allow_local() );

// Discovery with the proxy capability.
cawp_test_mock_config( array( 'proxy' => true ) );
$cawp_out = cawp_test_configure( array() );
$t->same( 'settings saved without errors', array(), $cawp_out['errors'] );
$t->same( 'discovery answered 200', 200, $cawp_out['discovery_status'] );
$t->same( 'discovery parsed: namespace', '__ec', $cawp_out['contract']['namespace'] ?? null );
$t->same( 'discovery parsed: collect path', '/_/e', $cawp_out['contract']['collect_path'] ?? null );
$t->same( 'discovery parsed: script path', '/_/e.js', $cawp_out['contract']['script_path'] ?? null );
$t->same( 'discovery parsed: proxy capability', true, $cawp_out['contract']['proxy'] ?? null );
$t->ok( 'plugin counts as configured', true === $cawp_out['configured'] );
$t->same( 'tag source defaults to direct', 'direct', $cawp_out['effective_tag_source'] );

// Proxy check: the right secret.
$cawp_out = cawp_test_configure(
	array(
		'settings'     => array( 'tag_source' => 'proxy' ),
		'proxy_secret' => CAWP_TEST_PROXY_SECRET,
		'proxy_check'  => true,
	)
);
$t->same( 'proxy secret stored', '', $cawp_out['proxy_secret_error'] );
$t->same( 'proxy check answered 200 for the site secret', 200, $cawp_out['proxy_status'] );
$t->same( 'proxy check result ok', Contract::PROXY_CHECK_OK, $cawp_out['proxy_check'] );
$t->same( 'proxy tag source effective after a passed check', 'proxy', $cawp_out['effective_tag_source'] );

$cawp_log  = cawp_test_mock_log( Contract::PROXY_CHECK_PATH );
$cawp_last = end( $cawp_log );
$t->same( 'proxy check sent the secret in X-EC-Proxy-Key', CAWP_TEST_PROXY_SECRET, is_array( $cawp_last ) ? ( $cawp_last['headers']['x-ec-proxy-key'] ?? null ) : null );
$t->same( 'proxy check query holds only the site key', '?k=' . CAWP_TEST_SITE_KEY, is_array( $cawp_last ) ? ( $cawp_last['query'] ?? null ) : null );
$t->ok( 'proxy check user agent names the plugin', is_array( $cawp_last ) && str_starts_with( (string) ( $cawp_last['headers']['user-agent'] ?? '' ), 'CookielessAnalyticsWP/' ) );

$cawp_raw = (string) wp_json_encode( array( get_option( 'cawp_proxy_secret' ), get_option( 'cawp_settings' ), get_option( 'cawp_proxy_check' ) ) );
$t->not_contains( 'proxy secret is not stored in plain text', $cawp_raw, CAWP_TEST_PROXY_SECRET );
$t->same( 'proxy secret decrypts through the API', CAWP_TEST_PROXY_SECRET, $cawp_plugin->options()->proxy_secret() );

// Proxy check: a wrong secret.
$cawp_out = cawp_test_configure(
	array(
		'settings'     => array( 'tag_source' => 'proxy' ),
		'proxy_secret' => str_repeat( 'W', 43 ),
		'proxy_check'  => true,
	)
);
$t->same( 'proxy check answered 403 for a wrong secret', 403, $cawp_out['proxy_status'] );
$t->same( 'proxy check result denied', Contract::PROXY_CHECK_DENIED, $cawp_out['proxy_check'] );
$t->same( 'tag source falls back to direct after a failed check', 'direct', $cawp_out['effective_tag_source'] );

// Discovery without the proxy capability (engine 1.3.2 answer).
cawp_test_mock_config( array( 'proxy' => false ) );
$cawp_out = cawp_test_configure(
	array(
		'settings'     => array( 'tag_source' => 'proxy' ),
		'proxy_secret' => CAWP_TEST_PROXY_SECRET,
		'proxy_check'  => true,
	)
);
$t->same( 'discovery without proxy field parsed as no proxy', false, $cawp_out['contract']['proxy'] ?? null );
$t->same( 'tag source falls back to direct when discovery lacks proxy', 'direct', $cawp_out['effective_tag_source'] );
cawp_test_mock_config( array( 'proxy' => true ) );

// A custom namespace from discovery reaches the names service.
cawp_test_mock_config( array( 'namespace' => '__xy' ) );
cawp_test_configure( array() );
$cawp_names = ( new Plugin() )->names();
$t->same( 'custom namespace gives the attribute prefix', 'data-xy-', $cawp_names->attr_prefix );
$t->same( 'custom namespace gives the queue name', '__xyq', $cawp_names->queue );
cawp_test_mock_config( array( 'namespace' => '__ec' ) );

// Keyed endpoint through the Http wrapper, with the API key from encrypted storage.
$cawp_out = cawp_test_configure( array( 'api_key' => CAWP_TEST_API_KEY ) );
$t->same( 'API key stored', '', $cawp_out['api_key_error'] );
$t->not_contains( 'API key is not stored in plain text', (string) wp_json_encode( get_option( 'cawp_api_key' ) ), substr( CAWP_TEST_API_KEY, 9 ) );
$t->not_contains( 'settings array holds no API key', (string) wp_json_encode( get_option( 'cawp_settings' ) ), substr( CAWP_TEST_API_KEY, 9 ) );
$t->same( 'API key prefix only for display', 'testkey1', $cawp_plugin->options()->api_key_prefix() );

$cawp_origin = (string) $cawp_plugin->options()->get( 'engine_url' );
$cawp_resp   = $cawp_plugin->http()->post_json(
	$cawp_origin,
	Contract::AGENT_EVENTS_PATH,
	array(
		'site'   => 'shop',
		'events' => array( array( 'name' => 'cawp_harness_probe' ) ),
	),
	array( Contract::HEADER_API_KEY => $cawp_plugin->options()->api_key() )
);
$cawp_json = $cawp_resp->json();
$t->same( 'keyed call answered 200', 200, $cawp_resp->status );
$t->same( 'keyed call accepted the event', 1, $cawp_json['data']['accepted'] ?? null );

$cawp_resp = $cawp_plugin->http()->post_json( $cawp_origin, Contract::AGENT_EVENTS_PATH, array( 'events' => array( array( 'name' => 'x' ) ) ) );
$t->same( 'keyed call without a key answered 404', 404, $cawp_resp->status );

// 429 with Retry-After through the real HTTP layer.
wp_remote_post(
	cawp_test_mock() . '/__mock/faults',
	array(
		'body'    => (string) wp_json_encode(
			array(
				'route'     => 'events',
				'responses' => array(
					array(
						'status'  => 429,
						'headers' => array( 'retry-after' => '7' ),
						'body'    => array(
							'ok'    => false,
							'error' => 'rate_limited',
						),
					),
				),
			)
		),
		'timeout' => 10,
	)
);
$cawp_resp = $cawp_plugin->http()->post_json( $cawp_origin, Contract::AGENT_EVENTS_PATH, array( 'site' => 'shop', 'events' => array( array( 'name' => 'x' ) ) ), array( Contract::HEADER_API_KEY => $cawp_plugin->options()->api_key() ) );
$t->same( 'scripted 429 reaches the plugin', 429, $cawp_resp->status );
$t->same( 'Retry-After read as seconds', 7, $cawp_resp->retry_after( time() ) );

$cawp_log  = cawp_test_mock_log( Contract::AGENT_EVENTS_PATH );
$cawp_keys = array_map( static fn( array $e ): string => (string) ( $e['headers']['x-api-key'] ?? '' ), $cawp_log );
$t->ok( 'API key only sent in its header, never in a query string', array() === array_filter( $cawp_log, static fn( array $e ): bool => str_contains( (string) ( $e['query'] ?? '' ), 'testkey1' ) ) && in_array( CAWP_TEST_API_KEY, $cawp_keys, true ) );

cawp_test_reset_options();
