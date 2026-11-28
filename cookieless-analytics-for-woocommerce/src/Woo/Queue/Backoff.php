<?php
/**
 * Retry delays of the outbox.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * After a network error, a timeout or a 5xx answer a row is tried again after a growing delay: 1 minute, then
 * doubled per attempt, at most 24 hours. A row that still fails 7 days after it was created is given up.
 * A 429 answer is not an attempt: the runner waits `Retry-After` instead.
 */
final class Backoff {

	/** First delay in seconds. */
	public const FIRST = 60;

	/** Longest delay in seconds. */
	public const MAX = 86400;

	/**
	 * Delay before the next try.
	 *
	 * @param int $attempts Failed attempts so far, at least 1.
	 * @return int Seconds.
	 */
	public static function delay( int $attempts ): int {
		$attempts = max( 1, $attempts );
		if ( $attempts > 20 ) {
			return self::MAX;
		}
		return min( self::MAX, self::FIRST * ( 2 ** ( $attempts - 1 ) ) );
	}

	/**
	 * Whether a failing row is given up.
	 *
	 * @param int $created Creation time of the row.
	 * @param int $now     Current time.
	 * @return bool
	 */
	public static function give_up( int $created, int $now ): bool {
		return $now - $created >= Limits::RETRY_GIVE_UP;
	}
}
