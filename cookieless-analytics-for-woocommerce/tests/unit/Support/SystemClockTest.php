<?php
/**
 * System clock.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\SystemClock;
use PHPUnit\Framework\TestCase;

final class SystemClockTest extends TestCase {

	public function test_now_is_the_system_time(): void {
		$before = time();
		$now    = ( new SystemClock() )->now();
		self::assertGreaterThanOrEqual( $before, $now );
		self::assertLessThanOrEqual( time(), $now );
	}
}
