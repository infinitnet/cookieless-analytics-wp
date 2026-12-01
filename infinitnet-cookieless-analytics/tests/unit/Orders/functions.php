<?php
/**
 * WordPress function stubs for the order module tests, in the module's namespace so no global function collides
 * with another lane's stubs.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders\OrdersWp;

function add_action( string $name, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	OrdersWp::$actions[] = array( $name, $callback, $priority, $args );
	return true;
}

function add_filter( string $name, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	OrdersWp::$actions[] = array( $name, $callback, $priority, $args );
	return true;
}

function current_user_can( string $capability ): bool {
	return OrdersWp::$can;
}

function wp_die( string $message = '', string $title = '', array $args = array() ): never {
	throw new \RuntimeException( 'wp_die: ' . $message );
}

function esc_html__( string $text, string $domain = 'default' ): string {
	return $text;
}

function check_admin_referer( string $action ): int {
	OrdersWp::$nonces[] = $action;
	if ( ! OrdersWp::$nonce_ok ) {
		throw new \RuntimeException( 'bad nonce' );
	}
	return 1;
}

function wp_safe_redirect( string $url ): bool {
	OrdersWp::$redirects[] = $url;
	throw new \RuntimeException( 'redirect' );
}

function add_query_arg( array $args, string $url ): string {
	return $url . '?' . http_build_query( $args );
}

function admin_url( string $path = '' ): string {
	return 'https://shop.example.com/wp-admin/' . $path;
}
