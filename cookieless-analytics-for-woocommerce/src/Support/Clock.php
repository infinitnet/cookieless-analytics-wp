<?php
/**
 * Source of the current time.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Current time in Unix seconds. Every class that decides by time takes a clock, so tests can fix it.
 */
interface Clock {

	/**
	 * Current Unix time in seconds.
	 *
	 * @return int
	 */
	public function now(): int;
}
