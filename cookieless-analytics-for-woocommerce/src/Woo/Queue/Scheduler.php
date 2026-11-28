<?php
/**
 * Schedules the queue runner.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

/**
 * Background jobs of the queue: one pending `cawp_flush` at a time, and a daily `cawp_cleanup`.
 * `ActionScheduler` runs them on Action Scheduler (bundled with WooCommerce) and falls back to WP-Cron.
 */
interface Scheduler {

	/** Hook of the queue runner. */
	public const FLUSH = 'cawp_flush';

	/** Hook of the daily cleanup. */
	public const CLEANUP = 'cawp_cleanup';

	/** Action Scheduler group. */
	public const GROUP = 'cookieless-analytics';

	/**
	 * Makes sure a flush runs at the given time or earlier. A pending flush that runs later is moved; a flush
	 * that runs right now does not count: the new one runs after it.
	 *
	 * @param int  $at    Time.
	 * @param bool $force Whether to ask again even when this request already asked for this time or earlier (the
	 *                    runner itself, which may run several times in one request).
	 */
	public function flush_at( int $at, bool $force = false ): void;

	/**
	 * Makes sure the daily cleanup is scheduled.
	 *
	 * @param int $now Current time.
	 */
	public function ensure_cleanup( int $now ): void;
}
