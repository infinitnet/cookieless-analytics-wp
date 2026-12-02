<?php
/**
 * The page events module through its hook callbacks, one request at a time.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend\FrontendFixture;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\Boot;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\CartSnapshot;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\PageContext;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SessionQueue;
use PHPUnit\Framework\TestCase;

final class BootTest extends TestCase {

	private const NOW = 1800000000;

	private Plugin $plugin;

	private FakeShop $shop;

	private ArraySession $session;

	private Boot $boot;

	private bool $delivers = true;

	/** @var array<string, string> Code added to the footer block by id. */
	private array $codes = array();

	protected function setUp(): void {
		PageStub::load();
		$this->start();
	}

	/**
	 * A new request on the same session and settings.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private function start( array $settings = array(), ?ArraySession $session = null ): void {
		$this->plugin  = FrontendFixture::configured( $settings );
		$this->session = $session ?? new ArraySession();
		$this->shop    = new FakeShop( $this->session );
		$this->shop->add_product( new FakeProduct( 12, 'Mug', 'MUG-1', 'simple', 0, 9.5 ), 'Kitchen' );
		$this->shop->add_product( new FakeProduct( 20, 'Shirt', 'SH', 'variable', 0, 15.0 ), 'Clothing' );
		$this->shop->add_product( new FakeProduct( 21, 'Shirt - Red', 'SH-R', 'variation', 20, 15.0 ) );
		$this->codes = array();
		$this->boot  = new Boot();
		$this->boot->hooks(
			$this->plugin,
			$this->shop,
			fn(): bool => $this->delivers,
			function ( string $id, string $js ): bool {
				$this->codes[ $id ] = $js;
				return true;
			},
			CAWP_TESTS_PLUGIN_DIR . '/assets/front/shop.js'
		);
	}

	/**
	 * Loads a cart from the session: what WooCommerce does early in every request.
	 *
	 * @param array<string, array{0: int, 1: int, 2: int}> $lines   Lines.
	 * @param list<string>                                 $coupons Coupons.
	 */
	private function load_cart( array $lines, array $coupons = array() ): void {
		$cart             = FakeCart::of( $lines, $coupons );
		$this->shop->cart = CartSnapshot::from_cart( $cart );
		$this->boot->cart_loaded( $cart );
	}

	/**
	 * Changes the cart during the request.
	 */
	private function change_cart( array $lines, array $coupons = array() ): void {
		$this->shop->cart = CartSnapshot::from_cart( FakeCart::of( $lines, $coupons ) );
	}

	/**
	 * Page queue entries as `name|first_navigation`.
	 *
	 * @return list<string>
	 */
	private function pushed(): array {
		return array_map( static fn( array $e ): string => $e['name'] . '|' . ( $e['first_navigation'] ? 1 : 0 ), $this->plugin->page_queue()->entries() );
	}

	/**
	 * Names waiting in the session queue.
	 *
	 * @return list<string>
	 */
	private function waiting(): array {
		return array_column( SessionQueue::clean( $this->session->get( SessionQueue::KEY ), self::NOW ), 'n' );
	}

	/**
	 * A full page render: template_redirect, wp_footer, then the end of the request.
	 */
	private function render(): void {
		$this->boot->before_page();
		$this->boot->footer();
		$this->boot->shutdown();
	}

	public function test_hooks(): void {
		$hooks = ( new Boot() )->hooks( $this->plugin, $this->shop );
		$table = array_map( static fn( array $h ): string => $h[0] . '@' . $h[2] . '/' . $h[3], $hooks );
		self::assertSame(
			array(
				'woocommerce_cart_loaded_from_session@100/1',
				'woocommerce_cart_emptied@10/0',
				'template_redirect@20/0',
				'wp_footer@10/0',
				'shutdown@10/0',
				'wc_ajax_cawp_sync@10/0',
			),
			$table
		);
		self::assertLessThan( \Infinitnet\CookielessAnalyticsWP\Frontend\FooterQueue::PRIORITY, $hooks[3][2], 'pushed before the footer block prints' );
		self::assertLessThan( 20, $hooks[4][2], 'queued before WooCommerce saves the session' );
		self::assertGreaterThan( 0, $hooks[4][2], 'after WooCommerce set its cart cookies' );
	}

	public function test_register_adds_the_actions(): void {
		( new Boot() )->register( $this->plugin );
		self::assertCount( 6, PageStub::$hooks );
		self::assertSame( 'woocommerce_cart_loaded_from_session', PageStub::$hooks[0][0] );
	}

	public function test_product_page_is_cacheable_and_sends_view_item(): void {
		$this->shop->page = new PageContext( PageContext::PRODUCT, 12 );
		$this->load_cart( array() );
		$this->render();
		self::assertSame( array( 'view_item|1' ), $this->pushed() );
		self::assertSame( 0, $this->shop->nocache_calls, 'no visitor data: the page stays cacheable' );
		self::assertFalse( $this->boot->is_private() );
		self::assertStringContainsString( '"l":0,"e":1}', $this->codes['shop'] );
	}

	public function test_page_without_store_context_still_gets_the_code(): void {
		$this->render();
		self::assertSame( array(), $this->pushed() );
		self::assertArrayHasKey( 'shop', $this->codes );
		self::assertSame( 0, $this->shop->nocache_calls );
	}

	public function test_form_add_on_the_product_page_is_sent_by_that_page(): void {
		$this->shop->page = new PageContext( PageContext::PRODUCT, 20 );
		$this->load_cart( array() );
		// WooCommerce's form handler adds at wp_loaded, before template_redirect.
		$this->change_cart( array( 'k1' => array( 20, 21, 2 ) ) );
		$this->render();
		self::assertSame( 1, $this->shop->nocache_calls );
		self::assertTrue( $this->boot->is_private() );
		self::assertSame( array( 'add_to_cart|0', 'view_item|1' ), $this->pushed() );
		$add = $this->plugin->page_queue()->entries()[0]['props'];
		self::assertSame( array( 'id' => 20, 'variant' => 21, 'sku' => 'SH-R', 'name' => 'Shirt - Red', 'qty' => 2, 'price' => 15.0, 'cur' => 'EUR', 'cat' => 'Clothing' ), $add );
		self::assertSame( array(), $this->waiting(), 'nothing is queued twice' );
	}

	public function test_headers_already_sent_keeps_cart_events_for_later(): void {
		$this->shop->page         = new PageContext( PageContext::PRODUCT, 12 );
		$this->shop->headers_open = false;
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( array( 'view_item|1' ), $this->pushed(), 'no visitor data in a response that may be cached' );
		self::assertSame( array( 'add_to_cart' ), $this->waiting() );
	}

	public function test_add_with_redirect_is_delivered_by_the_next_page(): void {
		// Request 1: form post, add, redirect: no template, no footer.
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->shutdown();
		$this->session->save();
		self::assertSame( array( 'add_to_cart' ), $this->waiting() );

		// Request 2: the cart page.
		$this->start( array(), $this->session );
		$this->shop->page = new PageContext( PageContext::CART );
		$this->load_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->shop->value = 9.5;
		$this->render();
		self::assertSame( 1, $this->shop->nocache_calls );
		self::assertSame( array( 'add_to_cart|0', 'view_cart|1' ), $this->pushed() );
		self::assertSame( array( 'lines' => 1, 'units' => 1, 'value' => 9.5, 'cur' => 'EUR', 'coupon' => false ), $this->plugin->page_queue()->entries()[1]['props'] );
		self::assertSame( array(), $this->waiting(), 'handed out once' );
		self::assertArrayNotHasKey( SessionQueue::KEY, $this->session->stored, 'the removal is stored at the end of the request' );
		self::assertStringContainsString( '"l":1,"e":1}', $this->codes['shop'], 'the cart page syncs the session id after load' );

		// Request 3: a reload of the cart page finds nothing left.
		$this->start( array(), $this->session );
		$this->shop->page = new PageContext( PageContext::CART );
		$this->load_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( array( 'view_cart|1' ), $this->pushed() );
	}

	public function test_cart_page_fetched_by_the_classic_cart_script_leaves_events_for_the_sync_call(): void {
		// Request 1: an add from the list; the event waits in the session queue.
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->shutdown();
		$this->session->save();

		// Request 2: "Update cart" through cart.js: the cart page is fetched with jQuery AJAX, quantity 1 to 3. Only the
		// cart form of the answer is kept, so nothing printed in its footer would run.
		$this->start( array(), $this->session );
		$this->shop->page     = new PageContext( PageContext::CART );
		$this->shop->document = false;
		$this->load_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->change_cart( array( 'k1' => array( 12, 0, 3 ) ) );
		$this->render();
		self::assertSame( array( 'view_cart|1' ), $this->pushed(), 'no cart event in an answer whose footer never runs' );
		self::assertSame( array( 'add_to_cart', 'add_to_cart' ), $this->waiting(), 'the waiting add stays and the update joins it' );
		$entries = SessionQueue::clean( $this->session->get( SessionQueue::KEY ), self::NOW );
		self::assertSame( 2, $entries[1]['p']['qty'] );
		self::assertSame( 1, $this->shop->nocache_calls, 'the cart page itself stays private' );
	}

	public function test_product_page_fetched_by_a_script_is_not_made_private_for_cart_events(): void {
		$this->shop->page     = new PageContext( PageContext::PRODUCT, 12 );
		$this->shop->document = false;
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( 0, $this->shop->nocache_calls );
		self::assertFalse( $this->boot->is_private() );
		self::assertSame( array( 'view_item|1' ), $this->pushed() );
		self::assertSame( array( 'add_to_cart' ), $this->waiting() );
	}

	/**
	 * @return iterable<string, array{0: array<string, string>, 1: bool}>
	 */
	public static function documents(): iterable {
		yield 'navigation' => array( array( 'HTTP_SEC_FETCH_DEST' => 'document' ), true );
		yield 'no fetch metadata' => array( array(), true );
		yield 'iframe' => array( array( 'HTTP_SEC_FETCH_DEST' => 'iframe' ), true );
		yield 'jQuery AJAX' => array( array( 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest' ), false );
		yield 'jQuery AJAX, lower case' => array( array( 'HTTP_X_REQUESTED_WITH' => 'xmlhttprequest', 'HTTP_SEC_FETCH_DEST' => 'document' ), false );
		yield 'fetch' => array( array( 'HTTP_SEC_FETCH_DEST' => 'empty' ), false );
		yield 'other requester' => array( array( 'HTTP_X_REQUESTED_WITH' => 'com.example.app' ), true );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'documents' )]
	public function test_document_request_rule( array $server, bool $document ): void {
		self::assertSame( $document, \Infinitnet\CookielessAnalyticsWP\Woo\Page\WcShop::is_document_request( $server ) );
	}

	public function test_ajax_and_store_api_changes_go_to_the_session_queue(): void {
		$this->load_cart( array( 'k1' => array( 12, 0, 3 ), 'k2' => array( 20, 21, 1 ) ), array( 'old' ) );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ), array( 'new' ) );
		$this->shop->coupon_types = array( 'new' => 'percent' );
		$this->boot->shutdown();
		self::assertSame( 1, $this->session->commits, 'the end of the request stores the record' );
		self::assertCount( 4, $this->session->stored[ SessionQueue::KEY ] );
		self::assertSame( array( 'remove_from_cart', 'remove_from_cart', 'apply_coupon', 'remove_coupon' ), $this->waiting() );
		$entries = SessionQueue::clean( $this->session->get( SessionQueue::KEY ), self::NOW );
		self::assertSame( 2, $entries[0]['p']['qty'] );
		self::assertSame( array( 'coupon' => 'new', 'type' => 'percent' ), $entries[2]['p'] );
		self::assertSame( array(), $this->pushed(), 'a request without a page pushes nothing to a page' );
	}

	public function test_coupon_codes_setting(): void {
		$this->start( array( 'coupon_codes' => false ) );
		$this->load_cart( array() );
		$this->change_cart( array(), array( 'personal-code' ) );
		$this->boot->shutdown();
		$entries = SessionQueue::clean( $this->session->get( SessionQueue::KEY ), self::NOW );
		self::assertArrayNotHasKey( 'coupon', $entries[0]['p'] );
	}

	public function test_emptied_cart_after_an_order_gives_nothing(): void {
		$this->load_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->cart_emptied();
		$this->change_cart( array() );
		$this->boot->shutdown();
		self::assertSame( array(), $this->waiting() );
	}

	public function test_no_snapshot_no_events(): void {
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->shutdown();
		self::assertSame( array(), $this->waiting() );
	}

	public function test_no_session_no_queue(): void {
		$this->session->exists = false;
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->shutdown();
		self::assertSame( array(), $this->session->data, 'no session is started' );
	}

	public function test_visitor_who_objected_gets_no_queue(): void {
		$this->session->set( Attribution::KEY, ( new Attribution() )->with_objection( false, false, self::NOW )->to_array() );
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->shutdown();
		self::assertSame( array(), $this->waiting() );
	}

	public function test_visitor_who_objected_gets_no_cart_events_on_the_page(): void {
		$this->session->set( Attribution::KEY, ( new Attribution() )->with_objection( false, false, self::NOW )->to_array() );
		$this->shop->page = new PageContext( PageContext::PRODUCT, 12 );
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( array( 'view_item|1' ), $this->pushed() );
	}

	public function test_excluded_role_gets_nothing(): void {
		$this->shop->roles = array( 'shop_manager' );
		$this->shop->page  = new PageContext( PageContext::PRODUCT, 12 );
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( array(), $this->pushed() );
		self::assertSame( array(), $this->codes );
		self::assertSame( array(), $this->waiting() );
		self::assertFalse( $this->boot->counted() );
	}

	public function test_other_roles_are_counted(): void {
		$this->shop->roles = array( 'customer' );
		self::assertTrue( $this->boot->counted() );
	}

	public function test_not_configured_gets_nothing(): void {
		$this->plugin = FrontendFixture::plugin();
		$this->boot   = new Boot();
		$this->boot->hooks( $this->plugin, $this->shop, fn(): bool => true, fn(): bool => true, CAWP_TESTS_PLUGIN_DIR . '/assets/front/shop.js' );
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->shutdown();
		self::assertSame( array(), $this->waiting() );
		self::assertFalse( $this->boot->counted() );
	}

	public function test_cart_events_off(): void {
		$this->start( array( 'send_cart' => false ) );
		$this->shop->page = new PageContext( PageContext::CART );
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( array(), $this->pushed(), 'no view_cart and no add_to_cart' );
		self::assertSame( array(), $this->waiting() );
		self::assertStringContainsString( '"l":1,"e":0}', $this->codes['shop'], 'the session id still reaches the server for orders' );
		self::assertFalse( $this->boot->collects() );
	}

	public function test_checkout_page(): void {
		$this->shop->page  = new PageContext( PageContext::CHECKOUT );
		$this->shop->value = 19.0;
		$this->load_cart( array( 'k1' => array( 12, 0, 2 ) ) );
		$this->render();
		self::assertSame( array( 'begin_checkout|1' ), $this->pushed() );
		self::assertSame( 1, $this->shop->nocache_calls );
	}

	public function test_cart_page_whose_headers_were_sent_prints_no_cart_data(): void {
		$this->shop->page         = new PageContext( PageContext::CART );
		$this->shop->headers_open = false;
		$this->load_cart( array( 'k1' => array( 12, 0, 2 ) ) );
		$this->render();
		self::assertSame( array(), $this->pushed() );
	}

	public function test_page_without_footer_queue_keeps_everything_in_the_session(): void {
		$this->delivers   = false;
		$this->shop->page = new PageContext( PageContext::PRODUCT, 12 );
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( array(), $this->pushed() );
		self::assertSame( array(), $this->codes );
		self::assertSame( 0, $this->shop->nocache_calls );
		self::assertSame( array( 'add_to_cart' ), $this->waiting(), 'a later page that prints the queue sends it' );
	}

	public function test_admin_cron_and_other_rest_requests_derive_nothing(): void {
		$this->shop->request_allowed = false;
		$this->load_cart( array() );
		$this->change_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->boot->shutdown();
		self::assertSame( array(), $this->waiting() );
	}

	public function test_full_page_queue_leaves_the_rest_in_the_session(): void {
		for ( $i = 0; $i < 49; $i++ ) {
			$this->plugin->page_queue()->push( 'filler', array() );
		}
		$this->shop->page = new PageContext( PageContext::PRODUCT, 12 );
		$this->load_cart( array() );
		$this->change_cart( array( 'a' => array( 12, 0, 1 ), 'b' => array( 20, 21, 1 ), 'c' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertCount( 50, $this->plugin->page_queue()->entries() );
		self::assertSame( array( 'add_to_cart', 'add_to_cart' ), $this->waiting(), 'what did not fit waits for the next page' );
	}

	public function test_full_page_queue_leaves_session_entries_in_place(): void {
		$queue = new SessionQueue( $this->session );
		$queue->add( array( array( 'add_to_cart', array( 'qty' => 1 ) ), array( 'remove_from_cart', array( 'qty' => 1 ) ) ), self::NOW );
		$this->session->save();
		for ( $i = 0; $i < 49; $i++ ) {
			$this->plugin->page_queue()->push( 'filler', array() );
		}
		$this->shop->page = new PageContext( PageContext::CART );
		$this->load_cart( array() );
		$this->render();
		self::assertSame( array( 'remove_from_cart' ), $this->waiting() );
	}

	public function test_footer_runs_once_and_before_page_is_optional(): void {
		$this->shop->page = new PageContext( PageContext::PRODUCT, 12 );
		$this->load_cart( array() );
		$this->boot->footer();
		$this->boot->footer();
		self::assertSame( array( 'view_item|1' ), $this->pushed() );
	}

	public function test_waiting_entries_make_any_page_private(): void {
		$queue = new SessionQueue( $this->session );
		$queue->add( array( array( 'add_to_cart', array( 'qty' => 1 ) ) ), self::NOW );
		$this->session->save();
		$this->shop->page = new PageContext( PageContext::LIST, 0, PageContext::LIST_SHOP, '', array( 12 ) );
		$this->load_cart( array( 'k1' => array( 12, 0, 1 ) ) );
		$this->render();
		self::assertSame( 1, $this->shop->nocache_calls );
		self::assertSame( array( 'add_to_cart|0', 'view_item_list|1' ), $this->pushed() );
		self::assertSame( array(), $this->waiting() );
	}

	public function test_waiting_entries_without_cart_events_setting_stay(): void {
		$queue = new SessionQueue( $this->session );
		$queue->add( array( array( 'add_to_cart', array( 'qty' => 1 ) ) ), self::NOW );
		$this->session->save();
		$this->start( array( 'send_cart' => false ), $this->session );
		$this->shop->page = new PageContext( PageContext::PRODUCT, 12 );
		$this->render();
		self::assertSame( 0, $this->shop->nocache_calls );
		self::assertSame( array( 'view_item|1' ), $this->pushed() );
	}

	public function test_sync_answers_through_the_endpoint(): void {
		PageStub::$filters = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0';
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
		unset( $_SERVER['HTTP_ORIGIN'] );
		$_GET['_wpnonce'] = 'valid-cawp_sync';
		$this->expectOutputString( '{}' );
		$this->boot->sync();
		self::assertSame( 1, $this->session->commits, 'the visitor record is stored right away' );
		self::assertSame( array( self::NOW, 1 ), $this->session->stored['cawp_rl'] );
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_SEC_FETCH_SITE'], $_GET['_wpnonce'] );
	}

	public function test_sync_without_a_valid_nonce_writes_nothing(): void {
		$_SERVER['REQUEST_METHOD']      = 'POST';
		$_SERVER['HTTP_USER_AGENT']     = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0';
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
		foreach ( array( null, 'wrong', 'valid-other_action' ) as $nonce ) {
			unset( $_GET['_wpnonce'] );
			if ( null !== $nonce ) {
				$_GET['_wpnonce'] = $nonce;
			}
			ob_start();
			$this->boot->sync();
			self::assertSame( '{}', ob_get_clean() );
			self::assertSame( 0, $this->session->commits, 'nothing is stored for ' . var_export( $nonce, true ) );
		}
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_SEC_FETCH_SITE'], $_GET['_wpnonce'] );
	}

	public function test_sync_of_an_excluded_viewer_writes_nothing(): void {
		$this->shop->roles          = array( 'administrator' );
		$_SERVER['REQUEST_METHOD']  = 'POST';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0';
		$this->expectOutputString( '{}' );
		$this->boot->sync();
		self::assertSame( 0, $this->session->commits );
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_USER_AGENT'] );
	}

	public function test_callbacks_before_hooks_do_nothing(): void {
		$boot = new Boot();
		$boot->before_page();
		$boot->footer();
		$boot->shutdown();
		$boot->sync();
		self::assertFalse( $boot->counted() );
		self::assertFalse( $boot->collects() );
		self::assertFalse( $boot->is_private() );
	}
}
