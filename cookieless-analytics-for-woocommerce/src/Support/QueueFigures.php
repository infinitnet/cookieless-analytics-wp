<?php
/**
 * Source of the queue figures.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Implemented by the outbox of the order module and registered with `Plugin::provide_queue_figures()`. The status
 * panel reads it through `Plugin::queue_figures()`, which is null while no queue exists (no WooCommerce).
 */
interface QueueFigures {

	/**
	 * A current snapshot.
	 *
	 * @return QueueStats
	 */
	public function figures(): QueueStats;
}
