<?php
/**
 * Event names and properties of the store page events.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\CartDiff;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\CartSnapshot;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\PageContext;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\PageEvents;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\ProductData;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\WcShop;
use PHPUnit\Framework\TestCase;

final class PageEventsTest extends TestCase {

	private FakeShop $shop;

	protected function setUp(): void {
		PageStub::load();
		$this->shop = new FakeShop();
		$this->shop->add_product( new FakeProduct( 12, 'Mug &amp; <b>Saucer</b>', 'MUG-1', 'simple', 0, 9.5 ), 'Kitchen' );
		$this->shop->add_product( new FakeProduct( 20, 'Shirt', 'SH', 'variable', 0, 15.0 ), 'Clothing' );
		$this->shop->add_product( new FakeProduct( 21, 'Shirt - Red, L', 'SH-RED-L', 'variation', 20, 17.123456 ) );
		$this->shop->coupon_types = array( 'save10' => 'percent' );
	}

	private function events( ?\Closure $rename = null ): PageEvents {
		return new PageEvents( new ProductData( $this->shop ), $rename ?? static fn( string $event ): string => $event );
	}

	public function test_view_item_of_a_simple_product(): void {
		$event = $this->events()->for_page( new PageContext( PageContext::PRODUCT, 12 ), Options::defaults(), null, 0.0 );
		self::assertSame(
			array(
				'view_item',
				array(
					'id'    => 12,
					'sku'   => 'MUG-1',
					'name'  => 'Mug & Saucer',
					'price' => 9.5,
					'cur'   => 'EUR',
					'cat'   => 'Kitchen',
					'type'  => 'simple',
				),
			),
			$event
		);
	}

	public function test_view_item_of_a_variation_reports_the_parent(): void {
		$event = $this->events()->for_page( new PageContext( PageContext::PRODUCT, 21 ), Options::defaults(), null, 0.0 );
		self::assertSame( 20, $event[1]['id'] );
		self::assertSame( 'Clothing', $event[1]['cat'] );
		self::assertSame( 17.1235, $event[1]['price'] );
	}

	public function test_view_item_of_a_missing_product_is_nothing(): void {
		self::assertNull( $this->events()->for_page( new PageContext( PageContext::PRODUCT, 999 ), Options::defaults(), null, 0.0 ) );
		self::assertNull( $this->events()->for_page( new PageContext( PageContext::PRODUCT, 0 ), Options::defaults(), null, 0.0 ) );
	}

	public function test_view_item_list(): void {
		$ids   = range( 1000, 1040 );
		$event = $this->events()->for_page( new PageContext( PageContext::LIST, 0, PageContext::LIST_CATEGORY, 'mugs', $ids, 2 ), Options::defaults(), null, 0.0 );
		self::assertSame( 'view_item_list', $event[0] );
		self::assertSame( 'category', $event[1]['list'] );
		self::assertSame( 'mugs', $event[1]['list_id'] );
		self::assertSame( 41, $event[1]['count'] );
		self::assertSame( 2, $event[1]['page'] );
		self::assertLessThanOrEqual( 128, strlen( $event[1]['ids'] ) );
		self::assertStringStartsWith( '1000,1001,', $event[1]['ids'] );
		self::assertStringEndsNotWith( ',', $event[1]['ids'] );
	}

	public function test_shop_list_has_no_list_id(): void {
		$event = $this->events()->for_page( new PageContext( PageContext::LIST, 0, PageContext::LIST_SHOP, '', array( 5 ) ), Options::defaults(), null, 0.0 );
		self::assertSame( array( 'list' => 'shop', 'count' => 1, 'page' => 1, 'ids' => '5' ), $event[1] );
	}

	public function test_empty_list_still_counts_as_a_view(): void {
		$event = $this->events()->for_page( new PageContext( PageContext::LIST, 0, PageContext::LIST_SEARCH ), Options::defaults(), null, 0.0 );
		self::assertSame( array( 'list' => 'search', 'count' => 0, 'page' => 1 ), $event[1], 'no search terms are sent' );
	}

	public function test_view_cart_and_begin_checkout_carry_the_cart(): void {
		$cart     = CartSnapshot::from_cart( FakeCart::of( array( 'a' => array( 12, 0, 2 ), 'b' => array( 20, 21, 1 ) ), array( 'save10' ) ) );
		$expected = array( 'lines' => 2, 'units' => 3, 'value' => 36.12, 'cur' => 'EUR', 'coupon' => true );
		self::assertSame( array( 'view_cart', $expected ), $this->events()->for_page( new PageContext( PageContext::CART ), Options::defaults(), $cart, 36.12 ) );
		self::assertSame( array( 'begin_checkout', $expected ), $this->events()->for_page( new PageContext( PageContext::CHECKOUT ), Options::defaults(), $cart, 36.12 ) );
	}

	public function test_empty_cart(): void {
		$view = $this->events()->for_page( new PageContext( PageContext::CART ), Options::defaults(), null, 0.0 );
		self::assertSame( array( 'lines' => 0, 'units' => 0, 'value' => 0.0, 'cur' => 'EUR', 'coupon' => false ), $view[1] );
		self::assertNull( $this->events()->for_page( new PageContext( PageContext::CHECKOUT ), Options::defaults(), new CartSnapshot(), 0.0 ), 'no checkout start with an empty cart' );
		self::assertNull( $this->events()->for_page( new PageContext( PageContext::CHECKOUT ), Options::defaults(), null, 0.0 ) );
	}

	public function test_settings_switch_the_groups_off(): void {
		$cart = CartSnapshot::from_cart( FakeCart::of( array( 'a' => array( 12, 0, 1 ) ) ) );
		$off  = array_merge( Options::defaults(), array( 'send_views' => false, 'send_cart' => false, 'send_checkout' => false ) );
		foreach ( array( new PageContext( PageContext::PRODUCT, 12 ), new PageContext( PageContext::LIST, 0, 'shop' ), new PageContext( PageContext::CART ), new PageContext( PageContext::CHECKOUT ) ) as $page ) {
			self::assertNull( $this->events()->for_page( $page, $off, $cart, 1.0 ), $page->kind );
			self::assertNotNull( $this->events()->for_page( $page, Options::defaults(), $cart, 1.0 ), $page->kind );
		}
		self::assertNull( $this->events()->for_page( new PageContext(), Options::defaults(), $cart, 1.0 ) );
	}

	public function test_cart_changes(): void {
		$changes = array(
			array( 'type' => CartDiff::ADD, 'product' => 20, 'variation' => 21, 'qty' => 2, 'coupon' => '' ),
			array( 'type' => CartDiff::REMOVE, 'product' => 12, 'variation' => 0, 'qty' => 1, 'coupon' => '' ),
			array( 'type' => CartDiff::APPLY_COUPON, 'product' => 0, 'variation' => 0, 'qty' => 0, 'coupon' => 'save10' ),
			array( 'type' => CartDiff::REMOVE_COUPON, 'product' => 0, 'variation' => 0, 'qty' => 0, 'coupon' => 'gone' ),
			array( 'type' => 'unknown', 'product' => 0, 'variation' => 0, 'qty' => 0, 'coupon' => '' ),
		);
		self::assertSame(
			array(
				array( 'add_to_cart', array( 'id' => 20, 'variant' => 21, 'sku' => 'SH-RED-L', 'name' => 'Shirt - Red, L', 'qty' => 2, 'price' => 17.1235, 'cur' => 'EUR', 'cat' => 'Clothing' ) ),
				array( 'remove_from_cart', array( 'id' => 12, 'sku' => 'MUG-1', 'name' => 'Mug & Saucer', 'qty' => 1, 'price' => 9.5, 'cur' => 'EUR', 'cat' => 'Kitchen' ) ),
				array( 'apply_coupon', array( 'coupon' => 'save10', 'type' => 'percent' ) ),
				array( 'remove_coupon', array( 'coupon' => 'gone' ) ),
			),
			$this->events()->for_changes( $changes, true )
		);
		$flags = $this->events()->for_changes( array_slice( $changes, 2, 1 ), false );
		self::assertSame( array( array( 'apply_coupon', array( 'type' => 'percent' ) ) ), $flags, 'without coupon codes as values only the type travels' );
	}

	public function test_cart_line_of_a_deleted_product_keeps_id_and_quantity(): void {
		$events = $this->events()->for_changes( array( array( 'type' => CartDiff::REMOVE, 'product' => 77, 'variation' => 78, 'qty' => 1, 'coupon' => '' ) ), true );
		self::assertSame( array( 'id' => 77, 'variant' => 78, 'qty' => 1, 'cur' => 'EUR' ), $events[0][1] );
	}

	public function test_cart_line_of_a_deleted_variation_falls_back_to_the_parent(): void {
		$events = $this->events()->for_changes( array( array( 'type' => CartDiff::ADD, 'product' => 20, 'variation' => 99, 'qty' => 1, 'coupon' => '' ) ), true );
		self::assertSame( 'Shirt', $events[0][1]['name'] );
		self::assertSame( 99, $events[0][1]['variant'] );
	}

	public function test_no_event_carries_a_revenue_value(): void {
		$cart   = CartSnapshot::from_cart( FakeCart::of( array( 'a' => array( 12, 0, 1 ) ) ) );
		$events = array(
			$this->events()->for_page( new PageContext( PageContext::PRODUCT, 12 ), Options::defaults(), null, 0.0 ),
			$this->events()->for_page( new PageContext( PageContext::CHECKOUT ), Options::defaults(), $cart, 9.5 ),
		);
		foreach ( $this->events()->for_changes( array( array( 'type' => CartDiff::ADD, 'product' => 12, 'variation' => 0, 'qty' => 1, 'coupon' => '' ) ), true ) as $event ) {
			$events[] = $event;
		}
		foreach ( $events as $event ) {
			self::assertArrayNotHasKey( 'val', $event[1] );
			self::assertArrayNotHasKey( 'oid', $event[1] );
		}
	}

	public function test_negative_or_infinite_price_is_left_out(): void {
		$this->shop->add_product( new FakeProduct( 30, 'Odd', '', 'simple', 0, -1.0 ) );
		$this->shop->add_product( new FakeProduct( 31, 'Odder', '', 'simple', 0, INF ) );
		self::assertArrayNotHasKey( 'price', $this->events()->for_page( new PageContext( PageContext::PRODUCT, 30 ), Options::defaults(), null, 0.0 )[1] );
		self::assertArrayNotHasKey( 'price', $this->events()->for_page( new PageContext( PageContext::PRODUCT, 31 ), Options::defaults(), null, 0.0 )[1] );
	}

	public function test_rename_filter(): void {
		$events = $this->events( static fn( string $event ): mixed => 'add_to_cart' === $event ? 'cart_add' : ( 'view_item' === $event ? '_reserved' : 5 ) );
		self::assertSame( 'cart_add', $events->name( PageEvents::ADD_TO_CART ) );
		self::assertSame( 'view_item', $events->name( PageEvents::VIEW_ITEM ), 'a reserved name keeps the default' );
		self::assertSame( 'view_cart', $events->name( PageEvents::VIEW_CART ), 'a non-string keeps the default' );
	}

	public function test_default_rename_asks_the_filter_once_per_name(): void {
		PageStub::$filters['cawp_event_name'] = static fn( string $name, string $event ): string => 'begin_checkout' === $event ? 'checkout_start' : $name;
		$events                               = new PageEvents( new ProductData( $this->shop ) );
		self::assertSame( 'checkout_start', $events->name( PageEvents::BEGIN_CHECKOUT ) );
		self::assertSame( 'checkout_start', $events->name( PageEvents::BEGIN_CHECKOUT ) );
		self::assertSame( 'view_cart', $events->name( PageEvents::VIEW_CART ) );
		self::assertSame( array( 'cawp_event_name', 'cawp_event_name' ), PageStub::$filters_asked );
	}

	public function test_ids_fit_128_characters(): void {
		self::assertSame( '', ProductData::ids( array() ) );
		self::assertSame( '1,2,3', ProductData::ids( array( 1, 2, 3 ) ) );
		$ids = ProductData::ids( array_fill( 0, 40, 1234567 ) );
		self::assertSame( 127, strlen( $ids ), '16 ids of 7 digits and 15 commas' );
	}

	public function test_plain_text(): void {
		self::assertSame( 'Tea & Cake "Deluxe"', ProductData::plain( "  <em>Tea</em> &amp; Cake\n &quot;Deluxe&quot; " ) );
	}

	public function test_taxonomy_lists(): void {
		self::assertSame( array( 'category', 'mugs' ), WcShop::term_list( 'product_cat', 'mugs' ) );
		self::assertSame( array( 'tag', 'gift' ), WcShop::term_list( 'product_tag', 'gift' ) );
		self::assertSame( array( 'brand', 'acme' ), WcShop::term_list( 'product_brand', 'acme' ) );
		self::assertSame( array( 'attribute', 'color:red' ), WcShop::term_list( 'pa_color', 'red' ) );
		self::assertSame( array( 'taxonomy', 'season:summer' ), WcShop::term_list( 'season', 'summer' ) );
	}

	public function test_page_context_values(): void {
		$page = new PageContext( 'weird', -5, 'shop', '', array( '3', 0, -1, 7 ), -2 );
		self::assertSame( PageContext::NONE, $page->kind );
		self::assertSame( 0, $page->product_id );
		self::assertSame( array( 3, 7 ), $page->ids );
		self::assertSame( 1, $page->page );
		self::assertTrue( ( new PageContext( PageContext::CART ) )->is_private() );
		self::assertTrue( ( new PageContext( PageContext::CHECKOUT ) )->is_private() );
		self::assertFalse( ( new PageContext( PageContext::PRODUCT, 1 ) )->is_private() );
		self::assertFalse( ( new PageContext( PageContext::LIST ) )->is_private() );
	}
}
