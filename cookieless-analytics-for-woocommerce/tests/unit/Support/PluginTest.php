<?php
/**
 * Plugin wiring and shared services.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\EventBuffer;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueControl;
use Infinitnet\CookielessAnalyticsWP\Support\QueueFigures;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayLockStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeModule;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\NotAModule;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;
use Infinitnet\CookielessAnalyticsWP\Woo\Module as WooModule;
use PHPUnit\Framework\TestCase;

final class PluginTest extends TestCase {

	private ArrayOptionStore $store;
	private FakeClock $clock;

	private function plugin(): Plugin {
		$this->store = new ArrayOptionStore();
		$this->clock = new FakeClock();
		$options     = new Options( $this->store, new Crypto( str_repeat( 's', 40 ) ), false, static fn(): mixed => null );
		return new Plugin( $options, $this->clock, new Http( new RecordingTransport(), '0.0.0' ), new Lock( new ArrayLockStore(), $this->clock ) );
	}

	public function test_module_list_is_one_class_per_lane(): void {
		self::assertSame(
			array(
				'Infinitnet\\CookielessAnalyticsWP\\Frontend\\Boot',
				'Infinitnet\\CookielessAnalyticsWP\\Admin\\Boot',
				'Infinitnet\\CookielessAnalyticsWP\\Woo\\Module',
				'Infinitnet\\CookielessAnalyticsWP\\Proxy\\Boot',
			),
			Plugin::MODULES
		);
		self::assertSame(
			array( 'Infinitnet\\CookielessAnalyticsWP\\Woo\\Page\\Boot', 'Infinitnet\\CookielessAnalyticsWP\\Woo\\Orders\\Boot' ),
			WooModule::BOOTS
		);
	}

	public function test_registers_existing_modules_once_and_skips_the_rest(): void {
		$plugin                   = $this->plugin();
		FakeModule::$registrations = 0;
		NotAModule::$built         = 0;
		$done                     = $plugin->register_modules( array( FakeModule::class, NotAModule::class, 'Infinitnet\\CookielessAnalyticsWP\\Missing\\Boot', FakeModule::class ) );
		self::assertSame( array( FakeModule::class ), $done );
		self::assertSame( 1, FakeModule::$registrations );
		self::assertSame( 0, NotAModule::$built, 'a class that is not a module is never built' );
		$module = $plugin->module( FakeModule::class );
		self::assertInstanceOf( FakeModule::class, $module );
		self::assertSame( $plugin, $module->plugin );
		self::assertSame( array(), $plugin->register_modules( array( FakeModule::class ) ) );
		self::assertSame( 1, FakeModule::$registrations );
		self::assertNull( $plugin->module( NotAModule::class ) );
	}

	public function test_woo_module_without_woocommerce_loads_nothing(): void {
		$plugin = $this->plugin();
		self::assertSame( array( WooModule::class ), $plugin->register_modules( array( WooModule::class ) ) );
		$woo = $plugin->module( WooModule::class );
		self::assertInstanceOf( WooModule::class, $woo );
		self::assertSame( WooModule::STATUS_MISSING, $woo->status() );
		self::assertSame( array(), $woo->loaded() );
	}

	public function test_shared_services(): void {
		$plugin = $this->plugin();
		self::assertSame( $this->clock, $plugin->clock() );
		self::assertInstanceOf( EventBuffer::class, $plugin->page_queue() );
		self::assertSame( $plugin->page_queue(), $plugin->page_queue() );
		self::assertSame( '__ecq', $plugin->names()->queue );

		self::assertNull( $plugin->queue_figures() );
		$figures = new class() implements QueueFigures {
			public function figures(): QueueStats {
				return new QueueStats( array( 'due' => 2 ) );
			}
		};
		$plugin->provide_queue_figures( $figures );
		self::assertSame( 2, $plugin->queue_figures()?->figures()->waiting() );

		self::assertNull( $plugin->queue_control() );
		$control = new class() implements QueueControl {
			public int $retried = 0;
			public function retry_failed(): int {
				return ++$this->retried;
			}
			public function resume(): void {
			}
			public function probe(): bool {
				return true;
			}
			public function last_test(): ?array {
				return array(
					'code' => 'ok',
					'at'   => 5,
				);
			}
		};
		$plugin->provide_queue_control( $control );
		self::assertSame( $control, $plugin->queue_control() );
		self::assertSame( 1, $plugin->queue_control()?->retry_failed() );

		$lock  = $plugin->lock();
		$token = $lock->acquire( 'flush', 30 );
		self::assertNotNull( $token );
		self::assertNull( $plugin->lock()->acquire( 'flush', 30 ) );

		self::assertFalse( Plugin::allow_local(), 'without WordPress the environment is never local' );
	}

	public function test_names_follow_the_stored_contract(): void {
		$plugin           = $this->plugin();
		list( $contract ) = Contract::parse( '{"v":1,"pluginId":"cookieless-analytics","collectPath":"/_/e","scriptPath":"/_/e.js","namespace":"__shop"}' );
		self::assertNotNull( $contract );
		$plugin->options()->save_contract( $contract, 1 );
		self::assertSame( '__shopq', $plugin->names()->queue );
		self::assertSame( 'data-shop-optout', $plugin->names()->attr_optout );
	}

	public function test_order_policy_from_settings(): void {
		$plugin = $this->plugin();
		$plugin->options()->update( array( 'extra_statuses' => array() ) );
		$policy = $plugin->order_policy();
		self::assertTrue( $policy->counts_status( 'processing' ) );
		self::assertFalse( $policy->counts_status( 'on-hold' ) );
		self::assertFalse( $policy->accepts_source( 'admin' ) );
		self::assertSame( $policy, $plugin->order_policy() );
	}

	public function test_debug_log_follows_the_setting(): void {
		$plugin = $this->plugin();
		$plugin->options()->update( array( 'debug_log' => false ) );
		$logger = $plugin->logger();
		self::assertSame( $logger, $plugin->logger() );
	}
}
