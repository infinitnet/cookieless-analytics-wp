<?php
/**
 * Tests of the payload builder against the engine's item rules.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderRef;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\PayloadBuilder;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use PHPUnit\Framework\TestCase;

final class PayloadBuilderTest extends TestCase {

	private const NOW = OrderFixtures::NOW;

	/**
	 * The item schema of `POST agent/v1/events` (engine `src/agent/schemas.ts`, `AgentEvent`, and the per item
	 * checks of `src/core/agent-events.ts`), as published in its OpenAPI document. Fails the test with the rule
	 * an item breaks.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public static function assert_engine_item( array $item ): void {
		$allowed = array( 'name', 'val', 'cur', 'oid', 'void', 'refund', 'rid', 'sid', 'ts', 'u', 'p' );
		self::assertSame( array(), array_diff( array_keys( $item ), $allowed ), 'only documented fields' );
		self::assertTrue( Limits::is_event_name( $item['name'] ?? null ), 'name: 1 to 64 allowed characters, no leading underscore' );
		if ( array_key_exists( 'val', $item ) ) {
			self::assertTrue( Limits::is_value( $item['val'] ), 'val: a number from 0 to 1e9' );
			self::assertArrayNotHasKey( 'refund', $item );
		}
		if ( array_key_exists( 'cur', $item ) ) {
			self::assertMatchesRegularExpression( '/^[A-Z]{3}$/D', $item['cur'] );
		}
		foreach ( array( 'oid', 'rid' ) as $id ) {
			if ( array_key_exists( $id, $item ) ) {
				self::assertTrue( Limits::is_oid( $item[ $id ] ), $id . ' pattern' );
			}
		}
		if ( array_key_exists( 'void', $item ) ) {
			self::assertTrue( $item['void'] );
			self::assertSame( array( 'name', 'oid', 'void' ), array_keys( $item ) );
		}
		if ( array_key_exists( 'refund', $item ) ) {
			self::assertIsFloat( $item['refund'] );
			self::assertGreaterThan( 0, $item['refund'] );
			self::assertArrayHasKey( 'rid', $item );
			self::assertArrayHasKey( 'oid', $item );
		}
		if ( array_key_exists( 'sid', $item ) ) {
			self::assertTrue( Limits::is_sid( $item['sid'] ) );
		}
		if ( array_key_exists( 'ts', $item ) ) {
			self::assertIsInt( $item['ts'] );
			self::assertLessThanOrEqual( self::NOW + 60, $item['ts'] );
		}
		if ( array_key_exists( 'p', $item ) ) {
			self::assertIsArray( $item['p'] );
			self::assertLessThanOrEqual( Limits::MAX_PROPS, count( $item['p'] ) );
			foreach ( $item['p'] as $key => $value ) {
				self::assertTrue( Limits::is_prop_key( (string) $key ), 'property key ' . $key );
				self::assertTrue( is_string( $value ) || is_int( $value ) || is_float( $value ) || is_bool( $value ), 'scalar property ' . $key );
				if ( is_string( $value ) ) {
					self::assertLessThanOrEqual( Limits::MAX_PROP_STRING, Limits::utf16_length( $value ) );
				}
			}
		}
		self::assertNotFalse( json_encode( $item ) );
	}

	private static function builder( bool $items = true, bool $codes = true, ?\Closure $names = null ): PayloadBuilder {
		return new PayloadBuilder( new OrderRef( OrderFixtures::SECRET ), $items, $codes, $names );
	}

	private static function row( string $op = Row::OP_SALE, string $ref = '' ): Row {
		$row         = new Row( 101, $op, $ref, Row::DUE, self::NOW );
		$row->sid    = OrderFixtures::SID;
		$row->sid_at = self::NOW - 120;
		return $row;
	}

	public function test_purchase_has_value_currency_reference_and_ten_properties(): void {
		$items = self::builder()->sale( self::row(), OrderFixtures::order(), true, self::NOW );
		$this->assertCount( 3, $items );
		$main = $items[0];
		$this->assertSame( PayloadBuilder::ROLE_MAIN, $main['role'] );
		$this->assertSame(
			array(
				'tax'         => 9.56,
				'shipping'    => 4.9,
				'discount'    => 5.0,
				'coupon'      => 'spring10',
				'lines'       => 2,
				'units'       => 3,
				'payment'     => 'cod',
				'ship_method' => 'flat_rate',
				'item_ids'    => '11,12',
				'type'        => 'checkout',
			),
			$main['item']['p']
		);
		$this->assertSame( 59.9, $main['item']['val'], 'revenue is the total with tax and shipping' );
		foreach ( $items as $item ) {
			self::assert_engine_item( $item['item'] );
		}
		$line = $items[2]['item'];
		$this->assertSame(
			array(
				'id'      => 12,
				'variant' => 31,
				'sku'     => 'SKU-12-RED',
				'name'    => 'Example shirt',
				'qty'     => 1,
				'price'   => 30.0,
				'total'   => 30.0,
				'cur'     => 'EUR',
				'cat'     => 'Clothing',
			),
			$line['p']
		);
		$this->assertArrayNotHasKey( 'val', $line );
		$this->assertArrayNotHasKey( 'variant', $items[1]['item']['p'], 'no variant for a simple product' );
	}

	public function test_the_reference_is_never_the_bare_order_id(): void {
		$oid = self::builder()->sale( self::row(), OrderFixtures::order(), true, self::NOW )[0]['item']['oid'];
		$this->assertNotSame( '101', $oid );
		$this->assertMatchesRegularExpression( '/^101\.[0-9a-f]{10}$/D', $oid );
	}

	public function test_coupon_codes_switch_and_long_values_are_cut(): void {
		$order = OrderFixtures::order( array( 'coupons' => array( str_repeat( 'a', 100 ), str_repeat( 'b', 100 ) ) ) );
		$this->assertSame( 128, strlen( self::builder()->sale( self::row(), $order, true, self::NOW )[0]['item']['p']['coupon'] ) );
		$this->assertTrue( self::builder( true, false )->sale( self::row(), $order, true, self::NOW )[0]['item']['p']['coupon'] );
		$none = OrderFixtures::order( array( 'coupons' => array() ) );
		$this->assertFalse( self::builder( true, false )->sale( self::row(), $none, true, self::NOW )[0]['item']['p']['coupon'] );
		$this->assertArrayNotHasKey( 'coupon', self::builder()->sale( self::row(), $none, true, self::NOW )[0]['item']['p'] );

		$long = OrderFixtures::order(
			array(
				'lines' => array(
					array(
						'id'      => 1,
						'variant' => 0,
						'sku'     => '',
						'name'    => str_repeat( 'Ä', 200 ),
						'qty'     => 1,
						'price'   => 1.0,
						'total'   => 1.0,
						'cat'     => '',
					),
				),
			)
		);
		$line = self::builder()->sale( self::row(), $long, true, self::NOW )[1]['item'];
		self::assert_engine_item( $line );
		$this->assertSame( 128, mb_strlen( $line['p']['name'] ) );
		$this->assertArrayNotHasKey( 'sku', $line['p'], 'empty strings are left out' );
	}

	public function test_item_ids_keep_to_128_characters(): void {
		$lines = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$lines[] = array(
				'id'      => 100000 + $i,
				'variant' => 0,
				'sku'     => '',
				'name'    => 'x',
				'qty'     => 1,
				'price'   => 1.0,
				'total'   => 1.0,
				'cat'     => '',
			);
		}
		$ids = self::builder()->sale( self::row(), OrderFixtures::order( array( 'lines' => $lines ) ), false, self::NOW )[0]['item']['p']['item_ids'];
		$this->assertLessThanOrEqual( 128, strlen( $ids ) );
		$this->assertStringStartsWith( '100000,100001,', $ids );
		$this->assertCount( 18, explode( ',', $ids ) );
	}

	public function test_line_items_only_on_first_report_with_the_setting_and_without_the_no_items_flag(): void {
		$this->assertCount( 1, self::builder()->sale( self::row(), OrderFixtures::order(), false, self::NOW ) );
		$this->assertCount( 1, self::builder( false )->sale( self::row(), OrderFixtures::order(), true, self::NOW ) );
		$row        = self::row();
		$row->flags = Row::FLAG_NO_ITEMS;
		$this->assertCount( 1, self::builder()->sale( $row, OrderFixtures::order(), true, self::NOW ) );
	}

	public function test_objected_sale_carries_the_amount_only(): void {
		// An order of a visitor who opted out (or sent a privacy signal): only what the setting help, the readme and
		// the suggested privacy policy promise, an amount with its currency, the order reference and the time. No
		// session, no properties (tax, shipping, coupon codes, payment and shipping method, product ids), and no
		// purchase_item line events, whatever the line item and coupon settings say.
		foreach ( array( Row::FLAG_OBJECTED, Row::FLAG_OBJECTED | Row::FLAG_SIGNAL ) as $flags ) {
			$row        = self::row();
			$row->flags = $flags;
			$order      = OrderFixtures::order( array( 'coupons' => array( 'WELCOME10' ) ) );
			$items      = self::builder( true, true )->sale( $row, $order, true, self::NOW );
			$this->assertCount( 1, $items, 'no purchase_item events' );
			$this->assertSame( PayloadBuilder::ROLE_MAIN, $items[0]['role'] );
			$this->assertSame(
				array(
					'name' => 'purchase',
					'val'  => 59.9,
					'cur'  => 'EUR',
					'oid'  => ( new OrderRef( OrderFixtures::SECRET ) )->for_order( 101 ),
					'ts'   => self::NOW - 600,
				),
				$items[0]['item']
			);
			self::assert_engine_item( $items[0]['item'] );
		}
		$row        = self::row();
		$row->flags = Row::FLAG_OBJECTED | Row::FLAG_NO_TS;
		$this->assertSame( array( 'name', 'val', 'cur', 'oid' ), array_keys( self::builder()->sale( $row, OrderFixtures::order(), true, self::NOW )[0]['item'] ) );
		$row->flags = Row::FLAG_SIGNAL;
		$this->assertArrayHasKey( 'p', self::builder()->sale( $row, OrderFixtures::order(), true, self::NOW )[0]['item'], 'a signal alone is not an objection' );
	}

	public function test_session_rules(): void {
		$row = self::row();
		$this->assertSame( OrderFixtures::SID, PayloadBuilder::session( $row, self::NOW ) );
		$row->sid_at = self::NOW - Limits::SESSION_ID_TTL + 1;
		$this->assertSame( OrderFixtures::SID, PayloadBuilder::session( $row, self::NOW ) );
		$row->sid_at = self::NOW - Limits::SESSION_ID_TTL;
		$this->assertNull( PayloadBuilder::session( $row, self::NOW ), 'valid for 24 hours' );
		$row->sid_at = self::NOW;
		$row->flags  = Row::FLAG_OBJECTED;
		$this->assertNull( PayloadBuilder::session( $row, self::NOW ), 'never for a shopper who objected' );
		$row->flags = 0;
		$row->sid   = "abcdefghij0123456789\n";
		$this->assertNull( PayloadBuilder::session( $row, self::NOW ) );
		$row->sid    = OrderFixtures::SID;
		$row->sid_at = null;
		$this->assertNull( PayloadBuilder::session( $row, self::NOW ) );
	}

	public function test_no_ts_flag_and_future_times(): void {
		$row        = self::row();
		$row->flags = Row::FLAG_NO_TS;
		$items      = self::builder()->sale( $row, OrderFixtures::order(), true, self::NOW );
		foreach ( $items as $item ) {
			$this->assertArrayNotHasKey( 'ts', $item['item'] );
		}
		$future = self::builder()->sale( self::row(), OrderFixtures::order( array( 'created' => self::NOW + 999 ) ), true, self::NOW );
		$this->assertSame( self::NOW, $future[0]['item']['ts'] );
	}

	public function test_refund_void_and_placed_items(): void {
		$reported = new ReportedState();
		$reported->record_sale( 'order_paid', '101.abcdef0123', 59.9, 'EUR', self::NOW - 60 );
		$refund = self::builder()->refund( self::row( Row::OP_REFUND, '77' ), $reported, 12.345, self::NOW - 5, self::NOW );
		self::assert_engine_item( $refund );
		$this->assertSame(
			array(
				'name'   => 'order_paid',
				'oid'    => '101.abcdef0123',
				'rid'    => '77',
				'refund' => 12.345,
				'cur'    => 'EUR',
				'ts'     => self::NOW - 5,
			),
			$refund,
			'a refund uses the stored name and reference'
		);
		$void = self::builder()->void( 'order_paid', '101.abcdef0123' );
		self::assert_engine_item( $void );

		$placed = self::builder()->placed( self::row( Row::OP_PLACED ), OrderFixtures::order(), self::NOW );
		$this->assertCount( 2, $placed );
		foreach ( $placed as $item ) {
			self::assert_engine_item( $item );
			$this->assertArrayNotHasKey( 'val', $item );
		}
		$digital = self::builder()->placed( self::row( Row::OP_PLACED ), OrderFixtures::order( array( 'ship_methods' => array() ) ), self::NOW );
		$this->assertSame( array( 'add_payment_info' ), array_column( $digital, 'name' ) );
		$no_sid      = self::row( Row::OP_PLACED );
		$no_sid->sid = null;
		$this->assertSame( array(), self::builder()->placed( $no_sid, OrderFixtures::order(), self::NOW ) );
	}

	public function test_names_filter_is_validated(): void {
		$renamed = self::builder( true, true, static fn( string $event ): string => 'purchase' === $event ? 'order_paid' : $event );
		$this->assertSame( 'order_paid', $renamed->sale( self::row(), OrderFixtures::order(), true, self::NOW )[0]['item']['name'] );
		$broken = self::builder( true, true, static fn( string $event ): string => '_reserved' );
		$this->assertSame( 'purchase', $broken->name( 'purchase' ) );
	}

	public function test_no_personal_data_in_any_item(): void {
		$items = self::builder()->sale( self::row(), OrderFixtures::order(), true, self::NOW );
		$json  = (string) json_encode( $items );
		foreach ( array( 'email', 'phone', 'address', 'first_name', 'last_name', 'billing', '@example.com' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $json );
		}
	}
}
