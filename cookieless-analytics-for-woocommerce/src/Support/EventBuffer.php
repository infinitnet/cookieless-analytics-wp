<?php
/**
 * In memory page queue.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * The default PageQueue of a request: validates names, cleans properties and keeps the entries until the front
 * end drains them at `wp_footer`.
 */
final class EventBuffer implements PageQueue {

	/** Most entries one page carries. */
	public const MAX_ENTRIES = 50;

	/**
	 * Entries.
	 *
	 * @var list<array{name: string, props: array<string, string|int|float|bool>, first_navigation: bool}>
	 */
	private array $entries = array();

	/**
	 * Whether drain() ran.
	 *
	 * @var bool
	 */
	private bool $closed = false;

	/**
	 * Adds an event.
	 *
	 * @param string                               $name             Event name.
	 * @param array<string, string|int|float|bool> $props            Properties.
	 * @param bool                                 $first_navigation Whether the page skips it on reload.
	 * @return bool
	 */
	public function push( string $name, array $props = array(), bool $first_navigation = false ): bool {
		if ( $this->closed || ! Limits::is_event_name( $name ) || count( $this->entries ) >= self::MAX_ENTRIES ) {
			return false;
		}
		$this->entries[] = array(
			'name'             => $name,
			'props'            => Limits::clean_props( $props ),
			'first_navigation' => $first_navigation,
		);
		return true;
	}

	/**
	 * Queued entries in order.
	 *
	 * @return list<array{name: string, props: array<string, string|int|float|bool>, first_navigation: bool}>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Returns the entries and closes the queue.
	 *
	 * @return list<array{name: string, props: array<string, string|int|float|bool>, first_navigation: bool}>
	 */
	public function drain(): array {
		$this->closed  = true;
		$entries       = $this->entries;
		$this->entries = array();
		return $entries;
	}
}
