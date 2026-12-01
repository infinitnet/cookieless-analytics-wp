<?php
/**
 * A part of the plugin that registers its own hooks.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

use Infinitnet\CookielessAnalyticsWP\Plugin;

/**
 * Every class listed in `Plugin::MODULES`, and the boot classes the WooCommerce module loads, implements this.
 * Each is built without arguments and gets the plugin, which hands out the shared services.
 */
interface Module {

	/**
	 * Registers hooks. Called once, on `plugins_loaded`.
	 *
	 * @param Plugin $plugin Shared services.
	 */
	public function register( Plugin $plugin ): void;
}
