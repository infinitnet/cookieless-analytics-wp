<?php
/**
 * Plugin Name: CAWP test proxy helpers
 * Description: Test only, for the WordPress proxy suites (milestone 11). Mounted with the harness; never in the ZIP.
 *
 * Every switch needs the header `X-Cawp-Test: <token from /cawp-run/token>`:
 *
 * - `X-Cawp-Test-Remote: <address>` sets `REMOTE_ADDR` for that request, before any plugin loads. It simulates the
 *   connection a visitor or a reverse proxy would have; Playground itself serves every request from one address.
 * - `?cawp_test_proxy=state` answers the proxy's stored state (breaker, last note, script cache metadata) and the
 *   connection facts PHP saw; `?cawp_test_proxy=reset` deletes that state; `?cawp_test_proxy=limits` (POST JSON)
 *   stores rate limits that the filter `cawp_proxy_limits` returns (an empty object restores the defaults). All
 *   answer JSON and end the request.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

/**
 * Whether the request carries the run's test token.
 *
 * @return bool
 */
function cawp_test_proxy_authorized(): bool {
	$file  = '/cawp-run/token';
	$token = is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test file.
	$sent  = isset( $_SERVER['HTTP_X_CAWP_TEST'] ) && is_string( $_SERVER['HTTP_X_CAWP_TEST'] ) ? trim( $_SERVER['HTTP_X_CAWP_TEST'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with hash_equals only.
	return strlen( $token ) >= 16 && hash_equals( $token, $sent );
}

$GLOBALS['cawp_test_proxy_real_remote'] = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- reported back to the test only.

if ( cawp_test_proxy_authorized() && isset( $_SERVER['HTTP_X_CAWP_TEST_REMOTE'] ) && is_string( $_SERVER['HTTP_X_CAWP_TEST_REMOTE'] ) ) {
	$_SERVER['REMOTE_ADDR'] = trim( $_SERVER['HTTP_X_CAWP_TEST_REMOTE'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- test switch: the plugin under test must validate it.
}

add_filter(
	'cawp_proxy_limits',
	static function ( $limits ) {
		$test = get_option( 'cawp_test_proxy_limits', array() );
		return is_array( $test ) && is_array( $limits ) ? array_merge( $limits, $test ) : $limits;
	}
);

/** Keys the proxy stores (Proxy\WpStateStore, prefix cawp_px_). */
const CAWP_TEST_PROXY_KEYS = array( 'brk', 'note', 'site', 'script', 'script_lock' );

add_action(
	'init',
	static function (): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- token checked test endpoint.
		if ( ! isset( $_GET['cawp_test_proxy'] ) || ! cawp_test_proxy_authorized() ) {
			return;
		}
		$what = sanitize_key( wp_unslash( $_GET['cawp_test_proxy'] ) );
		// phpcs:enable
		global $wpdb;
		if ( 'limits' === $what ) {
			$limits = json_decode( (string) file_get_contents( 'php://input' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- request body.
			update_option( 'cawp_test_proxy_limits', is_array( $limits ) ? $limits : array(), false );
		}
		if ( 'reset' === $what ) {
			foreach ( CAWP_TEST_PROXY_KEYS as $key ) {
				delete_transient( 'cawp_px_' . $key );
			}
			// Visitor buckets have hashed names.
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cawp\\_px\\_v\\_%' OR option_name LIKE '\\_transient\\_timeout\\_cawp\\_px\\_v\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup.
			wp_cache_flush();
		}
		$state = array();
		foreach ( CAWP_TEST_PROXY_KEYS as $key ) {
			$value = get_transient( 'cawp_px_' . $key );
			if ( 'script' === $key && is_array( $value ) ) {
				$value = array(
					'bytes' => strlen( (string) ( $value['b'] ?? '' ) ),
					'e'     => $value['e'] ?? null,
					'h'     => $value['h'] ?? null,
					'at'    => $value['at'] ?? null,
					'src'   => $value['src'] ?? null,
				);
			}
			$state[ $key ] = false === $value ? null : $value;
		}
		$visitors = (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cawp\\_px\\_v\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		$all      = (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%cawp\\_px%'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test read.
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON answer of a test endpoint.
			array(
				'state'       => $state,
				'visitors'    => array_values( $visitors ),
				'raw'         => $all,
				'real_remote' => $GLOBALS['cawp_test_proxy_real_remote'],
				'remote'      => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				'home'        => home_url( '/' ),
				'rest'        => rest_url( 'cawp/v1/s' ),
			),
			JSON_UNESCAPED_SLASHES
		);
		exit;
	},
	-10
);
