<?php
/**
 * WordPress function stubs for the Admin tests, in the Admin namespace (see WpStub).
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin\WpStub;

if ( ! defined( 'Infinitnet\\CookielessAnalyticsWP\\PLUGIN_FILE' ) ) {
	define( 'Infinitnet\\CookielessAnalyticsWP\\PLUGIN_FILE', CAWP_TESTS_PLUGIN_DIR . '/infinitnet-cookieless-analytics.php' );
}
if ( ! defined( 'Infinitnet\\CookielessAnalyticsWP\\VERSION' ) ) {
	define( 'Infinitnet\\CookielessAnalyticsWP\\VERSION', '0.0.0-test' );
}

/**
 * Raised by the wp_die() stub.
 */
final class WpDieException extends \RuntimeException {
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	return 1 === $number ? $single : $plural;
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_textarea( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( string $url ): string {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}

function wp_kses_post( string $html ): string {
	return $html;
}

function esc_html__( string $text, string $domain = 'default' ): string {
	return esc_html( $text );
}

function esc_attr__( string $text, string $domain = 'default' ): string {
	return esc_attr( $text );
}

function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}

function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

function wp_unslash( mixed $value ): mixed {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function current_user_can( string $capability ): bool {
	return WpStub::$caps[ $capability ] ?? false;
}

function wp_die( string $message = '', string $title = '', array $args = array() ): never {
	throw new WpDieException( $message, (int) ( $args['response'] ?? 500 ) );
}

function check_admin_referer( string $action ): int {
	WpStub::$referer_checks[] = $action;
	if ( ! WpStub::$nonce_ok ) {
		wp_die( 'The link you followed has expired.', '', array( 'response' => 403 ) );
	}
	return 1;
}

function is_admin(): bool {
	return WpStub::$is_admin;
}

function add_action( string $name, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	WpStub::$hooks[] = array( $name, $callback, $priority );
	return true;
}

function add_filter( string $name, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $name, $callback, $priority, $args );
}

function plugin_basename( string $file ): string {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function admin_url( string $path = '' ): string {
	return 'https://shop.example.com/wp-admin/' . $path;
}

function home_url( string $path = '' ): string {
	return rtrim( WpStub::$home, '/' ) . $path;
}

function add_query_arg( array $args, string $url ): string {
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
}

function set_transient( string $name, mixed $value, int $ttl = 0 ): bool {
	WpStub::$transients[ $name ] = $value;
	return true;
}

function get_transient( string $name ): mixed {
	return WpStub::$transients[ $name ] ?? false;
}

function delete_option( string $name ): bool {
	WpStub::$deleted[] = $name;
	WpStub::$store?->delete( $name );
	return true;
}

function add_options_page( string $page_title, string $menu_title, string $capability, string $slug, callable $callback ): string {
	WpStub::$menu[ $slug ] = array(
		'capability' => $capability,
		'callback'   => $callback,
	);
	return 'settings_page_' . $slug;
}

function register_setting( string $group, string $option, array $args = array() ): void {
	WpStub::$settings[ $option ] = array(
		'group' => $group,
		'args'  => $args,
	);
}

function add_settings_section( string $id, string $title, mixed $callback, string $page ): void {
	WpStub::$fields[ $page ] = WpStub::$fields[ $page ] ?? array();
}

function add_settings_field( string $id, string $title, callable $callback, string $page, string $section = 'default', array $args = array() ): void {
	WpStub::$fields[ $page ][] = array(
		'id'       => $id,
		'title'    => $title,
		'callback' => $callback,
		'args'     => $args,
	);
}

function do_settings_sections( string $page ): void {
	foreach ( WpStub::$fields[ $page ] ?? array() as $field ) {
		echo '<tr data-field="' . esc_attr( $field['id'] ) . '"><th>' . $field['title'] . '</th><td>'; // phpcs:ignore -- test stub.
		call_user_func( $field['callback'], $field['args'] );
		echo '</td></tr>';
	}
}

function settings_fields( string $group ): void {
	echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '"><input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( $group ) . '-options">';
}

function wp_nonce_field( string $action ): string {
	$field = '<input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( $action ) . '">';
	echo $field; // phpcs:ignore -- test stub.
	return $field;
}

function submit_button( ?string $text = null, string $type = 'primary', string $name = 'submit', bool $wrap = true ): void {
	echo '<input type="submit" name="' . esc_attr( $name ) . '" value="' . esc_attr( $text ?? 'Save Changes' ) . '">';
}

function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
	return (string) $checked === (string) $current ? ' checked=\'checked\'' : '';
}

function translate_user_role( string $name ): string {
	return $name;
}

function wp_roles(): object {
	return new class() {
		/**
		 * Role names.
		 *
		 * @return array<string, string>
		 */
		public function get_names(): array {
			return array(
				'administrator' => 'Administrator',
				'editor'        => 'Editor',
				'author'        => 'Author',
			);
		}
	};
}

function wp_register_style( string $handle, mixed $src, array $deps = array(), mixed $ver = false ): bool {
	return true;
}

function wp_enqueue_style( string $handle ): void {
}

function wp_add_inline_style( string $handle, string $css ): bool {
	WpStub::$inline['style'] = $css;
	return true;
}

function wp_register_script( string $handle, mixed $src, array $deps = array(), mixed $ver = false, mixed $args = array() ): bool {
	return true;
}

function wp_enqueue_script( string $handle ): void {
}

function wp_add_inline_script( string $handle, string $js ): bool {
	WpStub::$inline['script'] = $js;
	return true;
}

function wp_add_privacy_policy_content( string $name, string $content ): void {
	WpStub::$privacy[] = array( $name, $content );
}

function get_current_screen(): object {
	return (object) array( 'id' => WpStub::$screen );
}

function check_ajax_referer( string $action, string $query_arg = '' ): int {
	return check_admin_referer( $action );
}

function wp_create_nonce( string $action ): string {
	return 'nonce-' . $action;
}
