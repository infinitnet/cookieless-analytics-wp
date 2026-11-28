<?php
/**
 * PHPUnit bootstrap for the unit suite: pure logic, no WordPress.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

error_reporting( E_ALL );

define( 'CAWP_TESTS_PLUGIN_DIR', dirname( __DIR__, 2 ) );

require_once CAWP_TESTS_PLUGIN_DIR . '/src/Autoloader.php';

// Development dependencies, among them the sodium polyfill that WordPress also bundles: the native PHP build
// used for the unit suite has no sodium extension.
require_once dirname( CAWP_TESTS_PLUGIN_DIR ) . '/vendor/autoload.php';

\Infinitnet\CookielessAnalyticsWP\Autoloader::register( 'Infinitnet\\CookielessAnalyticsWP', CAWP_TESTS_PLUGIN_DIR . '/src' );
// Test doubles shared by every lane's unit tests (tests/unit/Fakes).
\Infinitnet\CookielessAnalyticsWP\Autoloader::register( 'Infinitnet\\CookielessAnalyticsWP\\Tests\\Unit', __DIR__ );
