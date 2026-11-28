<?php
/**
 * Action Scheduler with a WP-Cron fallback.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

/**
 * Schedules the runner on Action Scheduler, group `cookieless-analytics`. Action Scheduler ships with
 * WooCommerce, and orders only exist with WooCommerce; WP-Cron is the fallback when its functions are missing
 * (for example while it has not loaded yet). Nothing runs inside the request that schedules: Action Scheduler
 * and WP-Cron run actions in their own requests.
 *
 * A request asks at most once per due time, so a checkout that fires many order hooks costs one lookup.
 */
final class ActionScheduler implements Scheduler {

	/**
	 * Whether Action Scheduler is used; null detects it on each call.
	 *
	 * @var bool|null
	 */
	private ?bool $use_action_scheduler;

	/**
	 * Earliest time asked for in this request.
	 *
	 * @var int|null
	 */
	private ?int $asked = null;

	/**
	 * Whether the cleanup was checked in this request.
	 *
	 * @var bool
	 */
	private bool $cleanup_checked = false;

	/**
	 * Constructor.
	 *
	 * @param bool|null $use_action_scheduler Force Action Scheduler (true) or WP-Cron (false); null detects it.
	 */
	public function __construct( ?bool $use_action_scheduler = null ) {
		$this->use_action_scheduler = $use_action_scheduler;
	}

	/**
	 * Makes sure a flush runs by the given time.
	 *
	 * @param int  $at    Time.
	 * @param bool $force Whether to skip the per request memo.
	 */
	public function flush_at( int $at, bool $force = false ): void {
		if ( ! $force && null !== $this->asked && $this->asked <= $at ) {
			return;
		}
		$this->asked = null === $this->asked ? $at : min( $this->asked, $at );
		if ( $this->action_scheduler() ) {
			// An int is the time of the next pending flush; true means one is running and none is pending.
			$next = as_next_scheduled_action( self::FLUSH, array(), self::GROUP );
			if ( is_int( $next ) && $next <= $at ) {
				return;
			}
			if ( is_int( $next ) ) {
				as_unschedule_all_actions( self::FLUSH, array(), self::GROUP );
			}
			// While a flush runs the answer is true even when its successor is pending: look for one at or
			// before the asked time, so busy requests do not add a successor each.
			if ( true === $next && self::pending_by( $at ) ) {
				return;
			}
			// Unique only when nothing runs: Action Scheduler also refuses a unique action while one is running,
			// and a running flush must be able to schedule its successor.
			as_schedule_single_action( $at, self::FLUSH, array(), self::GROUP, false === $next );
			return;
		}
		$next = wp_next_scheduled( self::FLUSH );
		if ( false !== $next && $next <= $at ) {
			return;
		}
		if ( false !== $next ) {
			wp_clear_scheduled_hook( self::FLUSH );
		}
		wp_schedule_single_event( $at, self::FLUSH );
	}

	/**
	 * Whether a pending flush is due at or before a time.
	 *
	 * @param int $at Time.
	 */
	private static function pending_by( int $at ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'         => self::FLUSH,
				'group'        => self::GROUP,
				'status'       => 'pending',
				'date'         => $at,
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);
		return is_array( $ids ) && array() !== $ids;
	}

	/**
	 * Makes sure the daily cleanup is scheduled.
	 *
	 * @param int $now Current time.
	 */
	public function ensure_cleanup( int $now ): void {
		if ( $this->cleanup_checked ) {
			return;
		}
		$this->cleanup_checked = true;
		if ( $this->action_scheduler() ) {
			if ( false === as_next_scheduled_action( self::CLEANUP, array(), self::GROUP ) ) {
				as_schedule_recurring_action( $now + 3600, 86400, self::CLEANUP, array(), self::GROUP, true );
			}
			return;
		}
		if ( false === wp_next_scheduled( self::CLEANUP ) ) {
			wp_schedule_event( $now + 3600, 'daily', self::CLEANUP );
		}
	}

	/**
	 * Removes every scheduled action of the queue (uninstall, tests).
	 */
	public static function unschedule_all(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::FLUSH, array(), self::GROUP );
			as_unschedule_all_actions( self::CLEANUP, array(), self::GROUP );
		}
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::FLUSH );
			wp_clear_scheduled_hook( self::CLEANUP );
		}
	}

	/**
	 * Whether Action Scheduler is used.
	 *
	 * @return bool
	 */
	private function action_scheduler(): bool {
		return $this->use_action_scheduler ?? self::has_action_scheduler();
	}

	/**
	 * Whether the Action Scheduler functions used here exist.
	 *
	 * @return bool
	 */
	private static function has_action_scheduler(): bool {
		return function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) && function_exists( 'as_unschedule_all_actions' ) && function_exists( 'as_schedule_recurring_action' );
	}
}
