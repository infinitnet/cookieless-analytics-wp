<?php
/**
 * Suite: the WordPress proxy inside WordPress (milestone 11). Runs in the admin context (admin-post.php) so the
 * admin note can be rendered. The HTTP behavior of the event path and the script route is covered by
 * tests/playground/proxy.test.mjs and tests-e2e/proxy.e2e.mjs; this suite covers what needs PHP: the
 * `cawp_proxy_script_url` filter, the root install rule and its admin note, the self target guard, the daily
 * recheck against the mock engine, the cron schedule, the state storage and the secret never stored in plain text.
 *
 * @package CookielessAnalyticsWP
 * @var Cawp_Test_Checks $t
 */

declare( strict_types=1 );

use Infinitnet\CookielessAnalyticsWP\Admin\SettingsPage;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Proxy\Boot;
use Infinitnet\CookielessAnalyticsWP\Proxy\EventRoute;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyConfig;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyRequest;
use Infinitnet\CookielessAnalyticsWP\Proxy\Recheck;
use Infinitnet\CookielessAnalyticsWP\Proxy\WpStateStore;

$cawp_boot = Plugin::instance()->module( Boot::class );
if ( ! $t->ok( 'Proxy\Boot is loaded as a module', $cawp_boot instanceof Boot ) ) {
	return;
}
$cawp_site = array(
	'id'          => 'shop',
	'key'         => CAWP_TEST_SITE_KEY,
	'hosts'       => array( 'shop.example.com', '127.0.0.1', 'localhost' ),
	'proxySecret' => CAWP_TEST_PROXY_SECRET,
	'paused'      => false,
	'linked'      => false,
);
cawp_test_mock_config(
	array(
		'proxy' => true,
		'sites' => array( $cawp_site ),
	)
);

// In the admin context the settings page's sanitize callback runs on every write of the settings option and refuses
// the proxy choice while no discovery answer is stored, which the configure fixture deletes first. So the choice is
// written again once discovery and the proxy check are stored, as an admin would do after Test connection.
$cawp_proxy = static function () use ( $cawp_boot ): array {
	$out = cawp_test_configure(
		array(
			'proxy_secret' => CAWP_TEST_PROXY_SECRET,
			'proxy_check'  => true,
		)
	);
	$options                     = Plugin::instance()->options();
	$out['errors']               = $options->update( array( 'tag_source' => 'proxy' ) );
	$out['effective_tag_source'] = $options->effective_tag_source();
	$cawp_boot->reset();
	return $out;
};

// Proxy in effect: the filter answers with the script route on the site's own origin.
$cawp_out = $cawp_proxy();
$t->same( 'proxy tag source in effect after a passed check', 'proxy', $cawp_out['effective_tag_source'] );
$t->ok( 'proxy active on the root install', $cawp_boot->config()->active(), $cawp_boot->config()->reason );
$cawp_url = apply_filters( 'cawp_proxy_script_url', '', CAWP_TEST_SITE_KEY );
$t->same( 'cawp_proxy_script_url answers the REST script route', rest_url( 'cawp/v1/s' ), $cawp_url );
$t->same( 'script URL is on the home origin', wp_parse_url( home_url( '/' ), PHP_URL_HOST ) . ':' . wp_parse_url( home_url( '/' ), PHP_URL_PORT ), wp_parse_url( (string) $cawp_url, PHP_URL_HOST ) . ':' . wp_parse_url( (string) $cawp_url, PHP_URL_PORT ) );
$t->not_contains( 'script URL carries no key (the front end adds ?k=)', (string) $cawp_url, CAWP_TEST_SITE_KEY );
$t->same( 'another site key gets no proxy URL', '', apply_filters( 'cawp_proxy_script_url', '', 'zzzzzzzzzz0123456789' ) );
foreach ( Infinitnet\CookielessAnalyticsWP\Engine\Names::FORBIDDEN_PUBLIC_WORDS as $cawp_word ) {
	$t->not_contains( "script URL avoids the blocked word $cawp_word", strtolower( (string) $cawp_url ), $cawp_word );
}
$t->same( 'forwarded Origin is the https form of the home origin', 'https://' . wp_parse_url( home_url( '/' ), PHP_URL_HOST ) . ':' . wp_parse_url( home_url( '/' ), PHP_URL_PORT ), $cawp_boot->config()->forward_origin );
$t->same( 'no admin note while the proxy works', array(), $cawp_boot->notes( time() ) );

// Secrets at rest.
$cawp_raw = (string) wp_json_encode( array( get_option( 'cawp_proxy_secret' ), get_option( 'cawp_settings' ), get_option( 'cawp_proxy_check' ) ) );
$t->not_contains( 'proxy secret not stored in plain text', $cawp_raw, CAWP_TEST_PROXY_SECRET );
$cawp_dump = print_r( $cawp_boot->config(), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- checks that debug output hides the secret.
$t->not_contains( 'proxy config debug output hides the secret', $cawp_dump, CAWP_TEST_PROXY_SECRET );

// Root install rule: a site under a path never receives the origin root event path.
$cawp_sub = static fn(): string => untrailingslashit( (string) get_option( 'siteurl' ) ) . '/blog';
add_filter( 'pre_option_home', $cawp_sub );
$cawp_boot->reset();
$cawp_config = $cawp_boot->config();
$t->same( 'subdirectory install: proxy not active', ProxyConfig::SUBDIRECTORY, $cawp_config->reason );
$t->same( 'subdirectory install: no proxy script URL, the tag loads from the engine', '', apply_filters( 'cawp_proxy_script_url', '', CAWP_TEST_SITE_KEY ) );
$t->same( 'subdirectory install: admin note', array( 'proxy_subdirectory' ), $cawp_boot->notes( time() ) );
$cawp_text = Boot::note_text( 'proxy_subdirectory', $cawp_config );
$t->contains( 'note names the event path', $cawp_text, '/_/e' );
$t->contains( 'note names the site path', $cawp_text, '/blog/' );
$t->contains( 'note says the tag loads from the engine', $cawp_text, 'loads directly from the engine' );

// The Status tab of the real settings page: the tag source is the engine and the note says why.
wp_set_current_user( 1 );
$_GET['tab'] = 'status';
ob_start();
( new SettingsPage( Plugin::instance() ) )->render();
$cawp_html = (string) ob_get_clean();
unset( $_GET['tab'] );
$t->contains( 'Status tab: the tag loads from the engine on a subdirectory install', $cawp_html, 'Printed. Source: The engine (default)' );
$t->contains( 'Status tab: the proxy row repeats the root install note', $cawp_html, esc_html( $cawp_text ) );
$t->ok( 'Status tab: the proxy row is a warning', 1 === preg_match( '#<tr class="cawp-level-warning"><th scope="row">Proxy</th>#', $cawp_html ), 'no warning row labeled Proxy' );

set_current_screen( 'dashboard' );
ob_start();
$cawp_boot->render_notes();
$cawp_html = (string) ob_get_clean();
$t->contains( 'dashboard shows the root install note', $cawp_html, 'data-cawp-notice="proxy_subdirectory"' );
$t->contains( 'note is escaped text in a notice', $cawp_html, 'notice notice-warning' );
set_current_screen( 'edit-post' );
ob_start();
$cawp_boot->render_notes();
$t->same( 'other admin screens stay quiet', '', (string) ob_get_clean() );
wp_set_current_user( 0 );
set_current_screen( 'dashboard' );
ob_start();
$cawp_boot->render_notes();
$t->same( 'users without manage_options see nothing', '', (string) ob_get_clean() );
remove_filter( 'pre_option_home', $cawp_sub );

// Self target: the engine URL is the site itself.
$cawp_boot->reset();
$cawp_options  = Plugin::instance()->options();
$cawp_contract = $cawp_options->contract();
$cawp_options->update( array( 'engine_url' => untrailingslashit( home_url( '/' ) ) ) );
// A changed engine URL clears discovery and the proxy check (admin sanitize); restore both to reach the guard.
if ( null !== $cawp_contract ) {
	$cawp_options->save_contract( $cawp_contract, time() );
}
$cawp_options->save_proxy_check( 'ok', CAWP_TEST_SITE_KEY, time() );
$cawp_boot->reset();
$t->same( 'engine URL equal to the site: proxy off', array( 'proxy_self_target' ), $cawp_boot->notes( time() ) );

// No address: a post from the loopback connection is not forwarded and leaves a note.
$cawp_proxy();
$cawp_store = new WpStateStore();
$cawp_store->delete( EventRoute::NOTE_KEY );
$cawp_before = count( cawp_test_mock_log( '/_/e' ) );
list( $cawp_answer ) = $cawp_boot->event_route()->handle(
	new ProxyRequest(
		'POST',
		'/_/e',
		array(
			'user-agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
			'origin'     => $cawp_boot->config()->site_origin,
		),
		'127.0.0.1',
		(string) wp_json_encode(
			array(
				'v' => 1,
				't' => 'pv',
				'k' => CAWP_TEST_SITE_KEY,
				'h' => 'abcdef123456',
				'u' => '/',
			)
		)
	)
);
$t->same( 'loopback connection: 204', 204, $cawp_answer->status );
$t->same( 'loopback connection: not forwarded', EventRoute::NO_ADDRESS, $cawp_answer->outcome );
$t->same( 'loopback connection: the mock got nothing', $cawp_before, count( cawp_test_mock_log( '/_/e' ) ) );
$t->same( 'no address note for the admin', array( 'proxy_no_address' ), $cawp_boot->notes( time() ) );
$t->contains( 'no address note names the fix', Boot::note_text( 'proxy_no_address', $cawp_boot->config() ), 'trusted address header' );
$cawp_store->delete( EventRoute::NOTE_KEY );

// State storage: transients under cawp_px_ without a persistent object cache.
$t->ok( 'no persistent object cache in Playground', ! wp_using_ext_object_cache() );
$cawp_store->set( 'probe', array( 'x' => 1 ), 60 );
$t->same( 'state stored as transient cawp_px_probe', array( 'x' => 1 ), get_transient( 'cawp_px_probe' ) );
$cawp_store->delete( 'probe' );
$t->same( 'state deleted', null, $cawp_store->get( 'probe' ) );

// Daily recheck: a revoked secret switches the tag back to the engine; a restored one switches it on again.
cawp_test_mock_config( array( 'sites' => array( array_merge( $cawp_site, array( 'proxySecret' => str_repeat( 'R', 43 ) ) ) ) ) );
$cawp_recheck = $cawp_boot->run_recheck();
$t->same( 'recheck: revoked secret is refused', array( 'discovery' => 'stored', 'proxy' => 'denied' ), $cawp_recheck );
$t->same( 'recheck: tag source falls back to direct', 'direct', Plugin::instance()->options()->effective_tag_source() );
$t->same( 'recheck: no proxy script URL after the refusal', '', apply_filters( 'cawp_proxy_script_url', '', CAWP_TEST_SITE_KEY ) );
$cawp_log  = cawp_test_mock_log( '/_emdash/api/plugins/cookieless-analytics/proxy/check' );
$cawp_last = end( $cawp_log );
$t->same( 'recheck sent the stored secret', CAWP_TEST_PROXY_SECRET, is_array( $cawp_last ) ? ( $cawp_last['headers']['x-ec-proxy-key'] ?? null ) : null );
cawp_test_mock_config( array( 'sites' => array( $cawp_site ) ) );
$t->same( 'recheck: restored secret passes', 'ok', $cawp_boot->run_recheck()['proxy'] );
$t->same( 'recheck: proxy in effect again', 'proxy', Plugin::instance()->options()->effective_tag_source() );
cawp_test_mock_config( array( 'proxy' => false ) );
$t->same( 'recheck: discovery without the capability', array( 'discovery' => 'stored', 'proxy' => 'skipped' ), $cawp_boot->run_recheck() );
$t->same( 'recheck: no capability means direct', 'direct', Plugin::instance()->options()->effective_tag_source() );
cawp_test_mock_config( array( 'proxy' => true ) );

// Cron schedule follows the choice.
wp_clear_scheduled_hook( Recheck::HOOK );
$cawp_proxy();
$cawp_boot->schedule();
$cawp_next = wp_next_scheduled( Recheck::HOOK );
$t->ok( 'daily recheck scheduled while the proxy is chosen', is_int( $cawp_next ) && $cawp_next > time() );
$t->same( 'recheck runs daily', 'daily', wp_get_schedule( Recheck::HOOK ) );
cawp_test_configure( array() );
$cawp_boot->reset();
$cawp_boot->schedule();
$t->same( 'recheck unscheduled when the proxy is not chosen', false, wp_next_scheduled( Recheck::HOOK ) );
$cawp_boot->reset();
