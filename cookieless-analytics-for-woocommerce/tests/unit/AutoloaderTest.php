<?php
/**
 * Autoloader mapping.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit;

use Infinitnet\CookielessAnalyticsWP\Autoloader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutoloaderTest extends TestCase {

	public function test_maps_a_nested_class_to_its_file(): void {
		$loader = new Autoloader( 'Infinitnet\\CookielessAnalyticsWP\\', '/base/src/' );
		self::assertSame( '/base/src/Woo/Orders/Reconciler.php', $loader->path_for( 'Infinitnet\\CookielessAnalyticsWP\\Woo\\Orders\\Reconciler' ) );
		self::assertSame( '/base/src/Plugin.php', $loader->path_for( '\\Infinitnet\\CookielessAnalyticsWP\\Plugin' ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function foreign_names(): array {
		return array(
			'other namespace'  => array( 'Other\\Vendor\\Thing' ),
			'prefix only'      => array( 'Infinitnet\\CookielessAnalyticsWP\\' ),
			'similar prefix'   => array( 'Infinitnet\\CookielessAnalyticsWPX\\Thing' ),
			'path traversal'   => array( 'Infinitnet\\CookielessAnalyticsWP\\..\\Thing' ),
			'digit first part' => array( 'Infinitnet\\CookielessAnalyticsWP\\9Thing' ),
		);
	}

	#[DataProvider( 'foreign_names' )]
	public function test_ignores_names_outside_the_prefix( string $class_name ): void {
		$loader = new Autoloader( 'Infinitnet\\CookielessAnalyticsWP', '/base/src' );
		self::assertSame( '', $loader->path_for( $class_name ) );
	}

	public function test_loads_a_real_class(): void {
		self::assertTrue( class_exists( \Infinitnet\CookielessAnalyticsWP\Plugin::class ) );
	}
}
