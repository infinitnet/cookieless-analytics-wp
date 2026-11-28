<?php
/**
 * Suite: settings registration, sanitizing and secret exposure (plan 4.2, 4.8). Written against the plan;
 * pending until lane B registers the setting. The page itself, the buttons and the capability checks are covered
 * by the browser suite tests-e2e/admin.e2e.mjs.
 *
 * @package CookielessAnalyticsWP
 * @var Cawp_Test_Checks $t
 */

declare( strict_types=1 );

$cawp_features = cawp_test_features();
$cawp_names    = array(
	'setting cawp_settings registered with a sanitize callback',
	'sanitizing keeps a valid origin and normalizes it',
	'sanitizing refuses an origin with user info',
	'sanitizing refuses an origin with a path',
	'sanitizing refuses a non https public origin',
	'sanitizing refuses a malformed site key',
	'sanitizing refuses an unknown tag source',
	'secrets are not registered for REST',
	'REST settings answer holds no secret',
);

if ( ! $cawp_features['setting_registered'] ) {
	foreach ( $cawp_names as $cawp_name ) {
		$t->pending( $cawp_name, CAWP_TEST_PENDING_LANEB . ' (register_setting for cawp_settings missing)' );
	}
	return;
}

$cawp_reg = get_registered_settings();
$t->ok( $cawp_names[0], is_callable( $cawp_reg['cawp_settings']['sanitize_callback'] ?? null ) || false !== has_filter( 'sanitize_option_cawp_settings' ) );

cawp_test_mock_config(
	array(
		'proxy'     => true,
		'namespace' => '__ec',
	)
);
cawp_test_configure(
	array(
		'api_key'      => CAWP_TEST_API_KEY,
		'proxy_secret' => CAWP_TEST_PROXY_SECRET,
	)
);
$cawp_previous = (string) get_option( 'cawp_settings' )['engine_url'];

/**
 * Runs the registered sanitizing on a settings array merged over the stored one.
 *
 * @param array<string, mixed> $input Changed fields.
 * @return array<string, mixed>
 */
$cawp_sanitize = static function ( array $input ): array {
	$out = sanitize_option( 'cawp_settings', array_merge( (array) get_option( 'cawp_settings' ), $input ) );
	return is_array( $out ) ? $out : array();
};
$cawp_kept     = static fn( array $out ) => in_array( $out['engine_url'] ?? null, array( $cawp_previous, '' ), true );

$cawp_out = $cawp_sanitize( array( 'engine_url' => 'https://Engine.Example.com/' ) );
$t->same( $cawp_names[1], 'https://engine.example.com', $cawp_out['engine_url'] ?? null );
$t->ok( $cawp_names[2], $cawp_kept( $cawp_sanitize( array( 'engine_url' => 'https://user:pw@engine.example.com' ) ) ) );
$t->ok( $cawp_names[3], $cawp_kept( $cawp_sanitize( array( 'engine_url' => 'https://engine.example.com/path' ) ) ) );
$t->ok( $cawp_names[4], $cawp_kept( $cawp_sanitize( array( 'engine_url' => 'http://engine.example.com' ) ) ) );
$cawp_out = $cawp_sanitize( array( 'site_key' => 'NOT-A-KEY' ) );
$t->ok( $cawp_names[5], in_array( $cawp_out['site_key'] ?? null, array( CAWP_TEST_SITE_KEY, '' ), true ), $cawp_out['site_key'] ?? null );
$cawp_out = $cawp_sanitize( array( 'tag_source' => 'elsewhere' ) );
$t->ok( $cawp_names[6], in_array( $cawp_out['tag_source'] ?? null, array( 'direct', 'edge', 'proxy' ), true ), $cawp_out['tag_source'] ?? null );

$t->ok( $cawp_names[7], empty( $cawp_reg['cawp_api_key']['show_in_rest'] ) && empty( $cawp_reg['cawp_proxy_secret']['show_in_rest'] ) );

$cawp_admin = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) ( $cawp_admin[0] ?? 1 ) );
$cawp_rest = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/settings' ) );
$cawp_body = (string) wp_json_encode( $cawp_rest->get_data() );
wp_set_current_user( 0 );
$t->ok( $cawp_names[8], ! str_contains( $cawp_body, substr( CAWP_TEST_API_KEY, 9 ) ) && ! str_contains( $cawp_body, CAWP_TEST_PROXY_SECRET ), substr( $cawp_body, 0, 300 ) );

cawp_test_reset_options();
