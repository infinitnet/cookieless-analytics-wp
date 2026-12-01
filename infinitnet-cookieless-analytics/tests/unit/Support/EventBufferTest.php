<?php
/**
 * In memory footer queue.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\EventBuffer;
use Infinitnet\CookielessAnalyticsWP\Support\PageQueue;
use PHPUnit\Framework\TestCase;

final class EventBufferTest extends TestCase {

	public function test_push_validates_and_cleans(): void {
		$queue = new EventBuffer();
		self::assertInstanceOf( PageQueue::class, $queue );
		self::assertTrue( $queue->push( 'view_item', array( 'id' => 7, 'name' => str_repeat( 'x', 200 ), 'bad-key' => 1 ), true ) );
		self::assertTrue( $queue->push( 'add_to_cart' ) );
		self::assertFalse( $queue->push( '_outbound' ), 'reserved names are refused' );
		self::assertFalse( $queue->push( 'a/b' ) );
		self::assertFalse( $queue->push( '' ) );
		self::assertSame(
			array(
				array(
					'name'             => 'view_item',
					'props'            => array( 'id' => 7, 'name' => str_repeat( 'x', 128 ) ),
					'first_navigation' => true,
				),
				array(
					'name'             => 'add_to_cart',
					'props'            => array(),
					'first_navigation' => false,
				),
			),
			$queue->entries()
		);
	}

	public function test_capacity_and_drain(): void {
		$queue = new EventBuffer();
		for ( $i = 0; $i < EventBuffer::MAX_ENTRIES; $i++ ) {
			self::assertTrue( $queue->push( 'e' . $i ) );
		}
		self::assertFalse( $queue->push( 'one_too_many' ) );
		self::assertCount( EventBuffer::MAX_ENTRIES, $queue->drain() );
		self::assertSame( array(), $queue->entries() );
		self::assertFalse( $queue->push( 'after_print' ), 'nothing is added after the footer printed' );
		self::assertSame( array(), $queue->drain() );
	}
}
