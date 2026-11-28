<?php
/**
 * State of the WordPress stubs of the order module tests.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

final class OrdersWp {

	/** @var list<array{0: string, 1: mixed, 2: int, 3: int}> */
	public static array $actions = array();

	public static bool $can = true;

	public static bool $nonce_ok = true;

	/** @var list<string> */
	public static array $nonces = array();

	/** @var list<string> */
	public static array $redirects = array();

	public static function reset(): void {
		self::$actions   = array();
		self::$can       = true;
		self::$nonce_ok  = true;
		self::$nonces    = array();
		self::$redirects = array();
	}

	/**
	 * Hook names registered.
	 *
	 * @return list<string>
	 */
	public static function hooks(): array {
		return array_column( self::$actions, 0 );
	}
}
