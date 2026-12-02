<?php
/**
 * WordPress function stubs for the Page tests, in the namespace of the Page classes.
 *
 * An unqualified call inside `Infinitnet\CookielessAnalyticsWP\Woo\Page` resolves to these before a global
 * function, so the classes run without WordPress and no other lane's stub is touched (see the Admin tests).
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page\PageStub;

if ( ! defined( 'Infinitnet\\CookielessAnalyticsWP\\PLUGIN_FILE' ) ) {
	define( 'Infinitnet\\CookielessAnalyticsWP\\PLUGIN_FILE', CAWP_TESTS_PLUGIN_DIR . '/infinitnet-cookieless-analytics.php' );
}

function apply_filters( string $name, mixed $value, mixed ...$args ): mixed {
	PageStub::$filters_asked[] = $name;
	if ( isset( PageStub::$filters[ $name ] ) ) {
		return ( PageStub::$filters[ $name ] )( $value, ...$args );
	}
	return $value;
}

function wp_verify_nonce( string $nonce, string $action ): int|false {
	return 'valid-' . $action === $nonce ? 1 : false;
}

function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

function wp_unslash( mixed $value ): mixed {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function home_url( string $path = '', ?string $scheme = null ): string {
	return 'https://shop.example.com' . $path;
}

function add_action( string $name, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	PageStub::$hooks[] = array( $name, $callback, $priority, $args );
	return true;
}
