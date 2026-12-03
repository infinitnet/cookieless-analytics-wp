<?php
/**
 * Plugin Name:       Infinitnet Cookieless Analytics for WooCommerce
 * Plugin URI:        https://infinitnet.io/cookieless-analytics-wordpress-plugin/
 * Description:       Connects this site and its WooCommerce shop to a Cookieless Analytics install: prints the page script, offers the opt-out control and reports the store funnel and its revenue.
 * Version:           1.0.2
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Author:            Infinitnet
 * Author URI:        https://github.com/infinitnet
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       infinitnet-cookieless-analytics
 * Domain Path:       /languages
 * WC requires at least: 11.2
 * WC tested up to:   11.3
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION     = '1.0.2';
const MIN_PHP     = '8.1';
const MIN_WP      = '7.0';
const MIN_WC      = '11.2';
const PLUGIN_FILE = __FILE__;

/**
 * Names the first requirement the running site misses.
 *
 * @return string Empty when PHP and WordPress meet the minimums, otherwise `php` or `wp`.
 */
function requirement_problem(): string {
	if ( version_compare( PHP_VERSION, MIN_PHP, '<' ) ) {
		return 'php';
	}
	if ( version_compare( (string) get_bloginfo( 'version' ), MIN_WP, '<' ) ) {
		return 'wp';
	}
	return '';
}

if ( '' !== requirement_problem() ) {
	// Translated only when shown: translations must not load before `init`.
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			$message = 'php' === requirement_problem()
				/* translators: 1: required PHP version, 2: running PHP version. */
				? sprintf( __( 'Infinitnet Cookieless Analytics for WooCommerce needs PHP %1$s or newer; this site runs %2$s.', 'infinitnet-cookieless-analytics' ), MIN_PHP, PHP_VERSION )
				/* translators: 1: required WordPress version, 2: running WordPress version. */
				: sprintf( __( 'Infinitnet Cookieless Analytics for WooCommerce needs WordPress %1$s or newer; this site runs %2$s.', 'infinitnet-cookieless-analytics' ), MIN_WP, (string) get_bloginfo( 'version' ) );
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
		}
	);
	return;
}

// WooCommerce feature declarations: orders only go through the CRUD API, and the store code does not depend on the checkout type.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PLUGIN_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PLUGIN_FILE, true );
		}
	}
);

require_once __DIR__ . '/src/Autoloader.php';
Autoloader::register( __NAMESPACE__, __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );

Plugin::instance()->boot();
