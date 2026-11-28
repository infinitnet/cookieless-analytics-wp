<?php
/**
 * Tests of the REST answer filter for the reported state.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\RestMeta;
use PHPUnit\Framework\TestCase;

final class RestMetaTest extends TestCase {

	private static function response( array $data ): object {
		return new class( $data ) {
			public function __construct( private array $data ) {
			}
			public function get_data(): array {
				return $this->data;
			}
			public function set_data( array $data ): void {
				$this->data = $data;
			}
		};
	}

	private static function meta( string $key ): object {
		return new class( $key ) {
			public function __construct( private string $key ) {
			}
			public function get_data(): array {
				return array(
					'id'    => 7,
					'key'   => $this->key,
					'value' => 'x',
				);
			}
		};
	}

	public function test_the_reported_state_is_removed_from_an_order_answer(): void {
		$keep     = self::meta( '_shop_note' );
		$response = self::response(
			array(
				'id'        => 101,
				'meta_data' => array(
					self::meta( ReportedState::META_KEY ),
					$keep,
					array(
						'key'   => ReportedState::META_KEY,
						'value' => array( 'ref' => '101.0123456789' ),
					),
					array(
						'key'   => 'gift_note',
						'value' => 'hi',
					),
				),
			)
		);
		$out      = RestMeta::hide( $response );
		$this->assertSame( $response, $out );
		$meta = $out->get_data()['meta_data'];
		$this->assertCount( 2, $meta );
		$this->assertSame( $keep, $meta[0] );
		$this->assertSame( 'gift_note', $meta[1]['key'] );
		$this->assertStringNotContainsString( '0123456789', (string) json_encode( $out->get_data() ) );
		$this->assertSame( 101, $out->get_data()['id'] );
	}

	public function test_other_answers_pass_unchanged(): void {
		$this->assertSame( 'text', RestMeta::hide( 'text' ) );
		$response = self::response( array( 'id' => 5 ) );
		$this->assertSame( array( 'id' => 5 ), RestMeta::hide( $response )->get_data() );
	}
}
