<?php
/**
 * Plugin Name: CAWP test harness
 * Description: Test only. Mounted into Playground by tools/run-tests.mjs; never part of the plugin ZIP.
 *
 * - Expects environment type `local` (the runner passes `--define WP_ENVIRONMENT_TYPE local`), so the plugin accepts
 *   the mock engine on 127.0.0.1, and a server without Playground's auto-login (`--no-login`), so visitors stay
 *   visitors; a test logs in through wp-login.php when it needs a user.
 * - Outbound HTTP only to 127.0.0.1 and localhost; every other target is refused and recorded.
 * - Theme per request: cookie `cawp_test_theme` or query `cawp_theme` (installed theme slugs only).
 * - Cookie `cawp_test_no_tag=1` adds `cawp_print_tag` returning false.
 * - Test endpoints, answered only with the header `X-Cawp-Test: <token from /cawp-run/token>`:
 *   `?cawp_test=probe`, `?cawp_test=fixture&name=<configure|reset|pages>` (POST JSON arguments),
 *   `?cawp_test=suite&name=<suite>` (runs tests/playground/suites/<suite>.php), `?cawp_test=http_log`.
 * - `?cawp_test_page=selftest`: a bare page with the engine tag and an opt-out button written by the harness
 *   itself, so the browser runner can be checked before the plugin's own front end exists.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

const CAWP_TEST_DIR = WP_PLUGIN_DIR . '/cookieless-analytics-for-woocommerce/tests/playground';

add_filter( 'automatic_updater_disabled', '__return_true' );

if ( ! defined( 'DISABLE_WP_CRON' ) && '1' !== get_option( 'cawp_test_cron', '0' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

// Outbound HTTP: the mock engine only.
add_filter(
	'pre_http_request',
	static function ( $pre, array $args, string $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( in_array( $host, array( '127.0.0.1', 'localhost' ), true ) ) {
			return $pre;
		}
		$log   = (array) get_option( 'cawp_test_blocked_http', array() );
		$log[] = $host;
		update_option( 'cawp_test_blocked_http', array_slice( array_values( array_unique( $log ) ), -50 ), false );
		return new WP_Error( 'cawp_test_offline', 'Outbound HTTP is limited to the mock engine in tests.' );
	},
	1,
	3
);

// Theme per request.
$cawp_test_theme = '';
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- test switches on a local test site.
if ( isset( $_GET['cawp_theme'] ) ) {
	$cawp_test_theme = sanitize_key( wp_unslash( $_GET['cawp_theme'] ) );
} elseif ( isset( $_COOKIE['cawp_test_theme'] ) ) {
	$cawp_test_theme = sanitize_key( wp_unslash( $_COOKIE['cawp_test_theme'] ) );
}
// phpcs:enable
if ( '' !== $cawp_test_theme && is_dir( WP_CONTENT_DIR . '/themes/' . $cawp_test_theme ) ) {
	add_filter( 'pre_option_stylesheet', static fn() => $cawp_test_theme );
	add_filter( 'pre_option_template', static fn() => $cawp_test_theme );
}

if ( isset( $_COOKIE['cawp_test_no_tag'] ) && '1' === $_COOKIE['cawp_test_no_tag'] ) {
	add_filter( 'cawp_print_tag', '__return_false', 99 );
}

// Store suites: Subscriptions function stubs while the option is on (the plugin detects them with function_exists).
if ( '1' === get_option( 'cawp_test_subs_stubs', '0' ) ) {
	require_once CAWP_TEST_DIR . '/lib/store.php';
	cawp_test_define_subscription_stubs();
}

/**
 * Whether a hook callback belongs to the plugin under test (an object or class of its namespace, or a closure
 * or function defined in one of its files).
 *
 * @param mixed $callback Callback.
 * @return bool
 */
function cawp_test_is_plugin_callback( mixed $callback ): bool {
	$ns = 'Infinitnet\\CookielessAnalyticsWP\\';
	try {
		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			if ( str_starts_with( $class, $ns ) ) {
				return true;
			}
			$file = ( new ReflectionMethod( $callback[0], (string) $callback[1] ) )->getFileName();
		} elseif ( $callback instanceof Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
			$file = ( new ReflectionFunction( $callback ) )->getFileName();
		} elseif ( is_object( $callback ) ) {
			if ( str_starts_with( get_class( $callback ), $ns ) ) {
				return true;
			}
			$file = ( new ReflectionClass( $callback ) )->getFileName();
		} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
			return str_starts_with( ltrim( $callback, '\\' ), $ns );
		} else {
			return false;
		}
	} catch ( ReflectionException $e ) {
		return false;
	}
	return is_string( $file ) && str_contains( $file, '/plugins/cookieless-analytics-for-woocommerce/' ) && ! str_contains( $file, '/tests/' );
}

/**
 * Number of plugin callbacks on a hook.
 *
 * @param string $hook Hook.
 * @return int
 */
function cawp_test_plugin_callbacks( string $hook ): int {
	global $wp_filter;
	$n = 0;
	if ( isset( $wp_filter[ $hook ] ) ) {
		foreach ( $wp_filter[ $hook ]->callbacks as $list ) {
			foreach ( $list as $cb ) {
				$n += cawp_test_is_plugin_callback( $cb['function'] ) ? 1 : 0;
			}
		}
	}
	return $n;
}

/**
 * Removes the plugin's callbacks from a hook (a deliberate break for the mutation checks).
 *
 * @param string $hook Hook.
 * @return int Callbacks removed.
 */
function cawp_test_strip( string $hook ): int {
	global $wp_filter;
	$n = 0;
	if ( ! isset( $wp_filter[ $hook ] ) ) {
		return 0;
	}
	foreach ( $wp_filter[ $hook ]->callbacks as $priority => $list ) {
		foreach ( $list as $cb ) {
			if ( cawp_test_is_plugin_callback( $cb['function'] ) ) {
				remove_filter( $hook, $cb['function'], (int) $priority );
				++$n;
			}
		}
	}
	return $n;
}

/**
 * Deliberate breaks of the mutation checks that need no source edit: each removes the plugin's callbacks from the
 * hooks one guarded behavior hangs on. tests/playground/MUTATIONS.md lists them with the suite that must catch each.
 *
 * @return array<string, list<string>>
 */
function cawp_test_hook_mutations(): array {
	return array(
		'no-session-attach' => array( 'woocommerce_checkout_order_created', 'woocommerce_store_api_checkout_order_processed', 'woocommerce_new_order' ),
		// The reconciler also runs from woocommerce_update_order, which a refund fires too, so the refund hook alone
		// is backed up on purpose; this break removes both paths.
		'no-refund-hooks'   => array( 'woocommerce_order_refunded', 'woocommerce_refund_created', 'woocommerce_update_order' ),
		'no-status-hooks'   => array( 'woocommerce_order_status_changed', 'woocommerce_update_order' ),
		'no-sync-endpoint'  => array( 'wc_ajax_cawp_sync' ),
		'no-flush'          => array( 'cawp_flush' ),
		'no-cart-snapshot'  => array( 'woocommerce_cart_loaded_from_session' ),
		'no-shutdown-diff'  => array( 'shutdown' ),
		'no-footer'         => array( 'wp_footer' ),
		'no-trash-hooks'    => array( 'woocommerce_trash_order', 'woocommerce_untrash_order', 'woocommerce_before_delete_order' ),
		// Legacy storage only: the wp-admin posts screens call wp_trash_post(), wp_untrash_post() and wp_delete_post().
		'no-legacy-post-hooks' => array( 'trashed_post', 'untrashed_post', 'before_delete_post' ),
	);
}

$cawp_test_mutation = array_values( array_intersect( (array) get_option( 'cawp_test_mutation', array() ), array_keys( cawp_test_hook_mutations() ) ) );
if ( array() !== $cawp_test_mutation ) {
	$cawp_test_apply = static function () use ( $cawp_test_mutation ): void {
		$table = cawp_test_hook_mutations();
		foreach ( $cawp_test_mutation as $id ) {
			foreach ( $table[ $id ] as $hook ) {
				cawp_test_strip( $hook );
			}
		}
	};
	// After every module registered (plugins_loaded 20) and again before WooCommerce loads the cart (wp_loaded).
	add_action( 'plugins_loaded', $cawp_test_apply, PHP_INT_MAX );
	add_action( 'init', $cawp_test_apply, PHP_INT_MAX );
	add_action( 'wp_loaded', $cawp_test_apply, -1000 );
}

// Time travel for backoff and expiry checks: the plugin's shared clock (Plugin::clock()) gets an offset.
$cawp_test_offset = (int) get_option( 'cawp_test_clock_offset', 0 );
if ( 0 !== $cawp_test_offset ) {
	add_action(
		'plugins_loaded',
		static function () use ( $cawp_test_offset ): void {
			$plugin = 'Infinitnet\\CookielessAnalyticsWP\\Plugin';
			$clock  = 'Infinitnet\\CookielessAnalyticsWP\\Support\\Clock';
			if ( ! class_exists( $plugin ) || ! interface_exists( $clock ) ) {
				return;
			}
			// Before the modules load (plugins_loaded 20), so every module gets the shifted clock.
			$prop = new ReflectionProperty( $plugin, 'clock' );
			$prop->setValue( $plugin::instance(), cawp_test_offset_clock( $cawp_test_offset ) );
		},
		1
	);
}

/**
 * A Clock with an offset, created only after the plugin's interface is loaded.
 *
 * @param int $offset Seconds.
 * @return object
 */
function cawp_test_offset_clock( int $offset ): object {
	require_once CAWP_TEST_DIR . '/lib/class-cawp-test-clock.php';
	return new Cawp_Test_Clock( $offset );
}

/**
 * Whether the request carries the run's test token.
 *
 * @return bool
 */
function cawp_test_authorized(): bool {
	$file  = '/cawp-run/token';
	$token = is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test file.
	$sent  = isset( $_SERVER['HTTP_X_CAWP_TEST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_CAWP_TEST'] ) ) : '';
	return strlen( $token ) >= 16 && hash_equals( $token, $sent );
}

/**
 * Sends JSON and ends the request.
 *
 * @param mixed $data Data.
 * @param int   $code HTTP status.
 */
function cawp_test_json( mixed $data, int $code = 200 ): void {
	status_header( $code );
	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON answer of a test endpoint.
	exit;
}

/**
 * Runs one suite file and collects its results, notices and warnings of plugin files included.
 *
 * @param string $name Suite name.
 * @return array<string, mixed>
 */
function cawp_test_run_suite( string $name ): array {
	require_once CAWP_TEST_DIR . '/lib/class-cawp-test-checks.php';
	$file = CAWP_TEST_DIR . '/suites/' . $name . '.php';
	$t    = new Cawp_Test_Checks();
	if ( 1 !== preg_match( '/^[a-z0-9-]{1,64}$/D', $name ) || ! is_readable( $file ) ) {
		$t->ok( 'suite exists', false, $name );
		return array(
			'suite'   => $name,
			'results' => $t->results,
		);
	}
	$notices = array();
	set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- collects notices of the plugin during a suite.
		static function ( int $no, string $text, string $where = '', int $line = 0 ) use ( &$notices ): bool {
			if ( str_contains( $where, '/plugins/cookieless-analytics-for-woocommerce/' ) && ! str_contains( $where, '/tests/' ) ) {
				$notices[] = "{$no} {$text} {$where}:{$line}";
			}
			return false;
		}
	);
	try {
		( static function ( Cawp_Test_Checks $t, string $file ): void {
			require $file;
		} )( $t, $file );
	} catch ( Throwable $e ) {
		$t->ok( 'suite ran without an exception', false, get_class( $e ) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() );
	} finally {
		restore_error_handler();
	}
	$t->ok( 'no notice or warning from plugin files', array() === $notices, $notices );
	return array(
		'suite'    => $name,
		'versions' => cawp_test_versions(),
		'features' => cawp_test_features(),
		'results'  => $t->results,
	);
}

add_action(
	'wp_loaded',
	static function (): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- token checked test endpoints.
		if ( isset( $_GET['cawp_test_page'] ) && 'selftest' === $_GET['cawp_test_page'] ) {
			$mock = 'http://127.0.0.1:8787';
			$file = '/cawp-run/mock-url';
			if ( is_readable( $file ) ) {
				$mock = trim( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test file.
			}
			nocache_headers();
			header( 'Content-Type: text/html; charset=utf-8' );
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- harness page, independent of the plugin.
			printf( '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Harness self test</title><script defer src="%s/_/e.js?k=abcdefghij0123456789"></script></head><body><p>Harness self test.</p><button type="button" data-ec-optout data-ec-optout-off="Stop counting my visits" data-ec-optout-on="Count my visits again">Stop counting my visits</button></body></html>', esc_url( $mock ) );
			exit;
		}
		if ( ! isset( $_GET['cawp_test'] ) || is_admin() ) {
			return;
		}
		// phpcs:enable
		cawp_test_dispatch();
	},
	99
);

/**
 * Answers a test endpoint. Runs on `wp_loaded` for front end requests and, through
 * `wp-admin/admin-post.php?action=cawp_test&cawp_test=...`, after `admin_init` for suites that need the admin
 * context (settings registered on `admin_init`).
 */
function cawp_test_dispatch(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- token checked test endpoints.
	if ( ! cawp_test_authorized() ) {
		cawp_test_json( array( 'error' => 'forbidden' ), 403 );
	}
	require_once CAWP_TEST_DIR . '/lib/fixtures.php';
	$what = sanitize_key( wp_unslash( $_GET['cawp_test'] ) );
	$name = isset( $_GET['name'] ) ? sanitize_key( wp_unslash( $_GET['name'] ) ) : '';
	// phpcs:enable
	$body = json_decode( (string) file_get_contents( 'php://input' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- request body.
	$args = is_array( $body ) ? $body : array();
	switch ( $what ) {
		case 'probe':
			cawp_test_json(
				array(
					'versions'  => cawp_test_versions(),
					'features'  => cawp_test_features(),
					'active'    => get_option( 'active_plugins' ),
					'constants' => array(
						'site_key'     => CAWP_TEST_SITE_KEY,
						'proxy_secret' => CAWP_TEST_PROXY_SECRET,
						'api_key'      => CAWP_TEST_API_KEY,
					),
				)
			);
			break;
		case 'fixture':
			if ( 'reset' === $name ) {
				cawp_test_reset_options();
				cawp_test_json( array( 'ok' => true ) );
			}
			if ( 'configure' === $name ) {
				cawp_test_json( cawp_test_configure( $args ) );
			}
			if ( 'pages' === $name ) {
				cawp_test_json( cawp_test_pages() );
			}
			if ( 'option' === $name ) {
				// Raw read of one plugin option, for the settings suites (never printed by the plugin itself).
				$option = is_string( $args['option'] ?? null ) ? $args['option'] : '';
				cawp_test_json( str_starts_with( $option, 'cawp_' ) ? array( 'value' => get_option( $option, null ) ) : array( 'error' => 'not a plugin option' ), 200 );
			}
			$store = cawp_test_store_fixture( $name, $args );
			if ( null !== $store ) {
				cawp_test_json( $store );
			}
			cawp_test_json( array( 'error' => 'unknown fixture' ), 404 );
			break;
		case 'suite':
			cawp_test_json( cawp_test_run_suite( $name ) );
			break;
		case 'http_log':
			cawp_test_json( array( 'blocked' => get_option( 'cawp_test_blocked_http', array() ) ) );
			break;
	}
	cawp_test_json( array( 'error' => 'unknown endpoint' ), 404 );
}

/**
 * Store fixtures (milestone 8). Null for an unknown name.
 *
 * - `store` (ids and URLs), `store_setup` (idempotent shop setup), `store_mode` {mode: classic|blocks}
 * - `storage` {mode: posts|hpos-sync|hpos} (wipes orders first), `storage_state`, `wipe_orders`
 * - `order` {id, needle}, `order_action` {id, action, ...}, `create_order` {...}, `orders` (ids, newest first)
 * - `run_queue` {force, max}, `queue_due`, `outbox`, `actions`
 * - `settings` {settings} (merged into the plugin's settings)
 * - `mutation` {ids: []}, `clock` {offset}, `subs_stubs` {on}
 *
 * @param string               $name Fixture.
 * @param array<string, mixed> $args Arguments.
 * @return array<string, mixed>|null
 */
function cawp_test_store_fixture( string $name, array $args ): ?array {
	require_once CAWP_TEST_DIR . '/lib/store.php';
	$id = (int) ( $args['id'] ?? 0 );
	switch ( $name ) {
		case 'store':
			return cawp_test_store_info();
		case 'store_setup':
			return cawp_test_store_setup();
		case 'store_mode':
			return cawp_test_store_mode( (string) ( $args['mode'] ?? 'classic' ) );
		case 'storage':
			return cawp_test_storage( (string) ( $args['mode'] ?? '' ) );
		case 'storage_state':
			return cawp_test_storage_state();
		case 'wipe_orders':
			return cawp_test_wipe_orders();
		case 'order':
			return cawp_test_order_state( $id, (string) ( $args['needle'] ?? '' ) );
		case 'order_action':
			return cawp_test_order_action( $id, (string) ( $args['action'] ?? '' ), $args );
		case 'create_order':
			return cawp_test_create_order( $args );
		case 'orders':
			return array( 'ids' => array_map( 'intval', wc_get_orders( array( 'limit' => 50, 'return' => 'ids', 'orderby' => 'id', 'order' => 'DESC', 'status' => array_keys( wc_get_order_statuses() ) + array( 99 => 'trash' ) ) ) ) );
		case 'run_queue':
			return cawp_test_run_queue( true === ( $args['force'] ?? false ), (int) ( $args['max'] ?? 5 ) );
		case 'queue_due':
			return cawp_test_queue_due();
		case 'outbox':
			return array(
				'rows'    => cawp_test_outbox(),
				'actions' => cawp_test_actions(),
			);
		case 'outbox_duplicate':
			return cawp_test_outbox_duplicate( (int) ( $args['order'] ?? 0 ) );
		case 'actions':
			return array( 'actions' => cawp_test_actions() );
		case 'settings':
			$plugin = Infinitnet\CookielessAnalyticsWP\Plugin::instance();
			$errors = $plugin->options()->update( is_array( $args['settings'] ?? null ) ? $args['settings'] : array() );
			return array(
				'errors'   => $errors,
				'settings' => $plugin->options()->all(),
			);
		case 'mutation':
			$ids = array_values( array_intersect( (array) ( $args['ids'] ?? array() ), array_keys( cawp_test_hook_mutations() ) ) );
			update_option( 'cawp_test_mutation', $ids, true );
			return array( 'mutation' => $ids );
		case 'clock':
			update_option( 'cawp_test_clock_offset', (int) ( $args['offset'] ?? 0 ), true );
			return array( 'offset' => (int) get_option( 'cawp_test_clock_offset', 0 ) );
		case 'nonce':
			// A nonce for the logged in user of this request (the suite sends the login cookie with it).
			return array(
				'user'  => get_current_user_id(),
				'nonce' => wp_create_nonce( sanitize_key( (string) ( $args['action'] ?? '' ) ) ),
			);
		case 'subs_stubs':
			update_option( 'cawp_test_subs_stubs', true === ( $args['on'] ?? false ) ? '1' : '0', true );
			return array( 'on' => '1' === get_option( 'cawp_test_subs_stubs' ) );
	}
	return null;
}

add_action( 'admin_post_nopriv_cawp_test', 'cawp_test_dispatch' );
add_action( 'admin_post_cawp_test', 'cawp_test_dispatch' );
