<?php
/**
 * Single flight lock.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayLockStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use PHPUnit\Framework\TestCase;

final class LockTest extends TestCase {

	private ArrayLockStore $store;
	private FakeClock $clock;
	private Lock $lock;

	protected function setUp(): void {
		$this->store = new ArrayLockStore();
		$this->clock = new FakeClock();
		$this->lock  = new Lock( $this->store, $this->clock );
	}

	public function test_only_one_holder_at_a_time(): void {
		$token = $this->lock->acquire( 'flush', 60 );
		self::assertNotNull( $token );
		self::assertNull( $this->lock->acquire( 'flush', 60 ) );
		self::assertTrue( $this->lock->is_held( 'flush' ) );
		self::assertNotNull( $this->lock->acquire( 'cleanup', 60 ), 'other names are independent' );
	}

	public function test_only_the_holder_releases(): void {
		$token = (string) $this->lock->acquire( 'flush', 60 );
		self::assertFalse( $this->lock->release( 'flush', 'not-the-token' ) );
		self::assertTrue( $this->lock->is_held( 'flush' ) );
		self::assertTrue( $this->lock->release( 'flush', $token ) );
		self::assertFalse( $this->lock->is_held( 'flush' ) );
		self::assertFalse( $this->lock->release( 'flush', $token ), 'a second release does nothing' );
		self::assertNotNull( $this->lock->acquire( 'flush', 60 ) );
	}

	public function test_an_expired_lock_is_taken_over_and_the_old_holder_loses_it(): void {
		$old = (string) $this->lock->acquire( 'flush', 60 );
		$this->clock->advance( 59 );
		self::assertNull( $this->lock->acquire( 'flush', 60 ) );
		$this->clock->advance( 1 );
		self::assertFalse( $this->lock->is_held( 'flush' ) );
		$new = $this->lock->acquire( 'flush', 60 );
		self::assertNotNull( $new );
		self::assertFalse( $this->lock->release( 'flush', $old ) );
		self::assertFalse( $this->lock->extend( 'flush', $old, 60 ) );
		self::assertTrue( $this->lock->is_held( 'flush' ) );
	}

	public function test_extend_moves_the_expiry(): void {
		$token = (string) $this->lock->acquire( 'flush', 60 );
		$this->clock->advance( 50 );
		self::assertTrue( $this->lock->extend( 'flush', $token, 60 ) );
		self::assertTrue( $this->lock->extend( 'flush', $token, 60 ), 'an extend that changes nothing still holds' );
		$this->clock->advance( 50 );
		self::assertTrue( $this->lock->is_held( 'flush' ) );
		self::assertNull( $this->lock->acquire( 'flush', 60 ) );
	}

	public function test_a_malformed_row_counts_as_expired(): void {
		$this->store->rows['flush'] = 'garbage';
		self::assertNotNull( $this->lock->acquire( 'flush', 60 ) );
	}

	public function test_clear_expired_leaves_a_live_lock(): void {
		$this->lock->acquire( 'flush', 60 );
		self::assertFalse( $this->lock->clear_expired( 'flush' ) );
		$this->clock->advance( 61 );
		self::assertTrue( $this->lock->clear_expired( 'flush' ) );
		self::assertSame( array(), $this->store->rows );
	}

	public function test_invalid_names_are_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->lock->acquire( "flush'; DROP", 60 );
	}
}
