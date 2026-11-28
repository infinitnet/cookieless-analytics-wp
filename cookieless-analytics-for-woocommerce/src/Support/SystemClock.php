<?php
/**
 * Clock backed by the system time.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * The real clock.
 */
final class SystemClock implements Clock {

	/**
	 * Current Unix time in seconds.
	 *
	 * @return int
	 */
	public function now(): int {
		return time();
	}
}
