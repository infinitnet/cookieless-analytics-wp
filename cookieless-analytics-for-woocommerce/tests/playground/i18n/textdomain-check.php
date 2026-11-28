<?php
/**
 * Which translations reach the plugin's strings, run by scripts/playground-i18n.mjs in a blueprint runPHP step
 * after wp-load.php. The locale is set to de_DE through a pre-initialized `locale` filter. Writes the facts to
 * `/cawp-out/<label>.json`.
 *
 * Test only, never part of the plugin ZIP.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

global $cawp_i18n;

require_once ABSPATH . 'wp-admin/includes/plugin.php';

$cawp_i18n_result = array(
	'label'      => $cawp_i18n['label'],
	'locale'     => determine_locale(),
	'translated' => __( 'Stop counting my visits', 'cookieless-analytics-for-woocommerce' ),
	'block'      => '',
	'loaded'     => is_textdomain_loaded( 'cookieless-analytics-for-woocommerce' ),
	'network'    => is_multisite() && is_plugin_active_for_network( 'cookieless-analytics-for-woocommerce/cookieless-analytics-for-woocommerce.php' ),
	'wp'         => get_bloginfo( 'version' ),
	'php'        => PHP_VERSION,
);
$cawp_i18n_type = WP_Block_Type_Registry::get_instance()->get_registered( 'cawp/opt-out' );
if ( null !== $cawp_i18n_type ) {
	$cawp_i18n_result['block'] = (string) $cawp_i18n_type->title;
}
file_put_contents( '/cawp-out/' . $cawp_i18n['label'] . '.json', (string) wp_json_encode( $cawp_i18n_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test output.
