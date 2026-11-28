<?php
/**
 * Tests of reading WooCommerce orders and storing the reported state.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderReader;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Subscriptions;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\WcOrderStore;
use PHPUnit\Framework\TestCase;

final class OrderReaderTest extends TestCase {

	private static function reader( ?Subscriptions $subscriptions = null ): OrderReader {
		return new OrderReader(
			$subscriptions ?? new Subscriptions( array() ),
			static fn( int $user ): array => 7 === $user ? array( 'customer' ) : array(),
			static fn( int $product ): string => 11 === $product ? 'Kitchen' : ''
		);
	}

	public function test_reads_the_reported_values_only(): void {
		$order    = FakeWcOrder::sample();
		$snapshot = self::reader()->read( $order );

		$this->assertSame( 101, $snapshot->id );
		$this->assertSame( 'processing', $snapshot->status );
		$this->assertSame( array( 'customer' ), $snapshot->roles );
		$this->assertSame( 59.9, $snapshot->total );
		$this->assertSame( 'EUR', $snapshot->currency );
		$this->assertSame( 9.56, $snapshot->tax );
		$this->assertSame( 4.9, $snapshot->shipping );
		$this->assertSame( 5.0, $snapshot->discount );
		$this->assertSame( array( 'spring10' ), $snapshot->coupons );
		$this->assertSame( array( 'flat_rate' ), $snapshot->ship_methods );
		$this->assertSame( OrderFixtures::NOW - 600, $snapshot->created );
		$this->assertSame( 'checkout', $snapshot->type );
		$this->assertSame(
			array(
				'id'      => 11,
				'variant' => 0,
				'sku'     => 'SKU-11',
				'name'    => 'Example mug',
				'qty'     => 2,
				'price'   => 12.5,
				'total'   => 22.5,
				'cat'     => 'Kitchen',
			),
			$snapshot->lines[0]
		);
		$this->assertSame( 31, $snapshot->lines[1]['variant'] );
		$this->assertSame( '', $snapshot->lines[1]['sku'] );
		$this->assertSame(
			array(
				array(
					'id'     => 501,
					'amount' => 10.0,
					'ts'     => OrderFixtures::NOW - 30,
				),
			),
			$snapshot->refunds
		);
		$this->assertNotContains( 'get_billing_email', $order->calls );
		$this->assertNotContains( 'get_billing_phone', $order->calls );
		$this->assertStringNotContainsString( 'example.com', serialize( $snapshot ) );
	}

	public function test_deleted_flag_and_renewal_type(): void {
		$subscriptions = new Subscriptions(
			array(
				Subscriptions::RENEWAL => static fn( object $order ): bool => true,
			)
		);
		$snapshot      = self::reader( $subscriptions )->read( FakeWcOrder::sample(), true );
		$this->assertTrue( $snapshot->deleted );
		$this->assertTrue( $snapshot->voids() );
		$this->assertSame( 'renewal', $snapshot->type );
	}

	public function test_reported_state_goes_through_the_order_crud_api(): void {
		$order = FakeWcOrder::sample();
		$store = new WcOrderStore( self::reader(), static fn( int $id ): ?object => 101 === $id ? $order : null );

		$this->assertFalse( $store->reported( 101 )->reported() );
		$state = new ReportedState();
		$state->record_sale( 'purchase', '101.0123456789', 59.9, 'EUR', OrderFixtures::NOW );
		$this->assertTrue( $store->save_reported( 101, $state ) );
		$this->assertFalse( $store->save_reported( 102, $state ) );

		$this->assertSame( array( 'update_meta_data', 'save_meta_data' ), array_values( array_intersect( $order->calls, array( 'update_meta_data', 'save_meta_data', 'save' ) ) ) );
		$this->assertSame( $state->to_meta(), $order->meta[ ReportedState::META_KEY ] );
		$this->assertStringStartsWith( '_', ReportedState::META_KEY, 'protected meta' );
		$this->assertTrue( $store->reported( 101 )->reported() );
		$this->assertSame( 101, $store->snapshot( 101 )->id );
		$this->assertNull( $store->snapshot( 102 ) );
		$this->assertFalse( $store->reported( 102 )->reported() );
	}

	public function test_source_free_type_mapping(): void {
		$none = new Subscriptions( array() );
		$this->assertFalse( $none->active() );
		$order = new FakeWcOrder();
		$this->assertSame( 'checkout', $none->type_of( $order, 'checkout' ) );
		$this->assertSame( 'checkout', $none->type_of( $order, 'store-api' ) );
		$this->assertSame( 'renewal', $none->type_of( $order, 'subscription' ) );
		$this->assertSame( 'other', $none->type_of( $order, 'admin' ) );

		$all = new Subscriptions(
			array(
				Subscriptions::RENEWAL      => static fn( object $o ): bool => false,
				Subscriptions::SWITCH       => static fn( object $o ): bool => true,
				Subscriptions::RESUBSCRIBE  => static fn( object $o ): bool => true,
				Subscriptions::SUBSCRIPTION => static fn( object $o ): bool => true,
			)
		);
		$this->assertTrue( $all->active() );
		$this->assertSame( 'switch', $all->type_of( $order, 'checkout' ) );
		$parent = new Subscriptions(
			array(
				Subscriptions::RENEWAL      => static fn( object $o ): bool => false,
				Subscriptions::SUBSCRIPTION => static fn( object $o ): bool => true,
			)
		);
		$this->assertSame( 'subscription', $parent->type_of( $order, 'checkout' ) );
	}

	public function test_subscriptions_reads_the_extension_functions_when_they_exist(): void {
		// The global functions of the extension are absent in the unit suite.
		$this->assertFalse( ( new Subscriptions() )->active() );
	}
}
