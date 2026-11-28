<?php
/**
 * Scheduler that records requests.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;

final class FakeScheduler implements Scheduler {

	/** @var list<int> */
	public array $flushes = array();

	public int $cleanups = 0;

	public function flush_at( int $at, bool $force = false ): void {
		$this->flushes[] = $at;
	}

	public function ensure_cleanup( int $now ): void {
		++$this->cleanups;
	}

	public function last(): ?int {
		return array() === $this->flushes ? null : $this->flushes[ count( $this->flushes ) - 1 ];
	}
}
