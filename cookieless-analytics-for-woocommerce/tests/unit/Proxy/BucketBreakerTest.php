<?php
/**
 * Token bucket and circuit breaker.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Proxy;

use Infinitnet\CookielessAnalyticsWP\Proxy\Breaker;
use Infinitnet\CookielessAnalyticsWP\Proxy\TokenBucket;
use PHPUnit\Framework\TestCase;

final class BucketBreakerTest extends TestCase {

	public function test_bucket_allows_a_burst_then_refuses(): void {
		$bucket = new TokenBucket( 3, 1 );
		$state  = null;
		$now    = 1000.0;
		for ( $i = 0; $i < 3; $i++ ) {
			list( $ok, $state, $wait ) = $bucket->take( $state, $now );
			self::assertTrue( $ok, "take $i" );
			self::assertSame( 0.0, $wait );
		}
		list( $ok, $state, $wait ) = $bucket->take( $state, $now );
		self::assertFalse( $ok );
		self::assertEqualsWithDelta( 1.0, $wait, 0.001 );
	}

	public function test_bucket_refills_at_its_rate_up_to_the_capacity(): void {
		$bucket = new TokenBucket( 2, 0.5 );
		$state  = array(
			't'  => 0.0,
			'at' => 1000.0,
		);
		list( $ok ) = $bucket->take( $state, 1001.0 );
		self::assertFalse( $ok, 'half a token after one second' );
		list( $ok, $next ) = $bucket->take( $state, 1002.0 );
		self::assertTrue( $ok, 'one token after two seconds' );
		self::assertEqualsWithDelta( 0.0, $next['t'], 0.0001 );
		list( , $full ) = $bucket->take( $state, 99999.0 );
		self::assertEqualsWithDelta( 1.0, $full['t'], 0.0001, 'capped at the capacity, minus the one taken' );
	}

	public function test_bucket_ignores_a_clock_that_went_back_and_broken_state(): void {
		$bucket            = new TokenBucket( 2, 1 );
		list( $ok, $next ) = $bucket->take(
			array(
				't'  => 0.0,
				'at' => 2000.0,
			),
			1000.0
		);
		self::assertFalse( $ok, 'no tokens for time that ran backwards' );
		self::assertSame( 2000.0, $next['at'] );
		foreach ( array( null, 'x', array(), array( 't' => 'a' ), array( 't' => -50, 'at' => 1000.0 ) ) as $bad ) {
			list( $ok ) = $bucket->take( $bad, 1000.0 );
			self::assertSame( ! is_array( $bad ) || ! isset( $bad['at'] ), $ok, (string) json_encode( $bad ) );
		}
		self::assertSame( 61, ( new TokenBucket( 20, 0.33 ) )->full_after() );
	}

	public function test_breaker_opens_after_the_threshold(): void {
		$b     = new Breaker();
		$state = null;
		for ( $i = 1; $i < Breaker::THRESHOLD; $i++ ) {
			$state = $b->failure( $state, 1000.0 + $i );
			self::assertFalse( $b->is_open( $state ), "failure $i" );
			self::assertTrue( $b->allow( $state, 1000.0 + $i )[0] );
		}
		$state = $b->failure( $state, 1010.0 );
		self::assertTrue( $b->is_open( $state ) );
		self::assertFalse( $b->allow( $state, 1010.0 + Breaker::BASE_OPEN - 1 )[0], 'open for BASE_OPEN seconds' );
	}

	public function test_failures_far_apart_never_open(): void {
		$b     = new Breaker();
		$state = null;
		for ( $i = 0; $i < 20; $i++ ) {
			$state = $b->failure( $state, 1000.0 + $i * ( Breaker::WINDOW + 1 ) );
		}
		self::assertFalse( $b->is_open( $state ) );
	}

	public function test_half_open_probe_then_backoff(): void {
		$b     = new Breaker();
		$state = null;
		for ( $i = 0; $i < Breaker::THRESHOLD; $i++ ) {
			$state = $b->failure( $state, 1000.0 );
		}
		$t                        = 1000.0 + Breaker::BASE_OPEN;
		list( $probe, $state )    = $b->allow( $state, $t );
		self::assertTrue( $probe, 'one probe after the open time' );
		list( $other )            = $b->allow( $state, $t + 1 );
		self::assertFalse( $other, 'others are held while the probe runs' );
		list( $later )            = $b->allow( $state, $t + Breaker::PROBE_HOLD );
		self::assertTrue( $later, 'a lost probe is replaced after PROBE_HOLD' );

		$state = $b->failure( $state, $t + 2 );
		self::assertFalse( $b->allow( $state, $t + 2 + Breaker::BASE_OPEN * 2 - 1 )[0], 'second open lasts twice as long' );
		self::assertTrue( $b->allow( $state, $t + 2 + Breaker::BASE_OPEN * 2 )[0] );

		self::assertSame( 60, Breaker::open_time( 1 ) );
		self::assertSame( 120, Breaker::open_time( 2 ) );
		self::assertSame( 480, Breaker::open_time( 4 ) );
		self::assertSame( Breaker::MAX_OPEN, Breaker::open_time( 5 ) );
		self::assertSame( Breaker::MAX_OPEN, Breaker::open_time( 40 ) );
	}

	public function test_failure_while_open_does_not_extend(): void {
		$b     = new Breaker();
		$state = null;
		for ( $i = 0; $i < Breaker::THRESHOLD; $i++ ) {
			$state = $b->failure( $state, 1000.0 );
		}
		$until = $state['until'];
		$state = $b->failure( $state, 1010.0 );
		self::assertSame( $until, $state['until'], 'a post already under way when it opened' );
	}

	public function test_success_closes(): void {
		$b     = new Breaker();
		$state = null;
		for ( $i = 0; $i < Breaker::THRESHOLD; $i++ ) {
			$state = $b->failure( $state, 1000.0 );
		}
		$state = $b->success();
		self::assertFalse( $b->is_open( $state ) );
		self::assertTrue( $b->allow( $state, 1001.0 )[0] );
		self::assertTrue( $b->allow( 'garbage', 1001.0 )[0], 'a broken state counts as closed' );
	}
}
