<?php
/**
 * Settings page: registration, rendering, saving and the "Test connection" handler.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Admin\ConnectionCheck;
use Infinitnet\CookielessAnalyticsWP\Admin\SettingsPage;
use Infinitnet\CookielessAnalyticsWP\Admin\SettingsSchema;
use Infinitnet\CookielessAnalyticsWP\Admin\WpDieException;
use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueControl;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;

final class SettingsPageTest extends AdminTestCase {

	/** @var list<array{0: string, 1: string, 2: string}> */
	private array $reports = array();

	/** @var array<string, string> */
	private array $get_backup = array();

	/** @var array<string, string> */
	private array $post_backup = array();

	protected function setUp(): void {
		parent::setUp();
		$this->reports     = array();
		$this->get_backup  = $_GET;
		$this->post_backup = $_POST;
		$_GET              = array();
		$_POST             = array();
	}

	protected function tearDown(): void {
		$_GET  = $this->get_backup;
		$_POST = $this->post_backup;
	}

	private function page( ?Plugin $plugin = null ): SettingsPage {
		return new SettingsPage(
			$plugin ?? $this->plugin(),
			function ( string $code, string $message, string $type ): void {
				$this->reports[] = array( $code, $message, $type );
			}
		);
	}

	private function render_tab( SettingsPage $page, string $tab ): string {
		$page->register_settings();
		$_GET['tab'] = $tab;
		return self::capture( array( $page, 'render' ) );
	}

	public function test_menu_and_setting_registration(): void {
		$page = $this->page();
		$page->add_menu();
		$page->register_settings();

		self::assertSame( 'manage_options', WpStub::$menu['cawp']['capability'] );
		self::assertSame( 'manage_options', $page->capability() );
		$setting = WpStub::$settings[ Options::SETTINGS ];
		self::assertSame( 'cawp', $setting['group'] );
		self::assertFalse( $setting['args']['show_in_rest'] );
		self::assertSame( 'array', $setting['args']['type'] );
		self::assertSame( array( $page, 'sanitize' ), $setting['args']['sanitize_callback'] );
		self::assertTrue( $setting['args']['default']['remove_data'] );
		self::assertSame( array( 'cawp_engine_url', 'cawp_site_key', 'cawp_site_id', 'cawp_api_key' ), array_column( WpStub::$fields['cawp_connection'], 'id' ) );
		self::assertNotContains( 'cawp_proxy_secret', array_column( WpStub::$fields['cawp_script'], 'id' ), 'No proxy secret field without the proxy capability.' );
	}

	public function test_proxy_secret_field_appears_with_the_capability(): void {
		$this->configure( true );
		$this->page()->register_settings();

		$ids = array_column( WpStub::$fields['cawp_script'], 'id' );
		self::assertContains( 'cawp_proxy_secret', $ids );
	}

	public function test_proxy_header_controls_follow_the_capability(): void {
		$this->page()->register_settings();
		$ids = array_column( WpStub::$fields['cawp_script'] ?? array(), 'id' );
		foreach ( array( 'cawp_proxy_ip_header', 'cawp_proxy_trusted_ranges', 'cawp_proxy_country_header' ) as $id ) {
			self::assertNotContains( $id, $ids, 'No proxy header control without the proxy capability.' );
		}

		WpStub::reset();
		$options = $this->configure( true );
		self::assertSame(
			array(),
			$options->update(
				array(
					'proxy_ip_header'      => 'CF-Connecting-IP',
					'proxy_trusted_ranges' => '10.0.0.0/8, 2001:db8::/32',
					'proxy_country_header' => 'cf-ipcountry',
				)
			)
		);
		$html = $this->render_tab( $this->page(), 'script' );
		$rows = array_filter( WpStub::$fields['cawp_script'], static fn( array $f ): bool => in_array( $f['id'], array( 'cawp_proxy_ip_header', 'cawp_proxy_trusted_ranges', 'cawp_proxy_country_header' ), true ) );
		self::assertCount( 3, $rows );
		self::assertStringContainsString( 'name="cawp_settings[proxy_ip_header]" value="cf-connecting-ip"', $html );
		self::assertStringContainsString( 'name="cawp_settings[proxy_trusted_ranges]" value="10.0.0.0/8, 2001:db8::/32"', $html );
		self::assertStringContainsString( 'name="cawp_settings[proxy_country_header]" value="cf-ipcountry"', $html );
		self::assertStringContainsString( 'Trusted proxy ranges', $html );
	}

	public function test_render_needs_the_capability(): void {
		WpStub::$caps = array();
		$page         = $this->page();

		try {
			$this->render_tab( $page, 'connection' );
			self::fail( 'The page rendered for a user without manage_options.' );
		} catch ( WpDieException $e ) {
			self::assertSame( 403, $e->getCode() );
		}
	}

	public function test_fields_and_tag_source_choices_link_to_their_setup_guide(): void {
		$this->configure();

		$connection = $this->render_tab( $this->page(), 'connection' );
		self::assertStringContainsString( 'href="' . SettingsSchema::ENGINE_GUIDE . '" target="_blank" rel="noopener noreferrer">Setup guide', $connection );
		self::assertStringContainsString( 'href="' . SettingsSchema::DOCS_BASE . 'setup.md#2-in-the-engine-admin"', $connection );
		self::assertStringContainsString( '(opens in a new tab)', $connection );

		$script = $this->render_tab( $this->page(), 'script' );
		self::assertStringContainsString( 'script-loading.md#which-one-should-i-choose', $script );
		self::assertStringContainsString( 'script-loading.md#set-up-the-edge-rule', $script );
	}

	public function test_connection_tab_never_prints_the_api_key(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );

		$html = $this->render_tab( $this->page(), 'connection' );

		self::assertStringContainsString( 'name="option_page" value="cawp"', $html );
		self::assertStringContainsString( 'nonce-cawp-options', $html );
		self::assertStringContainsString( 'action="https://shop.example.com/wp-admin/options.php"', $html );
		self::assertStringContainsString( 'value="' . self::ENGINE . '"', $html );
		self::assertStringContainsString( 'value="' . self::SITE_KEY . '"', $html );
		self::assertMatchesRegularExpression( '/<input type="password" id="cawp-api_key-new" name="cawp_settings\[api_key_new\]" value=""/', $html );
		self::assertStringContainsString( 'autocomplete="new-password"', $html );
		self::assertStringContainsString( 'name="cawp_settings[api_key_clear]"', $html );
		self::assertStringContainsString( 'Stored encrypted (ab12cd34...)', $html );
		self::assertStringNotContainsString( self::API_KEY, $html );
		self::assertStringNotContainsString( 'Zz_-9', $html );
		self::assertStringContainsString( '<code>/_/e.js</code>', $html );
		self::assertStringContainsString( '<code>__ec</code>', $html );
		self::assertStringContainsString( 'name="action" value="cawp_test_connection"', $html );
		self::assertStringContainsString( 'nonce-cawp_test_connection', $html );
		self::assertStringContainsString( 'nav-tab-active" aria-current="page">Connection', $html );
	}

	public function test_secret_from_constant_has_no_input(): void {
		$this->constants[ Options::API_KEY_CONSTANT ] = self::API_KEY;
		$this->configure();

		$html = $this->render_tab( $this->page(), 'connection' );

		self::assertStringContainsString( 'Set in wp-config.php (ab12cd34...)', $html );
		self::assertStringNotContainsString( 'api_key_new', $html );
		self::assertStringNotContainsString( 'api_key_clear', $html );
		self::assertStringNotContainsString( self::API_KEY, $html );
	}

	public function test_script_tab_offers_proxy_only_with_the_capability(): void {
		$this->configure( false );
		$html = $this->render_tab( $this->page(), 'script' );

		self::assertStringContainsString( 'value="direct" checked=\'checked\'', $html );
		self::assertStringContainsString( 'value="edge"', $html );
		self::assertStringNotContainsString( 'value="proxy"', $html );
		self::assertStringContainsString( 'offered once Test connection finds an engine with the proxy capability', $html );
		self::assertStringContainsString( 'privacy signals are set in the engine', $html );
		self::assertStringContainsString( 'Route /_/e.js and /_/e', $html );

		WpStub::reset();
		$this->configure( true );
		$this->options()->set_proxy_secret( self::PROXY_KEY );
		$html = $this->render_tab( $this->page(), 'script' );

		self::assertStringContainsString( 'value="proxy"', $html );
		self::assertStringContainsString( 'name="cawp_settings[proxy_secret_new]" value=""', $html );
		self::assertStringNotContainsString( self::PROXY_KEY, $html );
	}

	public function test_snippet_when_the_tag_is_not_printed(): void {
		$options = $this->configure();
		$html    = $this->render_tab( $this->page(), 'script' );
		self::assertStringContainsString( '<div class="cawp-snippet" hidden>', $html );

		$options->update( array( 'print_tag' => '0' ) );
		$html = $this->render_tab( $this->page(), 'script' );

		self::assertStringContainsString( '<div class="cawp-snippet">', $html );
		self::assertStringContainsString( '&lt;script defer src=&quot;https://engine.example.com/_/e.js?k=' . self::SITE_KEY . '&quot;&gt;&lt;/script&gt;', $html );
		self::assertStringNotContainsString( '<script defer', $html );
	}

	public function test_snippet_origin_follows_the_tag_source(): void {
		$options = $this->configure();
		self::assertSame( '<script defer src="https://engine.example.com/_/e.js?k=' . self::SITE_KEY . '"></script>', SettingsPage::snippet( $options, 'https://shop.example.com/' ) );

		$options->update( array( 'tag_source' => 'edge' ) );
		self::assertSame( '<script defer src="https://shop.example.com/_/e.js?k=' . self::SITE_KEY . '"></script>', SettingsPage::snippet( $options, 'https://Shop.Example.com/blog/' ) );
		self::assertSame( '<script defer src="https://shop.example.com:8443/_/e.js?k=' . self::SITE_KEY . '"></script>', SettingsPage::snippet( $options, 'https://shop.example.com:8443/' ) );

		self::assertSame( '', SettingsPage::snippet( $this->options( 'x' . self::MATERIAL ), '' ) );
		$options->update( array( 'site_key' => '' ) );
		self::assertSame( '', SettingsPage::snippet( $options, 'https://shop.example.com/' ) );
	}

	public function test_store_privacy_and_status_tabs(): void {
		$this->configure();

		$store = $this->render_tab( $this->page(), 'store' );
		self::assertStringContainsString( 'WooCommerce is not active', $store );
		self::assertStringContainsString( 'name="cawp_settings[line_items]" value="0"', $store );
		self::assertStringContainsString( 'id="cawp-coupon_codes" name="cawp_settings[coupon_codes]" value="1" checked=\'checked\'', $store );
		self::assertStringContainsString( 'value="on-hold"', $store );
		self::assertStringNotContainsString( 'engine_url', $store );

		$privacy = $this->render_tab( $this->page(), 'privacy' );
		self::assertStringContainsString( '<input type="hidden" name="cawp_settings[remove_data]" value="0">', $privacy );
		self::assertStringContainsString( 'id="cawp-remove_data" name="cawp_settings[remove_data]" value="1" checked=\'checked\'', $privacy );
		self::assertStringContainsString( 'options-privacy.php?tab=policyguide', $privacy );

		$plugin = $this->plugin();
		$plugin->provide_queue_figures( self::figures( new QueueStats( array( 'due' => 4 ), $this->clock->now() - 60 ) ) );
		$status = $this->render_tab( $this->page( $plugin ), 'status' );
		self::assertStringContainsString( 'class="widefat striped cawp-status"', $status );
		self::assertStringContainsString( '4 waiting, 0 sent, 0 failed, 0 skipped', $status );
		self::assertStringContainsString( 'name="cawp_settings[debug_log]"', $status );
		self::assertStringContainsString( 'name="tab" value="status"', $status );
	}

	private static function control( ?array $last_test ): QueueControl {
		return new class( $last_test ) implements QueueControl {
			public int $probes = 0;
			public function __construct( private ?array $last ) {
			}
			public function retry_failed(): int {
				return 0;
			}
			public function resume(): void {
			}
			public function probe(): bool {
				++$this->probes;
				return true;
			}
			public function last_test(): ?array {
				return $this->last;
			}
		};
	}

	public function test_test_connection_with_a_passing_api_key_probes_a_paused_queue(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );
		$plugin  = $this->plugin();
		$control = self::control( null );
		$plugin->provide_queue_control( $control );
		$this->transport->answers = array( self::answer( 200, self::discovery_body() ), self::answer( 200, '{"openapi":"3.1.0"}' ) );
		$this->page( $plugin )->test_connection();
		self::assertSame( 1, $control->probes, 'a passing key check resumes a paused queue' );

		$this->transport->answers = array( self::answer( 200, self::discovery_body() ), self::answer( 404, '{}' ) );
		$this->page( $plugin )->test_connection();
		self::assertSame( 1, $control->probes, 'a refused key leaves the queue alone' );
	}

	public function test_status_tab_offers_send_test_and_retry_failed_with_their_nonces(): void {
		$this->configure();
		$plugin = $this->plugin();
		$plugin->provide_queue_figures( self::figures( new QueueStats( array( 'failed' => 2 ) ) ) );
		$plugin->provide_queue_control( self::control( array( 'code' => '401', 'at' => $this->clock->now() - 120 ) ) );
		$status = $this->render_tab( $this->page( $plugin ), 'status' );
		foreach ( array( 'cawp_send_test' => 'Send test', 'cawp_retry_failed' => 'Retry failed' ) as $action => $label ) {
			self::assertMatchesRegularExpression(
				'#<form method="post" action="[^"]*admin-post\.php" class="cawp-queue-action"><input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="_wpnonce" value="nonce-' . $action . '">.*?value="' . $label . '">\</form>#s',
				$status
			);
		}
		self::assertStringContainsString( 'Last send test', $status );
		self::assertStringContainsString( 'Failed (401), 2 minutes ago', $status );
		self::assertStringNotContainsString( 'notice-', $status, 'no result notice without a result code' );
	}

	public function test_status_tab_without_a_queue_has_no_queue_buttons(): void {
		$this->configure();
		$status = $this->render_tab( $this->page(), 'status' );
		self::assertStringNotContainsString( 'cawp_send_test', $status );
		self::assertStringNotContainsString( 'cawp_retry_failed', $status );
		self::assertStringContainsString( 'No order queue', $status );
	}

	public function test_status_tab_shows_the_button_result(): void {
		$this->configure();
		$plugin = $this->plugin();
		$plugin->provide_queue_control( self::control( null ) );
		$_GET[ QueueControl::RESULT_ARG ] = 'retried_3';
		$status                          = $this->render_tab( $this->page( $plugin ), 'status' );
		self::assertStringContainsString( '<div class="notice notice-success inline" role="status"><p>3 failed entries are back in the queue.</p></div>', $status );
		self::assertStringContainsString( 'Not run yet.', $status );
		$_GET[ QueueControl::RESULT_ARG ] = '<script>';
		self::assertStringNotContainsString( 'notice-', $this->render_tab( $this->page( $plugin ), 'status' ) );
	}

	/**
	 * @return iterable<string, array{0: string, 1: string, 2: string}>
	 */
	public static function queue_results(): iterable {
		yield 'test passed' => array( 'test_ok', 'success', 'Send test passed' );
		yield 'test failed' => array( 'test_failed', 'error', 'Send test failed' );
		yield 'not ready' => array( 'not_ready', 'error', 'not ready' );
		yield 'one retried' => array( 'retried_1', 'success', '1 failed entry is back' );
		yield 'none retried' => array( 'retried_0', 'info', 'No failed entries' );
		yield 'unknown' => array( 'retried_x', 'info', '' );
		yield 'trailing newline' => array( "retried_2\n", 'info', '' );
		yield 'empty' => array( '', 'info', '' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'queue_results' )]
	public function test_queue_result_messages( string $code, string $type, string $text ): void {
		$message = SettingsPage::queue_result_message( $code );
		self::assertSame( $type, $message['type'] );
		if ( '' === $text ) {
			self::assertSame( '', $message['text'] );
		} else {
			self::assertStringContainsString( $text, $message['text'] );
		}
	}

	public function test_roles_keep_unknown_stored_slugs(): void {
		$options = $this->configure();
		$options->update( array( 'excluded_roles' => array( 'shop_manager', 'author' ) ) );

		$html = $this->render_tab( $this->page(), 'script' );

		self::assertStringContainsString( '<input type="hidden" name="cawp_settings[excluded_roles][]" value="">', $html );
		self::assertStringContainsString( 'value="author" checked=\'checked\'', $html );
		self::assertStringContainsString( 'value="shop_manager" checked=\'checked\'', $html );
		self::assertMatchesRegularExpression( '/value="administrator">/', $html );
	}

	public function test_unknown_tab_falls_back_to_connection(): void {
		$html = $this->render_tab( $this->page(), '"><b>' );

		self::assertStringContainsString( 'nav-tab-active" aria-current="page">Connection', $html );
		self::assertStringNotContainsString( '"><b>', $html );
		self::assertStringContainsString( 'nav-tab-active" aria-current="page">Script', $this->render_tab( $this->page(), 'SCRIPT' ) );
	}

	public function test_secret_never_appears_on_any_tab(): void {
		$options = $this->configure( true );
		$options->set_api_key( self::API_KEY );
		$options->set_proxy_secret( self::PROXY_KEY );
		$options->update( array( 'tag_source' => 'proxy' ) );
		WpStub::$transients[ ConnectionCheck::TRANSIENT ] = array(
			'at'        => 1,
			'discovery' => array(
				'status' => 'ok',
				'code'   => '',
				'http'   => 200,
			),
			'api_key'   => array(
				'status' => 'ok',
				'code'   => '',
				'http'   => 200,
			),
			'proxy'     => array(
				'status' => 'error',
				'code'   => 'denied',
				'http'   => 403,
			),
		);

		foreach ( SettingsSchema::TABS as $tab ) {
			$html = $this->render_tab( $this->page(), $tab );
			self::assertStringNotContainsString( self::API_KEY, $html, $tab );
			self::assertStringNotContainsString( self::PROXY_KEY, $html, $tab );
			self::assertStringNotContainsString( substr( self::API_KEY, 9, 20 ), $html, $tab );
			self::assertStringNotContainsString( substr( self::PROXY_KEY, 0, 20 ), $html, $tab );
		}
	}

	public function test_last_check_is_shown_on_the_connection_tab(): void {
		$this->configure();
		WpStub::$transients[ ConnectionCheck::TRANSIENT ] = array(
			'at'        => $this->clock->now() - 120,
			'discovery' => array(
				'status' => 'ok',
				'code'   => '',
				'http'   => 200,
			),
			'api_key'   => array(
				'status' => 'error',
				'code'   => 'rejected',
				'http'   => 404,
			),
			'proxy'     => array(
				'status' => 'skipped',
				'code'   => 'no_capability',
				'http'   => 0,
			),
		);

		$html = $this->render_tab( $this->page(), 'connection' );

		self::assertStringContainsString( 'The engine does not know this API key', $html );
		self::assertStringContainsString( '2 minutes ago', $html );
		self::assertStringContainsString( 'cawp-level-error', $html );
	}

	public function test_sanitize_stores_secrets_and_reports(): void {
		$options = $this->configure();
		$page    = $this->page();

		$clean = $page->sanitize(
			array(
				'site_id'     => 'shop-1',
				'site_key'    => 'NOT A KEY',
				'api_key_new' => self::API_KEY,
			)
		);

		self::assertSame( 'shop-1', $clean['site_id'] );
		self::assertSame( self::SITE_KEY, $clean['site_key'] );
		self::assertSame( array_keys( Options::schema() ), array_keys( $clean ) );
		self::assertSame( self::API_KEY, $options->api_key() );
		self::assertSame( array( 'cawp_error_site_key', 'cawp_api_key_saved' ), array_column( $this->reports, 0 ) );
		self::assertSame( array( 'error', 'success' ), array_column( $this->reports, 2 ) );
		self::assertStringNotContainsString( 'NOT A KEY', (string) json_encode( $this->reports ) );
		self::assertNotNull( $options->contract(), 'same engine: the discovery answer stays' );
	}

	public function test_engine_change_forgets_the_discovery_once(): void {
		$options = $this->configure( true );
		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, $this->clock->now() );
		$page = $this->page();

		$first = $page->sanitize( array( 'engine_url' => 'https://other.example.com' ) );
		// WordPress runs the callback twice when the option is new (update_option, then add_option).
		$page->sanitize( $first );

		self::assertSame( 'https://other.example.com', $first['engine_url'] );
		self::assertArrayNotHasKey( Options::CONTRACT, $this->store->values );
		self::assertArrayNotHasKey( Options::PROXY_CHECK, $this->store->values );
		self::assertSame( array(), WpStub::$deleted, 'option writes go through Options' );
		self::assertSame( array( 'cawp_engine_changed' ), array_column( $this->reports, 0 ) );
		self::assertSame( 'warning', $this->reports[0][2] );
	}

	public function test_first_engine_url_needs_no_forget(): void {
		$page = $this->page();

		$page->sanitize(
			array(
				'engine_url' => self::ENGINE,
				'site_key'   => self::SITE_KEY,
			)
		);

		self::assertArrayNotHasKey( Options::CONTRACT, $this->store->values );
		self::assertSame( array(), $this->reports );
	}

	public function test_sanitize_ignores_garbage(): void {
		$options = $this->configure();
		self::assertSame( $options->all(), $this->page()->sanitize( null ) );
		self::assertSame( array(), $this->reports );
	}

	public function test_test_connection_needs_capability_and_nonce(): void {
		$this->configure();

		WpStub::$caps = array();
		try {
			$this->page()->test_connection();
			self::fail( 'Ran without manage_options.' );
		} catch ( WpDieException $e ) {
			self::assertSame( 403, $e->getCode() );
		}
		self::assertSame( array(), WpStub::$referer_checks );

		WpStub::$caps     = array( 'manage_options' => true );
		WpStub::$nonce_ok = false;
		try {
			$this->page()->test_connection();
			self::fail( 'Ran without a valid nonce.' );
		} catch ( WpDieException $e ) {
			self::assertSame( 403, $e->getCode() );
		}
		self::assertSame( array( SettingsPage::TEST_ACTION ), WpStub::$referer_checks );
		self::assertSame( array(), $this->transport->requests );
		self::assertSame( array(), WpStub::$transients );
	}

	public function test_test_connection_runs_and_keeps_the_result(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );
		$this->transport->answers = array( self::answer( 200, self::discovery_body() ), self::answer( 200, '{"openapi":"3.1.0"}' ) );
		$_POST['tab']             = 'status';

		$url = $this->page()->test_connection();

		self::assertSame( 'https://shop.example.com/wp-admin/options-general.php?page=cawp&tab=status', $url );
		self::assertCount( 2, $this->transport->requests );
		self::assertSame( self::ENGINE . Contract::AGENT_OPENAPI, $this->transport->requests[1]['url'] );
		$stored = ConnectionCheck::clean( WpStub::$transients[ ConnectionCheck::TRANSIENT ] ?? null );
		self::assertNotNull( $stored );
		self::assertSame( 'ok', $stored['api_key']['status'] );
		self::assertSame( $stored, SettingsPage::last_check( $this->clock->now() ) );
		self::assertNull( $stored['retry'] );

		$_POST['tab'] = 'evil';
		$this->transport->answers = array( self::answer( 500 ) );
		self::assertStringEndsWith( 'tab=connection', $this->page()->test_connection() );
	}

	private function pending_check(): void {
		$options = $this->configure( true );
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->set_proxy_secret( self::PROXY_KEY );
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::answer( 403, '{"v":1,"ok":false}' ) );
		$this->page()->test_connection();
		$this->transport->requests = array();
	}

	public function test_pending_proxy_check_shows_progress_with_its_own_nonce(): void {
		$this->pending_check();
		self::assertTrue( ConnectionCheck::is_pending( SettingsPage::last_check( $this->clock->now() ) ) );

		foreach ( array( 'connection', 'status' ) as $tab ) {
			$html = $this->render_tab( $this->page(), $tab );
			self::assertStringContainsString( 'class="cawp-progress" role="status" aria-live="polite"', $html, $tab );
			self::assertStringContainsString( 'data-cawp-recheck="https://shop.example.com/wp-admin/admin-ajax.php?action=cawp_proxy_recheck"', $html );
			self::assertStringContainsString( 'data-cawp-nonce="nonce-cawp_proxy_recheck"', $html );
			self::assertStringContainsString( 'data-cawp-wait="5"', $html );
			self::assertStringContainsString( '1 check so far, at most 75 seconds left', $html );
			self::assertStringContainsString( '<noscript>', $html );
			self::assertStringNotContainsString( self::PROXY_KEY, $html );
		}

		$this->clock->advance( 200 );
		$html = $this->render_tab( $this->page(), 'connection' );
		self::assertStringNotContainsString( 'cawp-progress', $html, 'An abandoned retry is shown as final.' );
		self::assertStringContainsString( 'refused the proxy secret', $html );
	}

	public function test_proxy_recheck_needs_capability_and_nonce(): void {
		$this->pending_check();

		WpStub::$caps = array();
		try {
			$this->page()->proxy_recheck();
			self::fail( 'Ran without manage_options.' );
		} catch ( WpDieException $e ) {
			self::assertSame( 403, $e->getCode() );
		}

		WpStub::$caps           = array( 'manage_options' => true );
		WpStub::$nonce_ok       = false;
		WpStub::$referer_checks = array();
		try {
			$this->page()->proxy_recheck();
			self::fail( 'Ran without a valid nonce.' );
		} catch ( WpDieException $e ) {
			self::assertSame( 403, $e->getCode() );
		}
		self::assertSame( array( SettingsPage::RECHECK_ACTION ), WpStub::$referer_checks );
		self::assertSame( array(), $this->transport->requests );
	}

	public function test_proxy_recheck_repeats_until_the_engine_confirms(): void {
		$this->pending_check();
		$page = $this->page();

		$this->clock->advance( 1 );
		$wait = $page->proxy_recheck();
		self::assertFalse( $wait['done'] );
		self::assertSame( 4, $wait['wait'] );
		self::assertSame( array(), $this->transport->requests, 'The server keeps the pause.' );

		$this->clock->advance( 4 );
		$this->transport->answers = array( self::answer( 403, '{"v":1,"ok":false}' ) );
		$still                    = $page->proxy_recheck();
		self::assertFalse( $still['done'] );
		self::assertSame( 'warning', $still['level'] );
		self::assertStringContainsString( '2 checks so far', $still['progress'] );
		self::assertSame( 5, $still['wait'] );

		$this->clock->advance( 5 );
		$this->transport->answers = array( self::answer( 200, '{"v":1,"ok":true}' ) );
		$done                     = $page->proxy_recheck();

		self::assertTrue( $done['done'] );
		self::assertSame( 'ok', $done['level'] );
		self::assertStringContainsString( 'belongs to this site key', $done['message'] );
		self::assertSame( '', $done['progress'] );
		self::assertCount( 2, $this->transport->requests );
		self::assertSame( self::PROXY_KEY, $this->transport->requests[1]['args']['headers'][ Contract::HEADER_PROXY_KEY ] );
		self::assertFalse( ConnectionCheck::is_pending( SettingsPage::last_check( $this->clock->now() ) ) );
		self::assertSame( Options::TAG_PROXY, $this->options()->effective_tag_source() );
		self::assertStringNotContainsString( self::PROXY_KEY, (string) json_encode( array( $wait, $still, $done ) ) );

		self::assertTrue( $page->proxy_recheck()['done'] );
		self::assertCount( 2, $this->transport->requests );
	}

	public function test_proxy_recheck_without_a_test(): void {
		self::assertTrue( $this->page()->proxy_recheck()['done'] );
		self::assertSame( array(), $this->transport->requests );
	}

	public function test_stored_proxy_choice_without_capability_is_shown_disabled(): void {
		$options = $this->configure( true );
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->save_contract( self::contract( false ), 3 );

		$html = $this->render_tab( $this->page(), 'script' );

		self::assertStringContainsString( 'value="direct" checked=\'checked\'', $html );
		self::assertStringNotContainsString( 'value="proxy"', $html );
		self::assertStringContainsString( '<input type="radio" disabled> This site, through WordPress', $html );
		self::assertStringContainsString( 'no proxy capability', $html );
		self::assertStringNotContainsString( 'proxy_secret_new', $html );
	}

	public function test_assets_are_inline_and_only_on_the_own_page(): void {
		$page = $this->page();
		$page->enqueue( 'settings_page_cawp' );
		self::assertSame( array(), WpStub::$inline, 'Nothing before the menu exists.' );

		$page->add_menu();
		$page->enqueue( 'edit.php' );
		self::assertSame( array(), WpStub::$inline );

		$page->enqueue( 'settings_page_cawp' );
		self::assertStringContainsString( 'data-cawp-source', WpStub::$inline['script'] ?? '' );
		self::assertStringContainsString( 'data-cawp-recheck', WpStub::$inline['script'] ?? '' );
		self::assertStringContainsString( '.cawp-settings', WpStub::$inline['style'] ?? '' );
	}

	public function test_action_link(): void {
		$links = $this->page()->action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );

		self::assertSame( '<a href="https://shop.example.com/wp-admin/options-general.php?page=cawp&amp;tab=connection">Settings</a>', $links[0] );
		self::assertCount( 2, $links );
	}
}
