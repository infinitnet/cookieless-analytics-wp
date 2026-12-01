<?php
/**
 * Clock that tests move by hand.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes;

use Infinitnet\CookielessAnalyticsWP\Support\Clock;

final class FakeClock implements Clock {

	public function __construct( public int $time = 1800000000 ) {
	}

	public function now(): int {
		return $this->time;
	}

	public function advance( int $seconds ): void {
		$this->time += $seconds;
	}
}
