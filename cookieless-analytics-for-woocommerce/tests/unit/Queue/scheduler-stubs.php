<?php
/**
 * Action Scheduler and WP-Cron function stubs (global, as the real ones), recording into SchedulerCalls.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\SchedulerCalls;

if ( ! function_exists( 'as_next_scheduled_action' ) ) {
	function as_next_scheduled_action( string $hook, ?array $args = null, string $group = '' ): int|bool {
		SchedulerCalls::$calls[] = array( 'as_next', $hook, $group );
		return SchedulerCalls::$next[ $hook ] ?? false;
	}
}

if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
		SchedulerCalls::$calls[] = array( 'as_single', $hook, $timestamp, $group, $unique );
		SchedulerCalls::$next[ $hook ]      = $timestamp;
		SchedulerCalls::$pending[ $hook ][] = $timestamp;
		return 1;
	}
}

if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
	function as_get_scheduled_actions( array $args = array(), string $return_format = 'OBJECT' ): array {
		SchedulerCalls::$calls[] = array( 'as_get', $args['hook'] ?? '', $args['status'] ?? '', $args['date'] ?? null, $args['date_compare'] ?? '' );
		$found = array();
		foreach ( SchedulerCalls::$pending[ $args['hook'] ?? '' ] ?? array() as $i => $at ) {
			if ( ! isset( $args['date'] ) || $at <= $args['date'] ) {
				$found[] = $i + 1;
			}
		}
		return array_slice( $found, 0, (int) ( $args['per_page'] ?? 5 ) );
	}
}

if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
	function as_schedule_recurring_action( int $timestamp, int $interval, string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
		SchedulerCalls::$calls[] = array( 'as_recurring', $hook, $timestamp, $interval, $group, $unique );
		SchedulerCalls::$next[ $hook ] = $timestamp;
		return 1;
	}
}

if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
	function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
		SchedulerCalls::$calls[] = array( 'as_unschedule', $hook, $group );
		unset( SchedulerCalls::$next[ $hook ], SchedulerCalls::$pending[ $hook ] );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( string $hook, array $args = array() ): int|false {
		SchedulerCalls::$calls[] = array( 'cron_next', $hook );
		$next = SchedulerCalls::$next[ $hook ] ?? false;
		return is_int( $next ) ? $next : false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = array(), bool $wp_error = false ): bool {
		SchedulerCalls::$calls[] = array( 'cron_single', $hook, $timestamp );
		SchedulerCalls::$next[ $hook ] = $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = array(), bool $wp_error = false ): bool {
		SchedulerCalls::$calls[] = array( 'cron_recurring', $hook, $timestamp, $recurrence );
		SchedulerCalls::$next[ $hook ] = $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( string $hook, array $args = array(), bool $wp_error = false ): int {
		SchedulerCalls::$calls[] = array( 'cron_clear', $hook );
		unset( SchedulerCalls::$next[ $hook ] );
		return 1;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool {
		return null !== SchedulerCalls::$sites;
	}
}

if ( ! function_exists( 'get_sites' ) ) {
	function get_sites( array $args = array() ): array {
		return SchedulerCalls::$sites ?? array();
	}
}

if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( int $id ): bool {
		SchedulerCalls::$calls[] = array( 'switch_to_blog', $id );
		if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && property_exists( $GLOBALS['wpdb'], 'prefix' ) ) {
			$GLOBALS['wpdb']->prefix = 1 === $id ? 'wp_' : 'wp_' . $id . '_';
		}
		return true;
	}
}

if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog(): bool {
		SchedulerCalls::$calls[] = array( 'restore_current_blog' );
		if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && property_exists( $GLOBALS['wpdb'], 'prefix' ) ) {
			$GLOBALS['wpdb']->prefix = 'wp_';
		}
		return true;
	}
}
