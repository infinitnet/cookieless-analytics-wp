<?php
/**
 * Admin module hooks.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Admin\Boot;
use Infinitnet\CookielessAnalyticsWP\Admin\SettingsPage;
use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;

final class BootTest extends AdminTestCase {

	public function test_is_a_module_listed_in_the_plugin(): void {
		self::assertTrue( is_subclass_of( Boot::class, Module::class ) );

		$plugin = $this->plugin();
		self::assertSame( array( Boot::class ), $plugin->register_modules( array( Boot::class ) ) );
		self::assertInstanceOf( Boot::class, $plugin->module( Boot::class ) );
	}

	public function test_front_end_requests_get_no_hooks(): void {
		WpStub::$is_admin = false;
		$boot             = new Boot();
		$boot->register( $this->plugin() );

		self::assertSame( array(), WpStub::$hooks );
		self::assertNull( $boot->page() );
	}

	public function test_admin_hooks(): void {
		$boot = new Boot();
		$boot->register( $this->plugin() );
		$page = $boot->page();

		self::assertInstanceOf( SettingsPage::class, $page );
		self::assertSame( array( array( $page, 'add_menu' ) ), WpStub::callbacks( 'admin_menu' ) );
		self::assertSame( array( array( $page, 'register_settings' ), array( $boot, 'register_privacy_text' ) ), WpStub::callbacks( 'admin_init' ) );
		self::assertSame( array( array( $page, 'capability' ) ), WpStub::callbacks( 'option_page_capability_cawp' ) );
		self::assertSame( array( array( $page, 'handle_test_connection' ) ), WpStub::callbacks( 'admin_post_cawp_test_connection' ) );
		self::assertSame( array(), WpStub::callbacks( 'admin_post_nopriv_cawp_test_connection' ) );
		self::assertSame( array( array( $page, 'ajax_proxy_recheck' ) ), WpStub::callbacks( 'wp_ajax_cawp_proxy_recheck' ) );
		self::assertSame( array(), WpStub::callbacks( 'wp_ajax_nopriv_cawp_proxy_recheck' ) );
		self::assertSame( array( array( $page, 'enqueue' ) ), WpStub::callbacks( 'admin_enqueue_scripts' ) );
		self::assertSame( array( array( $boot, 'render_notices' ) ), WpStub::callbacks( 'admin_notices' ) );
		self::assertSame( array( array( $page, 'action_links' ) ), WpStub::callbacks( 'plugin_action_links_cookieless-analytics-for-woocommerce/cookieless-analytics-for-woocommerce.php' ) );
	}

	public function test_notices_only_for_managers(): void {
		$boot = new Boot();
		$boot->register( $this->plugin() );

		WpStub::$caps = array();
		self::assertSame( '', self::capture( array( $boot, 'render_notices' ) ) );

		WpStub::$caps = array( 'manage_options' => true );
		$html         = self::capture( array( $boot, 'render_notices' ) );
		self::assertStringContainsString( 'data-cawp-notice="not_configured"', $html );
		self::assertStringContainsString( 'page=cawp&amp;tab=status', $html );
	}

	public function test_notices_on_other_screens_are_errors_only(): void {
		$plugin = $this->plugin();
		$plugin->provide_queue_figures( self::figures( new QueueStats( array( 'due' => 1 ), null, '404', null, true ) ) );
		$boot = new Boot();
		$boot->register( $plugin );
		WpStub::$screen = 'edit-post';
		WpStub::$home   = 'http://shop.example.com/';

		$html = self::capture( array( $boot, 'render_notices' ) );

		self::assertStringContainsString( 'data-cawp-notice="queue_paused"', $html );
		self::assertStringNotContainsString( 'not_configured', $html );
		self::assertStringNotContainsString( 'not_https', $html );

		WpStub::$screen = 'plugins';
		$html           = self::capture( array( $boot, 'render_notices' ) );
		self::assertStringContainsString( 'data-cawp-notice="not_https"', $html );
	}

	public function test_privacy_text_uses_the_engine_host(): void {
		$this->configure();
		$boot = new Boot();
		$boot->register( $this->plugin() );

		$boot->register_privacy_text();

		self::assertCount( 1, WpStub::$privacy );
		self::assertStringContainsString( 'engine.example.com', WpStub::$privacy[0][1] );
	}

	public function test_privacy_text_in_proxy_mode_does_not_decrypt_the_proxy_secret(): void {
		// The text is registered on every admin request (WordPress compares it on each one), so it reads only
		// whether a secret is stored. A plugin whose key material cannot open the stored secret proves that no
		// decryption happens for the text.
		$options = $this->configure( true );
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->set_proxy_secret( self::PROXY_KEY );
		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, $this->clock->now() );
		self::assertSame( Options::TAG_PROXY, $options->effective_tag_source() );

		$boot = new Boot();
		$boot->register( new Plugin( $this->options( str_repeat( 'z', 64 ) ), $this->clock, $this->http() ) );
		$boot->register_privacy_text();
		self::assertStringContainsString( 'to our WordPress server', WpStub::$privacy[0][1] );

		$options->clear_proxy_secret();
		WpStub::$privacy = array();
		$boot->register_privacy_text();
		self::assertStringNotContainsString( 'to our WordPress server', WpStub::$privacy[0][1], 'no secret stored: no proxy paragraph' );
	}
}
