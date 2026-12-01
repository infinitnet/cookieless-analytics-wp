<?php
/**
 * WooCommerce module gate.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Woo\Module;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WooModuleGateTest extends TestCase {

	/**
	 * @return array<string, array{string|null, string}>
	 */
	public static function versions(): array {
		return array(
			'not active'      => array( null, Module::STATUS_MISSING ),
			'empty'           => array( '  ', Module::STATUS_MISSING ),
			'minimum'         => array( '11.2', Module::STATUS_ACTIVE ),
			'minimum patch'   => array( '11.2.0', Module::STATUS_ACTIVE ),
			'newer'           => array( '11.3.1', Module::STATUS_ACTIVE ),
			'next major'      => array( '12.0.0', Module::STATUS_ACTIVE ),
			'previous minor'  => array( '11.1.9', Module::STATUS_TOO_OLD ),
			'old major'       => array( '9.9', Module::STATUS_TOO_OLD ),
		);
	}

	#[DataProvider( 'versions' )]
	public function test_gate( ?string $version, string $expected ): void {
		self::assertSame( $expected, Module::gate( $version, '11.2' ) );
	}
}
