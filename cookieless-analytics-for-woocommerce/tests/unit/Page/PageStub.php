<?php
/**
 * State of the WordPress function stubs the Page tests use.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

final class PageStub {

	/** @var array<string, callable> Filter callbacks by hook. */
	public static array $filters = array();

	/** @var list<string> Filters asked. */
	public static array $filters_asked = array();

	/** @var list<array{0: string, 1: mixed, 2: int, 3: int}> Actions added. */
	public static array $hooks = array();

	public static function reset(): void {
		self::$filters       = array();
		self::$filters_asked = array();
		self::$hooks         = array();
	}

	/**
	 * Loads the stubs once.
	 */
	public static function load(): void {
		require_once __DIR__ . '/functions.php';
		self::reset();
	}
}
