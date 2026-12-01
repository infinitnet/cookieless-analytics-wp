<?php
/**
 * Engine limits and value patterns.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Engine;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LimitsTest extends TestCase {

	/**
	 * @return array<string, array{string, mixed, bool}>
	 */
	public static function patterns(): array {
		$secret = str_repeat( 'Ab_-9', 8 ) . 'xyz';
		return array(
			'sid'                     => array( 'is_sid', 'abcdefghij0123456789', true ),
			'sid uppercase'           => array( 'is_sid', 'ABCDEFGHIJ0123456789', false ),
			'sid short'               => array( 'is_sid', 'abc', false ),
			'sid not a string'        => array( 'is_sid', 12345, false ),
			'site key'                => array( 'is_site_key', 'k1234567890123456789', true ),
			'site key with newline'   => array( 'is_site_key', "k1234567890123456789\n", false ),
			'site id'                 => array( 'is_site_id', 'shop-example', true ),
			'site id too long'        => array( 'is_site_id', str_repeat( 'a', 33 ), false ),
			'site id underscore'      => array( 'is_site_id', 'shop_example', false ),
			'api key'                 => array( 'is_api_key', 'ab12cd34.' . $secret, true ),
			'api key prefix caps'     => array( 'is_api_key', 'AB12CD34.' . $secret, false ),
			'api key short secret'    => array( 'is_api_key', 'ab12cd34.' . substr( $secret, 1 ), false ),
			'proxy secret'            => array( 'is_proxy_secret', $secret, true ),
			'proxy secret with dot'   => array( 'is_proxy_secret', 'a.' . substr( $secret, 2 ), false ),
			'proxy secret is api key' => array( 'is_proxy_secret', 'ab12cd34.' . $secret, false ),
			'event name'              => array( 'is_event_name', 'add_to_cart', true ),
			'event name with space'   => array( 'is_event_name', 'view item: list-1.2', true ),
			'event name reserved'     => array( 'is_event_name', '_outbound', false ),
			'event name too long'     => array( 'is_event_name', str_repeat( 'a', 65 ), false ),
			'event name slash'        => array( 'is_event_name', 'a/b', false ),
			'prop key'                => array( 'is_prop_key', 'ship_method', true ),
			'prop key dash'           => array( 'is_prop_key', 'ship-method', false ),
			'oid'                     => array( 'is_oid', '1042.0a1b2c3d4e', true ),
			'oid too long'            => array( 'is_oid', str_repeat( '1', 65 ), false ),
			'currency'                => array( 'is_currency', 'EUR', true ),
			'currency lowercase'      => array( 'is_currency', 'eur', false ),
			'country'                 => array( 'is_country', 'DE', true ),
			'country unknown'         => array( 'is_country', 'XX', false ),
			'value int'               => array( 'is_value', 10, true ),
			'value float'             => array( 'is_value', 19.99, true ),
			'value negative'          => array( 'is_value', -1, false ),
			'value too large'         => array( 'is_value', 1000000000.01, false ),
			'value infinite'          => array( 'is_value', INF, false ),
			'value string'            => array( 'is_value', '10', false ),
		);
	}

	#[DataProvider( 'patterns' )]
	public function test_patterns( string $method, mixed $value, bool $expected ): void {
		self::assertSame( $expected, Limits::$method( $value ) );
	}

	public function test_cut_counts_utf16_units_and_never_splits_a_character(): void {
		// An emoji is 4 bytes in UTF-8 and 2 units in JavaScript.
		$value = str_repeat( 'a', 127 ) . "\u{1F600}";
		self::assertSame( 129, Limits::utf16_length( $value ) );
		self::assertSame( str_repeat( 'a', 127 ), Limits::cut( $value ) );

		$value = str_repeat( 'a', 126 ) . "\u{1F600}b";
		self::assertSame( str_repeat( 'a', 126 ) . "\u{1F600}", Limits::cut( $value ) );
		self::assertSame( 128, Limits::utf16_length( Limits::cut( $value ) ) );

		$umlaut = str_repeat( 'ä', 200 );
		self::assertSame( 128, Limits::utf16_length( Limits::cut( $umlaut ) ) );
	}

	public function test_cut_removes_control_characters_and_rejects_invalid_utf8(): void {
		self::assertSame( 'a b', Limits::cut( "  a\x00b\n " ) );
		self::assertSame( '', Limits::cut( "a\xC3\x28" ) );
		self::assertSame( 'abc', Limits::cut( 'abcdef', 3 ) );
	}

	public function test_clean_props_follows_the_engine_rules_but_cuts_long_strings(): void {
		$props = array(
			'id'       => 42,
			'price'    => 19.5,
			'gift'     => false,
			'name'     => str_repeat( 'n', 300 ),
			'bad-key'  => 'x',
			'nan'      => NAN,
			'list'     => array( 1 ),
			'none'     => null,
			'empty'    => "\n",
			'7'        => 'numeric key',
			'k4'       => 'four',
			'k5'       => 'five',
			'k6'       => 'six',
			'k7'       => 'seven',
			'k8'       => 'eight',
			'k9'       => 'nine',
			'overflow' => 'eleventh',
		);
		$clean = Limits::clean_props( $props );
		self::assertCount( 10, $clean );
		self::assertSame( 42, $clean['id'] );
		self::assertSame( 19.5, $clean['price'] );
		self::assertFalse( $clean['gift'] );
		self::assertSame( str_repeat( 'n', 128 ), $clean['name'] );
		self::assertSame( 'numeric key', $clean['7'] );
		self::assertArrayNotHasKey( 'bad-key', $clean );
		self::assertArrayNotHasKey( 'nan', $clean );
		self::assertArrayNotHasKey( 'list', $clean );
		self::assertArrayNotHasKey( 'none', $clean );
		self::assertArrayNotHasKey( 'empty', $clean );
		self::assertArrayNotHasKey( 'overflow', $clean );
	}

	public function test_batch_limits_match_the_engine(): void {
		self::assertSame( 20, Limits::MAX_EVENTS_PER_CALL );
		self::assertSame( Limits::MAX_EVENTS_PER_CALL - 1, Limits::MAX_LINE_ITEMS );
		self::assertSame( 86400, Limits::SESSION_ID_TTL );
		self::assertSame( 6 * 86400, Limits::CORRECTION_WINDOW );
	}
}
