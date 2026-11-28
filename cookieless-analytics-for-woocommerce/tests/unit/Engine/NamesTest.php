<?php
/**
 * Public names derived from the namespace.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Engine;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NamesTest extends TestCase {

	public function test_default_namespace(): void {
		$names = new Names();
		self::assertSame( '__ec', $names->namespace );
		self::assertSame( '__ecq', $names->queue );
		self::assertSame( '__ec:ready', $names->ready_event );
		self::assertSame( 'data-ec-', $names->attr_prefix );
		self::assertSame( 'data-ec-event', $names->attr_event );
		self::assertSame( 'data-ec-prop-', $names->attr_prop_prefix );
		self::assertSame( 'data-ec-ignore', $names->attr_ignore );
		self::assertSame( 'data-ec-key', $names->attr_key );
		self::assertSame( 'data-ec-optout', $names->attr_optout );
		self::assertSame( 'data-ec-optout-off', $names->attr_optout_off );
		self::assertSame( 'data-ec-optout-on', $names->attr_optout_on );
		self::assertSame( 'data-ec-optout-state', $names->attr_optout_state );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function namespaces(): array {
		return array(
			'custom'                 => array( '__shop', '__shop', 'data-shop-' ),
			'mixed case underscores' => array( '_My_Ns', '_My_Ns', 'data-my-ns-' ),
			'no leading underscore'  => array( 'abc', 'abc', 'data-abc-' ),
			'only underscores'       => array( '___', '___', 'data-ec-' ),
			'padded'                 => array( '  __x1  ', '__x1', 'data-x1-' ),
			'forbidden word'         => array( '__track', '__ec', 'data-ec-' ),
			'forbidden any case'     => array( '__Stats', '__ec', 'data-ec-' ),
			'too long'               => array( '_' . str_repeat( 'a', 16 ), '__ec', 'data-ec-' ),
			'too short'              => array( 'a', '__ec', 'data-ec-' ),
			'digit first'            => array( '9ab', '__ec', 'data-ec-' ),
			'dash'                   => array( '__a-b', '__ec', 'data-ec-' ),
		);
	}

	#[DataProvider( 'namespaces' )]
	public function test_namespace_derivation( string $input, string $namespace, string $prefix ): void {
		$names = new Names( $input );
		self::assertSame( $namespace, $names->namespace );
		self::assertSame( $namespace . 'q', $names->queue );
		self::assertSame( $prefix, $names->attr_prefix );
	}

	public function test_neutral_words(): void {
		self::assertTrue( Names::is_neutral( 'cawp-page' ) );
		self::assertFalse( Names::is_neutral( 'cookieless-analytics-for-woocommerce' ) );
		self::assertFalse( Names::is_neutral( 'my-Beacon' ) );
		self::assertFalse( Names::is_neutral( 'collector' ) );
	}
}
