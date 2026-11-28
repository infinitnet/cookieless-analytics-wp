<?php
/**
 * Module that records its registration.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes;

use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module;

final class FakeModule implements Module {

	public static int $registrations = 0;

	public ?Plugin $plugin = null;

	public function register( Plugin $plugin ): void {
		++self::$registrations;
		$this->plugin = $plugin;
	}
}
