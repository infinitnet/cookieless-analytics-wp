<?php
/**
 * Tests of the order module boot.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Support\Module;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayLockStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\AgentClientTest;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\SchedulerCalls;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\SqlDb;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Boot;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Control;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\QueueState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Schema;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/functions.php';
require_once dirname( __DIR__ ) . '/Queue/scheduler-stubs.php';

final class BootTest extends TestCase {

	private mixed $saved_wpdb;

	private RecordingTransport $transport;

	private ArrayOptionStore $store;

	protected function setUp(): void {
		global $wpdb;
		$this->saved_wpdb = $wpdb ?? null;
		$wpdb             = new SqlDb();
		OrdersWp::reset();
		SchedulerCalls::reset();
		$this->transport = new RecordingTransport();
		$this->store     = new ArrayOptionStore();
		$this->store->set( Schema::VERSION_OPTION, Schema::VERSION, true );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->saved_wpdb;
	}

	private function boot(): array {
		$clock  = new FakeClock( OrderFixtures::NOW );
		$plugin = new Plugin( AgentClientTest::options(), $clock, new Http( $this->transport, '1.0.0' ), new Lock( new ArrayLockStore(), $clock ) );
		$boot   = new Boot( $this->store );
		$boot->register( $plugin );
		return array( $boot, $plugin );
	}

	public function test_registers_runner_cleanup_buttons_and_queue_figures(): void {
		list( $boot, $plugin ) = $this->boot();
		$this->assertInstanceOf( Module::class, $boot );
		$this->assertInstanceOf( Control::class, $plugin->queue_figures() );
		$this->assertSame( $plugin->queue_figures(), $plugin->queue_control(), 'one Control is the read and the write side' );
		$this->assertSame( array( 'init', Scheduler::FLUSH, Scheduler::CLEANUP, 'admin_post_cawp_send_test', 'admin_post_cawp_retry_failed' ), OrdersWp::hooks() );
		$this->assertNotContains( 'admin_post_nopriv_cawp_send_test', OrdersWp::hooks() );
		$this->assertSame( array(), $this->transport->requests, 'nothing is sent while the module loads' );
	}

	public function test_init_registers_the_order_hooks(): void {
		list( $boot ) = $this->boot();
		OrdersWp::reset();
		$boot->init();
		$hooks = OrdersWp::hooks();
		foreach ( array( 'woocommerce_checkout_order_created', 'woocommerce_store_api_checkout_order_processed', 'woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_order_refunded', 'woocommerce_update_order', 'woocommerce_trash_order', 'woocommerce_untrash_order', 'woocommerce_before_delete_order', 'shutdown' ) as $hook ) {
			$this->assertContains( $hook, $hooks );
		}
	}

	public function test_flush_and_cleanup_run_on_an_empty_queue(): void {
		list( $boot ) = $this->boot();
		$boot->flush();
		$boot->cleanup();
		$this->assertSame( array(), $this->transport->requests );
		$this->assertNotSame( array(), $GLOBALS['wpdb']->queries );
	}

	public function test_buttons_need_the_capability_and_the_nonce(): void {
		list( $boot ) = $this->boot();
		OrdersWp::$can = false;
		try {
			$boot->handle_send_test();
			$this->fail( 'wp_die expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'wp_die', $e->getMessage() );
		}
		OrdersWp::$can      = true;
		OrdersWp::$nonce_ok = false;
		try {
			$boot->handle_retry_failed();
			$this->fail( 'nonce check expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'bad nonce', $e->getMessage() );
		}
		$this->assertSame( array( 'cawp_retry_failed' ), OrdersWp::$nonces );
		$this->assertSame( array(), $this->transport->requests );
	}

	public function test_send_test_button_resumes_a_paused_queue(): void {
		list( $boot ) = $this->boot();
		( new QueueState( $this->store ) )->pause( '404', OrderFixtures::NOW );
		$this->transport->answers[] = AgentClientTest::ok( 0, 0, array( array( 'index' => 0, 'reason' => 'reserved_name' ) ) );
		try {
			$boot->handle_send_test();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
		$this->assertFalse( ( new QueueState( $this->store ) )->paused() );
		$this->assertStringContainsString( 'cawp_queue=test_ok', OrdersWp::$redirects[0] );
		$this->assertStringContainsString( 'page=cawp', OrdersWp::$redirects[0] );
		$this->assertSame( array( 'cawp_send_test' ), OrdersWp::$nonces );
	}
}
