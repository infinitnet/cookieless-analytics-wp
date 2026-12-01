<?php
/**
 * Calls recorded by the scheduler function stubs.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

final class SchedulerCalls {

	/** @var list<array<int, mixed>> */
	public static array $calls = array();

	/** @var array<string, int|bool> Next run per hook: a time, or true while one runs. */
	public static array $next = array();

	/** @var array<string, list<int>> Times of the pending single actions per hook. */
	public static array $pending = array();

	/** @var list<int>|null Site ids of a network for the multisite stubs; null on a single site. */
	public static ?array $sites = null;

	/** @var list<int> Sites with an Action Scheduler table, for the multisite deactivation test. */
	public static array $as_sites = array();

	public static function reset(): void {
		self::$calls    = array();
		self::$next     = array();
		self::$pending  = array();
		self::$sites    = null;
		self::$as_sites = array();
	}
}
