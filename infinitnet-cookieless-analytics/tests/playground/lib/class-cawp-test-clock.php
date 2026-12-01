<?php
/**
 * A clock with a fixed offset for the store suites (backoff, session id age, correction window). Loaded only
 * after the plugin's Clock interface exists.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

use Infinitnet\CookielessAnalyticsWP\Support\Clock;

/**
 * Real time plus an offset in seconds.
 */
final class Cawp_Test_Clock implements Clock {

	/**
	 * Constructor.
	 *
	 * @param int $offset Seconds added to the real time.
	 */
	public function __construct( private int $offset ) {}

	/**
	 * Current Unix time in seconds, shifted.
	 *
	 * @return int
	 */
	public function now(): int {
		return time() + $this->offset;
	}
}
