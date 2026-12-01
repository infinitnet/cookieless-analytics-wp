<?php
/**
 * A class that does not implement the module interface.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes;

final class NotAModule {

	public static int $built = 0;

	public function __construct() {
		++self::$built;
	}
}
