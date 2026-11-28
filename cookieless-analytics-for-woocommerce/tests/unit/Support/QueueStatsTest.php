<?php
/**
 * Queue figures snapshot.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;
use PHPUnit\Framework\TestCase;

final class QueueStatsTest extends TestCase {

	public function test_empty_snapshot(): void {
		$stats = new QueueStats();
		self::assertSame( array( 'held' => 0, 'due' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0 ), $stats->counts );
		self::assertSame( 0, $stats->waiting() );
		self::assertNull( $stats->oldest_age( 100 ) );
		self::assertNull( $stats->unattributed_share() );
		self::assertFalse( $stats->paused );
		self::assertSame( '', $stats->last_error );
	}

	public function test_figures(): void {
		$stats = new QueueStats( array( 'held' => 2, 'due' => 3, 'failed' => 1, 'bogus' => 9, 'sent' => -4 ), 1000, '429', 1500, true, 1, 4 );
		self::assertSame( array( 'held' => 2, 'due' => 3, 'sent' => 0, 'failed' => 1, 'skipped' => 0 ), $stats->counts );
		self::assertSame( 5, $stats->waiting() );
		self::assertSame( 600, $stats->oldest_age( 1600 ) );
		self::assertSame( 0, $stats->oldest_age( 900 ) );
		self::assertSame( 0.25, $stats->unattributed_share() );
		self::assertTrue( $stats->paused );
		self::assertSame( '429', $stats->last_error );
		self::assertSame( 1500, $stats->last_error_at );
	}
}
