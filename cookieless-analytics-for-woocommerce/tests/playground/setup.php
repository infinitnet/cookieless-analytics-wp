<?php
/**
 * One time site setup of a Playground test server, run by tools/run-tests.mjs through `--run` after activation.
 * Writes /cawp-out/setup.json with the versions read back from the runtime.
 *
 * Synthetic data only: example.com addresses, fixed test passwords on a throwaway local site.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

require_once ABSPATH . 'wp-admin/includes/user.php';

update_option( 'permalink_structure', '/%postname%/' );
flush_rewrite_rules( false );
update_option( 'blogname', 'Example Shop' );
update_option( 'admin_email', 'admin@example.com' );
// No "confirm the administration email" screen after a test login.
update_option( 'admin_email_lifespan', time() + 10 * YEAR_IN_SECONDS );

$cawp_users = array();
foreach (
	array(
		'cawp_subscriber' => 'subscriber',
		'cawp_editor'     => 'editor',
	) as $cawp_login => $cawp_role
) {
	$cawp_user = get_user_by( 'login', $cawp_login );
	$cawp_id   = $cawp_user ? $cawp_user->ID : wp_insert_user(
		array(
			'user_login' => $cawp_login,
			'user_pass'  => 'cawp-test-password',
			'user_email' => $cawp_login . '@example.com',
			'role'       => $cawp_role,
		)
	);
	$cawp_users[ $cawp_login ] = is_wp_error( $cawp_id ) ? $cawp_id->get_error_message() : $cawp_id;
}

require_once WP_PLUGIN_DIR . '/cookieless-analytics-for-woocommerce/tests/playground/lib/fixtures.php';
$cawp_pages = cawp_test_pages();
// Store fixtures (milestone 8): products, coupons, tax, shipping, offline gateways, classic and block pages.
$cawp_store = class_exists( 'WooCommerce' ) ? cawp_test_store_setup() : array();

file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test output.
	'/cawp-out/setup.json',
	(string) wp_json_encode(
		array(
			'versions' => cawp_test_versions(),
			'themes'   => array_keys( wp_get_themes() ),
			'users'    => $cawp_users,
			'pages'    => $cawp_pages,
			'active'   => get_option( 'active_plugins' ),
			'store'    => $cawp_store,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	)
);
