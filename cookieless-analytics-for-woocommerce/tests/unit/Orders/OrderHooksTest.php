<?php
/**
 * Tests of the order hooks and the checkout session capture.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\QueueWorld;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\CheckoutSession;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderHooks;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderReader;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Reconciler;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Subscriptions;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\WcOrderStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderHooksTest extends TestCase {

	private const NOW = OrderFixtures::NOW;

	private QueueWorld $w;

	private Attribution $session;

	/** @var int How often the record was read. */
	private int $reads = 0;

	private bool $has_session = true;

	private bool $visitor = true;

	private bool $legacy = true;

	/** @var array<int, string> Post types by post id. */
	private array $types = array();

	/** @var array<int, FakeWcOrder> */
	private array $wc = array();

	protected function setUp(): void {
		$this->w       = new QueueWorld();
		$this->session = new Attribution( OrderFixtures::SID, self::NOW - 300, false );
		$this->reads   = 0;
	}

	private function hooks( bool $send_checkout = true, array $server = array( 'REQUEST_METHOD' => 'POST' ) ): OrderHooks {
		$reader     = new OrderReader( new Subscriptions( array() ), static fn( int $u ): array => array(), static fn( int $p ): string => '' );
		$wc         = &$this->wc;
		$store      = new WcOrderStore(
			$reader,
			static function ( int $id ) use ( &$wc ): ?object {
				return $wc[ $id ] ?? null;
			}
		);
		$client     = $this->w->client;
		$reconciler = new Reconciler( $this->w->outbox, $store, $this->w->filter, $this->w->scheduler, $this->w->clock, static fn(): bool => $client->configured() );
		$session    = &$this->session;
		$has        = &$this->has_session;
		$reads      = &$this->reads;
		$visitor    = &$this->visitor;
		$legacy     = &$this->legacy;
		$types      = &$this->types;
		return new OrderHooks(
			$reconciler,
			$store,
			$this->w->outbox,
			$this->w->filter,
			$this->w->scheduler,
			$this->w->clock,
			$send_checkout,
			static fn(): bool => $client->configured(),
			static function () use ( &$session, &$has, &$reads ): ?Attribution {
				++$reads;
				return $has ? $session : null;
			},
			static function () use ( &$visitor ): bool {
				return $visitor;
			},
			$server,
			static function () use ( &$legacy ): bool {
				return $legacy;
			},
			static function ( int $id ) use ( &$types ): string {
				return $types[ $id ] ?? '';
			}
		);
	}

	private function reported_order( string $status, int $id = 101 ): FakeWcOrder {
		$order                         = $this->order( $status, $id );
		$order->meta['_cawp_reported'] = array(
			'name' => 'purchase',
			'ref'  => $id . '.0123456789',
			'val'  => 59.9,
			'cur'  => 'EUR',
			'at'   => self::NOW - 60,
		);
		$this->types[ $id ]            = 'shop_order';
		return $order;
	}

	public function test_legacy_storage_registers_the_post_hooks_of_the_wp_admin_screens(): void {
		OrdersWp::$actions = array();
		$this->hooks()->register();
		$hooks = OrdersWp::hooks();
		foreach ( array( 'trashed_post', 'untrashed_post', 'before_delete_post', 'woocommerce_trash_order', 'woocommerce_untrash_order', 'woocommerce_before_delete_order' ) as $hook ) {
			$this->assertContains( $hook, $hooks );
		}
	}

	public function test_the_reported_state_is_kept_out_of_rest_answers(): void {
		OrdersWp::$actions = array();
		$this->hooks()->register();
		foreach ( array( 'woocommerce_rest_prepare_shop_order_object', 'woocommerce_rest_prepare_shop_order' ) as $hook ) {
			$found = array_values( array_filter( OrdersWp::$actions, static fn( array $a ): bool => $hook === $a[0] ) );
			$this->assertCount( 1, $found, $hook );
			$this->assertSame( array( \Infinitnet\CookielessAnalyticsWP\Woo\Orders\RestMeta::class, 'hide' ), $found[0][1] );
		}
	}

	public function test_hpos_registers_no_post_hooks(): void {
		$this->legacy      = false;
		OrdersWp::$actions = array();
		$this->hooks()->register();
		$hooks = OrdersWp::hooks();
		$this->assertContains( 'woocommerce_trash_order', $hooks );
		foreach ( array( 'trashed_post', 'untrashed_post', 'before_delete_post' ) as $hook ) {
			$this->assertNotContains( $hook, $hooks );
		}
	}

	public function test_legacy_trash_from_wp_admin_voids_a_reported_order(): void {
		// wp_trash_post() fires trashed_post only; no WooCommerce order hook and no order save runs.
		$this->reported_order( 'trash' );
		$hooks = $this->hooks();
		$hooks->on_post_changed( 101 );
		$this->assertSame( array( 101 ), $hooks->touched() );
		$hooks->flush();

		$void = $this->w->outbox->get( 101, Row::OP_VOID );
		$this->assertNotNull( $void, 'a trashed reported order is voided' );
		$this->assertSame( Row::DUE, $void->state );
	}

	public function test_legacy_restore_from_wp_admin_is_evaluated(): void {
		$this->reported_order( 'processing' );
		$hooks = $this->hooks();
		$hooks->on_post_changed( 101 );
		$this->assertSame( array( 101 ), $hooks->touched() );
	}

	public function test_legacy_post_hooks_ignore_other_post_types(): void {
		$this->reported_order( 'trash' );
		$this->types[101] = 'post';
		$this->order( 'trash', 102 );
		$this->types[102] = 'shop_order_refund';
		$hooks            = $this->hooks();
		$hooks->on_post_changed( 101 );
		$hooks->on_post_changed( 102 );
		$hooks->on_before_delete_post( 101 );
		$hooks->on_before_delete_post( 102 );
		$hooks->on_post_changed( 0 );
		$this->assertSame( array(), $hooks->touched() );
		$this->assertSame( array(), $this->w->outbox->rows );
	}

	public function test_legacy_delete_permanently_from_wp_admin_voids_at_once(): void {
		// wp_delete_post() fires before_delete_post only, while the post still exists.
		$this->reported_order( 'trash' );
		$hooks = $this->hooks();
		$hooks->touch( 101 );
		$hooks->on_before_delete_post( 101 );

		$void = $this->w->outbox->get( 101, Row::OP_VOID );
		$this->assertNotNull( $void, 'a deleted reported order is voided before it is gone' );
		$this->assertSame( 'purchase|101.0123456789', $void->meta );
		$this->assertSame( array(), $hooks->touched() );
	}

	public function test_a_data_store_delete_firing_both_hooks_is_evaluated_once(): void {
		$order = $this->reported_order( 'processing' );
		$hooks = $this->hooks();
		$hooks->on_before_delete( 101, $order );
		$hooks->on_before_delete_post( 101 );
		$hooks->on_before_delete( 101, $order );

		$this->assertCount( 1, $this->w->outbox->rows );
		// The per request memo only saves the second evaluation: the reconciler finds the void row and queues
		// nothing more, so removing the memo is an equivalent mutation.
		$this->assertSame( 1, $this->w->outbox->inserts, 'one void row, one insert' );
	}

	private function order( string $status = 'pending', int $id = 101 ): FakeWcOrder {
		$order                 = FakeWcOrder::sample();
		$order->data['id']     = $id;
		$order->data['status'] = $status;
		$this->wc[ $id ]       = $order;
		return $order;
	}

	public function test_classic_checkout_captures_session_and_queues_checkout_steps(): void {
		$hooks = $this->hooks();
		$hooks->on_placed( $this->order() );

		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertSame( Row::HELD, $sale->state );
		$this->assertSame( OrderFixtures::SID, $sale->sid );
		$this->assertSame( self::NOW - 300, $sale->sid_at );
		$placed = $this->w->outbox->get( 101, Row::OP_PLACED );
		$this->assertSame( Row::DUE, $placed->state );
		$this->assertSame( OrderFixtures::SID, $placed->sid );
		$this->assertSame( array( self::NOW - 300 + Limits::SESSION_ID_TTL, self::NOW ), $this->w->scheduler->flushes, 'a run at the session id expiry, and one now for the checkout steps' );
		$this->assertSame( array( 101 ), $hooks->touched() );
		$this->assertSame( array(), $this->w->transport->requests, 'nothing is sent inside the shopper request' );
		$this->assertSame( array(), $this->wc[101]->meta, 'no session id in order meta' );
	}

	public function test_a_captured_session_id_gets_a_run_at_its_expiry_and_the_daily_cleanup(): void {
		// The first queue write schedules the daily cleanup and a run when the session id expires, so a quiet store
		// whose queue never ran deletes the id after 24 hours too.
		$this->session = new Attribution( OrderFixtures::SID, self::NOW - 300, false );
		$this->hooks( false )->on_placed( $this->order() );
		$this->assertContains( self::NOW - 300 + Limits::SESSION_ID_TTL, $this->w->scheduler->flushes );
		$this->assertGreaterThan( 0, $this->w->scheduler->cleanups );
	}

	public function test_the_same_hook_twice_and_both_checkout_hooks_queue_one_row_each(): void {
		$hooks = $this->hooks();
		$order = $this->order();
		$hooks->on_placed( $order );
		$hooks->on_placed( $order );
		$hooks->on_new_order( 101, $order );
		$this->hooks()->on_placed( $order );

		$this->assertCount( 2, $this->w->outbox->rows );
		$this->assertSame( 2, $this->w->outbox->inserts );
	}

	public function test_new_order_before_the_checkout_hook_still_queues_the_checkout_steps(): void {
		// WooCommerce's order: the data store fires woocommerce_new_order while the checkout creates the order, then
		// the checkout hook fires.
		$hooks = $this->hooks();
		$order = $this->order();
		$hooks->on_new_order( 101, $order );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_PLACED ) );
		$hooks->on_placed( $order );
		$this->assertSame( OrderFixtures::SID, $this->w->outbox->get( 101, Row::OP_SALE )->sid );
		$placed = $this->w->outbox->get( 101, Row::OP_PLACED );
		$this->assertNotNull( $placed );
		$this->assertSame( OrderFixtures::SID, $placed->sid );
		$this->assertSame( 2, $this->w->outbox->inserts );
		$hooks->on_placed( $order );
		$hooks->on_new_order( 101, $order );
		$this->assertSame( 2, $this->w->outbox->inserts, 'nothing more after the checkout hook captured it' );
		$this->assertSame( 2, $this->reads, 'captured once by each kind of hook, never again' );
	}

	public function test_paid_status_at_shutdown_makes_the_sale_due(): void {
		$hooks = $this->hooks();
		$hooks->on_placed( $this->order() );
		$this->wc[101]->data['status'] = 'processing';
		$hooks->touch( 101 );
		$hooks->touch( 101 );
		$this->assertSame( 1, $hooks->flush() );
		$this->assertSame( Row::DUE, $this->w->outbox->get( 101, Row::OP_SALE )->state );
		$this->assertSame( array(), $hooks->touched() );
		$this->assertSame( 0, $hooks->flush() );
	}

	public function test_store_api_draft_is_not_captured_by_new_order(): void {
		$hooks = $this->hooks();
		$hooks->on_new_order( 101, $this->order( 'checkout-draft' ) );
		$this->assertSame( array(), $this->w->outbox->rows );
		$hooks->on_placed( $this->wc[101] );
		$this->assertNotNull( $this->w->outbox->get( 101, Row::OP_SALE ) );
	}

	public function test_express_order_in_a_visitor_request_is_captured_without_checkout_steps(): void {
		$this->hooks()->on_new_order( 101, $this->order( 'processing' ) );
		$this->assertSame( OrderFixtures::SID, $this->w->outbox->get( 101, Row::OP_SALE )->sid );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_PLACED ) );
	}

	public function test_no_capture_outside_a_visitor_request_or_without_a_session(): void {
		$this->visitor = false;
		$this->hooks()->on_new_order( 101, $this->order( 'processing' ) );
		$this->assertSame( array(), $this->w->outbox->rows );

		$this->visitor     = true;
		$this->has_session = false;
		$this->hooks()->on_placed( $this->order() );
		$this->assertSame( array(), $this->w->outbox->rows );
	}

	public function test_checkout_steps_setting_off(): void {
		$this->hooks( false )->on_placed( $this->order() );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_PLACED ) );
		$this->assertNotNull( $this->w->outbox->get( 101, Row::OP_SALE ) );
	}

	public function test_excluded_role_gets_no_checkout_steps(): void {
		$w             = $this->w;
		$this->w       = new QueueWorld( array( 'excluded_roles' => array( 'customer' ) ) );
		$reader        = new OrderReader( new Subscriptions( array() ), static fn( int $u ): array => array( 'customer' ), static fn( int $p ): string => '' );
		$wc            = &$this->wc;
		$store         = new WcOrderStore(
			$reader,
			static function ( int $id ) use ( &$wc ): ?object {
				return $wc[ $id ] ?? null;
			}
		);
		$client        = $this->w->client;
		$session       = $this->session;
		$hooks         = new OrderHooks(
			new Reconciler( $this->w->outbox, $store, $this->w->filter, $this->w->scheduler, $this->w->clock, static fn(): bool => true ),
			$store,
			$this->w->outbox,
			$this->w->filter,
			$this->w->scheduler,
			$this->w->clock,
			true,
			static fn(): bool => $client->configured(),
			static fn(): Attribution => $session,
			static fn(): bool => true,
			array( 'X' => '1' )
		);
		$hooks->on_placed( $this->order() );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_PLACED ) );
		$this->assertNotSame( $w, $this->w );
	}

	public function test_opted_out_shopper_keeps_no_session_id(): void {
		$this->session = $this->session->with_objection( false, false, self::NOW - 10 );
		$this->hooks()->on_placed( $this->order() );
		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertNull( $sale->sid );
		$this->assertTrue( $sale->has( Row::FLAG_OBJECTED ) );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_PLACED ) );
	}

	public function test_an_objection_at_placement_is_stored_on_the_order(): void {
		// The order meta keeps the objection after the sale row is gone, and for renewals of the order.
		$this->session = $this->session->with_objection( false, false, self::NOW - 10 );
		$this->hooks()->on_placed( $this->order() );
		$this->assertSame( '1', $this->wc[101]->meta['_cawp_objected'] ?? null );
		$this->assertContains( 'save_meta_data', $this->wc[101]->calls );
		$this->assertCount( 1, $this->wc[101]->meta, 'the flag only: no session id in order meta' );
	}

	public function test_no_objection_flag_without_an_objection(): void {
		$this->hooks()->on_placed( $this->order() );
		$this->assertArrayNotHasKey( '_cawp_objected', $this->wc[101]->meta );
		$this->assertNotContains( 'save_meta_data', $this->wc[101]->calls, 'nothing written for a shopper who did not object' );
	}

	public function test_a_later_placement_without_the_objection_removes_the_flag(): void {
		// A draft placed again in a later visit brings that visit's choice, as the held row does.
		$this->session = ( new Attribution() )->with_objection( false, false, self::NOW - 10 );
		$this->hooks()->on_placed( $this->order() );
		$this->assertSame( '1', $this->wc[101]->meta['_cawp_objected'] ?? null );

		$this->session = new Attribution( 'zzzzzzzzzz0123456789', self::NOW - 5, false );
		$this->hooks()->on_placed( $this->wc[101] );
		$this->assertArrayNotHasKey( '_cawp_objected', $this->wc[101]->meta );
		$this->assertFalse( $this->w->outbox->get( 101, Row::OP_SALE )->has( Row::FLAG_OBJECTED ) );
	}

	public function test_a_later_placement_refreshes_the_held_session(): void {
		$this->session = new Attribution();
		$this->hooks()->on_placed( $this->order() );
		$this->assertNull( $this->w->outbox->get( 101, Row::OP_SALE )->sid );

		$this->session = new Attribution( 'zzzzzzzzzz0123456789', self::NOW - 5, false );
		$this->hooks()->on_placed( $this->wc[101] );
		$this->assertSame( 'zzzzzzzzzz0123456789', $this->w->outbox->get( 101, Row::OP_SALE )->sid );
	}

	public function test_delete_is_evaluated_at_once_from_the_order_object(): void {
		$order                               = $this->order( 'processing' );
		$order->meta['_cawp_reported']       = array(
			'name' => 'purchase',
			'ref'  => '101.0123456789',
			'val'  => 59.9,
			'cur'  => 'EUR',
			'at'   => self::NOW - 60,
		);
		$hooks                               = $this->hooks();
		$hooks->touch( 101 );
		$hooks->on_before_delete( 101, $order );

		$void = $this->w->outbox->get( 101, Row::OP_VOID );
		$this->assertSame( Row::DUE, $void->state );
		$this->assertSame( 'purchase|101.0123456789', $void->meta );
		$this->assertSame( array(), $hooks->touched() );
	}

	public function test_the_record_read_before_account_creation_is_used_at_placement(): void {
		$hooks = $this->hooks();
		$hooks->remember();
		// Creating the customer account signs the shopper in: the session's customer id, and so the record, changes.
		$this->session = new Attribution();
		$hooks->remember();
		$hooks->on_placed( $this->order() );
		$this->assertSame( OrderFixtures::SID, $this->w->outbox->get( 101, Row::OP_SALE )->sid );
		$this->assertNotNull( $this->w->outbox->get( 101, Row::OP_PLACED ) );
		$this->assertSame( 1, $this->reads, 'read once, before the account exists' );
	}

	public function test_without_remember_the_record_is_read_at_placement(): void {
		$hooks = $this->hooks();
		$hooks->on_placed( $this->order() );
		$this->assertSame( 1, $this->reads );
		$this->assertSame( OrderFixtures::SID, $this->w->outbox->get( 101, Row::OP_SALE )->sid );
	}

	public function test_gpc_of_the_placing_request_is_recorded_on_the_rows(): void {
		$this->session = new Attribution();
		$this->hooks( true, array( 'HTTP_SEC_GPC' => '1' ) )->on_placed( $this->order() );
		$sale = $this->w->outbox->get( 101, Row::OP_SALE );
		$this->assertTrue( $sale->has( Row::FLAG_OBJECTED ) );
		$this->assertTrue( $sale->has( Row::FLAG_SIGNAL ) );
		$this->assertNull( $sale->sid );
	}

	public function test_the_early_read_hooks_are_registered_before_placement(): void {
		OrdersWp::$actions = array();
		$this->hooks()->register();
		$actions = array_column( OrdersWp::$actions, 0 );
		$this->assertContains( 'woocommerce_checkout_process', $actions );
		$this->assertContains( 'woocommerce_store_api_checkout_update_customer_from_request', $actions );
	}

	/**
	 * @return iterable<string, array{0: Attribution, 1: array<string, string>, 2: string|null, 3: int}>
	 */
	public static function captures(): iterable {
		$sid = OrderFixtures::SID;
		$now = OrderFixtures::NOW;
		yield 'fresh session' => array( new Attribution( $sid, $now - 10, false ), array(), $sid, 0 );
		yield 'session id without a reported flag' => array( new Attribution( $sid, $now - 10 ), array( 'HTTP_SEC_GPC' => '1' ), $sid, Row::FLAG_SIGNAL );
		yield 'session older than a day' => array( new Attribution( $sid, $now - Limits::SESSION_ID_TTL, false ), array(), null, 0 );
		yield 'session from the future' => array( new Attribution( $sid, $now + 3600, false ), array(), null, 0 );
		yield 'malformed session id' => array( new Attribution( $sid . "\n", $now, false ), array(), null, 0 );
		yield 'opted out' => array( ( new Attribution( $sid, $now, false ) )->with_objection( false, false, $now ), array(), null, Row::FLAG_OBJECTED );
		yield 'page reported counted, GPC header' => array( new Attribution( $sid, $now, false ), array( 'HTTP_SEC_GPC' => '1' ), $sid, Row::FLAG_SIGNAL );
		yield 'session id, GPC on the sync call' => array( ( new Attribution() )->with_sid( $sid, true, false, $now ), array(), $sid, Row::FLAG_SIGNAL );
		yield 'nothing reported, GPC on the order request' => array( new Attribution(), array( 'HTTP_SEC_GPC' => '1' ), null, Row::FLAG_OBJECTED | Row::FLAG_SIGNAL );
		yield 'nothing reported, GPC on the sync call' => array( ( new Attribution() )->with_signals( true, false, $now ), array(), null, Row::FLAG_OBJECTED | Row::FLAG_SIGNAL );
		yield 'nothing reported, DNT only' => array( new Attribution(), array( 'HTTP_DNT' => '1' ), null, Row::FLAG_SIGNAL );
		yield 'nothing reported, DNT on the sync call' => array( ( new Attribution() )->with_signals( false, true, $now ), array(), null, Row::FLAG_SIGNAL );
		yield 'nothing reported' => array( new Attribution(), array(), null, 0 );
		yield 'flag reported off, no session id' => array( new Attribution( '', 0, false ), array( 'HTTP_SEC_GPC' => '1' ), null, Row::FLAG_SIGNAL );
		yield 'objection reported, no GPC anywhere' => array( new Attribution( '', 0, true ), array(), null, Row::FLAG_OBJECTED );
	}

	#[DataProvider( 'captures' )]
	public function test_checkout_session_capture( Attribution $page, array $server, ?string $sid, int $flags ): void {
		$capture = CheckoutSession::capture( $page, $server, OrderFixtures::NOW );
		$this->assertSame( $sid, $capture->sid );
		$this->assertSame( $flags, $capture->flags );
		$this->assertSame( null === $sid, null === $capture->sid_at );
	}
}
