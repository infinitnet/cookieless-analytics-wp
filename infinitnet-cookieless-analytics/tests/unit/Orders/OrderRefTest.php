<?php
/**
 * Tests of the order reference, the reported state and the order filter.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Support\OrderPolicy;
use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Currencies;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderRef;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;
use PHPUnit\Framework\TestCase;

final class OrderRefTest extends TestCase {

	public function test_reference_is_the_id_with_an_hmac_suffix(): void {
		$ref = new OrderRef( OrderFixtures::SECRET );
		$this->assertSame( '101.' . substr( hash_hmac( 'sha256', '101', OrderFixtures::SECRET ), 0, 10 ), $ref->for_order( 101 ) );
		$this->assertSame( $ref->for_order( 101 ), ( new OrderRef( OrderFixtures::SECRET ) )->for_order( 101 ), 'stable' );
		$this->assertNotSame( $ref->for_order( 101 ), ( new OrderRef( str_repeat( 'f', 64 ) ) )->for_order( 101 ), 'differs per site' );
		$this->assertNotSame( substr( $ref->for_order( 101 ), 4 ), substr( $ref->for_order( 102 ), 4 ) );
		$this->assertTrue( $ref->matches( 101, $ref->for_order( 101 ) ) );
		$this->assertFalse( $ref->matches( 102, $ref->for_order( 101 ) ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_.:\-]{1,64}$/D', $ref->for_order( PHP_INT_MAX ) );
	}

	public function test_refuses_a_missing_secret(): void {
		$this->expectException( \InvalidArgumentException::class );
		new OrderRef( '' );
	}

	public function test_reported_state_round_trip_and_malformed_meta(): void {
		$state = new ReportedState();
		$this->assertFalse( $state->reported() );
		$state->record_sale( 'purchase', '101.0123456789', 59.9, 'EUR', 1000 );
		$state->record_refund( '7', 1100 );
		$state->record_refund( '7', 1200 );
		$state->placed = true;
		$copy          = ReportedState::from_meta( $state->to_meta() );
		$this->assertTrue( $copy->reported() );
		$this->assertSame( array( '7' ), $copy->refunds );
		$this->assertSame( 1000, $copy->at );
		$this->assertSame( 1200, $copy->last );
		$this->assertTrue( $copy->placed );

		$copy->record_sale( 'purchase', '101.0123456789', 49.9, 'EUR', 2000 );
		$this->assertSame( 1000, $copy->at, 'the first report time stays for the correction window' );
		$copy->record_void( 2100 );
		$this->assertTrue( $copy->voided );
		$copy->record_sale( 'purchase', '101.0123456789', 49.9, 'EUR', 2200 );
		$this->assertFalse( $copy->voided );

		$this->assertFalse( ReportedState::from_meta( 'x' )->reported() );
		$this->assertFalse( ReportedState::from_meta( array( 'name' => '_bad', 'ref' => '1.a', 'cur' => 'EUR', 'at' => 5 ) )->reported() );
		$this->assertFalse( ReportedState::from_meta( array( 'name' => 'purchase', 'ref' => "1.a\n", 'cur' => 'EUR', 'at' => 5 ) )->reported() );
		$this->assertSame( array( 'ok', '9' ), ReportedState::from_meta( array( 'name' => 'purchase', 'ref' => '1.a', 'cur' => 'EUR', 'at' => 5, 'refunds' => array( 'ok', 'bad id', array(), 9, 'ok' ) ) )->refunds );
		$this->assertFalse( $state->differs( 59.904, 'EUR' ) );
		$this->assertTrue( $state->differs( 59.91, 'EUR' ) );
		$this->assertTrue( $state->differs( 59.9, 'USD' ) );
	}

	public function test_order_filter_reasons(): void {
		$filter = OrderFixtures::filter();
		$this->assertSame( OrderPolicy::SKIP_NONE, $filter->skip_reason( OrderFixtures::order(), false ) );
		$this->assertSame( OrderPolicy::SKIP_SOURCE, $filter->skip_reason( OrderFixtures::order( array( 'created_via' => 'admin' ) ), false ) );
		$this->assertSame( OrderPolicy::SKIP_SOURCE, $filter->skip_reason( OrderFixtures::order( array( 'created_via' => 'rest-api' ) ), false ) );
		$this->assertSame( OrderPolicy::SKIP_ROLE, $filter->skip_reason( OrderFixtures::order( array( 'roles' => array( 'editor' ) ) ), false ) );
		$this->assertSame( OrderPolicy::SKIP_STATUS, $filter->skip_reason( OrderFixtures::order( array( 'status' => 'pending' ) ), false ) );
		$this->assertSame( OrderPolicy::SKIP_NONE, $filter->rule_out( OrderFixtures::order( array( 'status' => 'pending' ) ), false ) );
		$this->assertSame( OrderPolicy::SKIP_NONE, $filter->skip_reason( OrderFixtures::order(), true ) );
		$this->assertSame( OrderPolicy::SKIP_OBJECTED, OrderFixtures::filter( array( 'skip_objected' => true ) )->skip_reason( OrderFixtures::order(), true ) );
		$this->assertSame( OrderPolicy::SKIP_NONE, OrderFixtures::filter( array(), array( 'checkout', 'admin' ) )->skip_reason( OrderFixtures::order( array( 'created_via' => 'admin' ) ), false ), 'the cawp_order_sources filter widens the sources' );
		$this->assertFalse( $filter->countable( OrderFixtures::order( array( 'status' => 'trash' ) ) ) );
		$this->assertFalse( $filter->countable( OrderFixtures::order( array( 'deleted' => true ) ) ) );
		$this->assertTrue( $filter->countable( OrderFixtures::order( array( 'status' => 'on-hold' ) ) ) );
		$this->assertInstanceOf( OrderPolicy::class, $filter->policy() );
		$this->assertSame( array(), OrderFilter::user_roles( 0 ) );
	}

	public function test_currency_list(): void {
		$this->assertTrue( Currencies::listed( 'EUR' ) );
		$this->assertTrue( Currencies::listed( 'ZWG' ) );
		$this->assertFalse( Currencies::listed( 'eur' ) );
		$this->assertFalse( Currencies::listed( 'XYZ' ) );
		$this->assertFalse( Currencies::listed( 'EU' ) );
		$this->assertFalse( Currencies::listed( 'EUR USD' ) );
		$this->assertCount( 155, explode( ' ', Currencies::CODES ) );
	}
}
