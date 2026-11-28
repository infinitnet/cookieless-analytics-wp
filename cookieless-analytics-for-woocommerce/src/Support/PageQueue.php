<?php
/**
 * Events the current page hands to the engine script.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * The footer queue: everything the server tells the page ends up as a push to `window.<ns>q`, printed once at
 * `wp_footer`. Store page events and session queue entries are added here; the front end prints them.
 */
interface PageQueue {

	/**
	 * Adds an event.
	 *
	 * @param string                               $name             Event name.
	 * @param array<string, string|int|float|bool> $props            Properties; cleaned to the engine's limits.
	 * @param bool                                 $first_navigation Whether the page skips it on reload and on back or forward navigation.
	 * @return bool False when the event was dropped (invalid name, queue closed or full).
	 */
	public function push( string $name, array $props = array(), bool $first_navigation = false ): bool;

	/**
	 * Queued entries in order.
	 *
	 * @return list<array{name: string, props: array<string, string|int|float|bool>, first_navigation: bool}>
	 */
	public function entries(): array;

	/**
	 * Returns the entries and closes the queue: later pushes are dropped, so nothing is added after printing.
	 *
	 * @return list<array{name: string, props: array<string, string|int|float|bool>, first_navigation: bool}>
	 */
	public function drain(): array;
}
