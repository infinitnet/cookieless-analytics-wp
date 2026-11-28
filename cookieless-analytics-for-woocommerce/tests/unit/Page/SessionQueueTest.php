<?php
/**
 * Cart events waiting in the session.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Woo\Page\SessionQueue;
use PHPUnit\Framework\TestCase;

final class SessionQueueTest extends TestCase {

	private const NOW = 1800000000;

	private int $next = 0;

	private function queue( ArraySession $session ): SessionQueue {
		return new SessionQueue( $session, fn(): string => sprintf( '%08x', ++$this->next ) );
	}

	private static function names( array $entries ): array {
		return array_map( static fn( array $e ): string => $e['n'], $entries );
	}

	public function test_nothing_without_a_session(): void {
		$session = new ArraySession( false );
		$queue   = $this->queue( $session );
		self::assertSame( 0, $queue->add( array( array( 'add_to_cart', array() ) ), self::NOW ) );
		self::assertSame( array(), $session->data, 'no session is started' );
		self::assertSame( array(), $queue->peek( self::NOW ) );
		self::assertSame( 0, $queue->remove( array( '00000001' ), self::NOW ) );
	}

	public function test_add_and_peek(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		self::assertSame( 2, $queue->add( array( array( 'add_to_cart', array( 'id' => 12, 'qty' => 1 ) ), array( 'apply_coupon', array( 'coupon' => 'x' ) ) ), self::NOW ) );
		self::assertSame(
			array(
				array( 'i' => '00000001', 'n' => 'add_to_cart', 'p' => array( 'id' => 12, 'qty' => 1 ), 't' => self::NOW ),
				array( 'i' => '00000002', 'n' => 'apply_coupon', 'p' => array( 'coupon' => 'x' ), 't' => self::NOW ),
			),
			$session->get( SessionQueue::KEY )
		);
		self::assertSame( array( 'add_to_cart', 'apply_coupon' ), self::names( $queue->peek( self::NOW ) ) );
	}

	public function test_invalid_events_are_skipped_and_props_cleaned(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$added   = $queue->add( array( array( '_reserved', array() ), array( 'ok', array( 'bad key' => 1, 'name' => str_repeat( 'a', 200 ) ) ), 'junk' ), self::NOW );
		self::assertSame( 1, $added );
		$entry = $queue->peek( self::NOW )[0];
		self::assertSame( array( 'name' => str_repeat( 'a', 128 ) ), $entry['p'] );
	}

	public function test_keeps_the_newest_twenty(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$events  = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$events[] = array( 'e' . $i, array() );
		}
		$queue->add( $events, self::NOW );
		$names = self::names( $queue->peek( self::NOW ) );
		self::assertCount( 20, $names );
		self::assertSame( 'e6', $names[0] );
		self::assertSame( 'e25', $names[19] );
	}

	public function test_cap_holds_before_the_session_is_saved(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$first   = array();
		for ( $i = 1; $i <= 15; $i++ ) {
			$first[] = array( 'a' . $i, array() );
		}
		$queue->add( $first, self::NOW );
		$session->save();
		$more = array();
		for ( $i = 1; $i <= 10; $i++ ) {
			$more[] = array( 'b' . $i, array() );
		}
		$queue->add( $more, self::NOW + 1 );
		$names = self::names( $queue->peek( self::NOW + 1 ) );
		self::assertCount( 20, $names, 'the oldest stored entries that the cap dropped do not come back' );
		self::assertSame( 'a6', $names[0] );
		$queue->add( array( array( 'c', array() ) ), self::NOW + 2 );
		self::assertSame( 'a7', self::names( $session->get( SessionQueue::KEY ) )[0] );
		self::assertCount( 20, $session->get( SessionQueue::KEY ) );
		$queue->remove( array( '00000008' ), self::NOW + 2 );
		self::assertCount( 19, $session->get( SessionQueue::KEY ), 'a removal writes the capped list, not the stored list plus every addition' );
		self::assertSame( 'a7', self::names( $session->get( SessionQueue::KEY ) )[0] );
	}

	public function test_entries_expire_after_thirty_minutes(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$queue->add( array( array( 'old', array() ) ), self::NOW );
		$session->save();
		$queue->add( array( array( 'new', array() ) ), self::NOW + 1000 );
		self::assertSame( array( 'old', 'new' ), self::names( $queue->peek( self::NOW + 1799 ) ) );
		self::assertSame( array( 'new' ), self::names( $queue->peek( self::NOW + 1800 ) ) );
	}

	public function test_damaged_stored_entries_are_dropped(): void {
		$session = new ArraySession(
			true,
			array(
				SessionQueue::KEY => array(
					array( 'i' => 'zz', 'n' => 'a', 'p' => array(), 't' => self::NOW ),
					array( 'i' => '0000000a', 'n' => 'b', 'p' => 'x', 't' => self::NOW ),
					array( 'i' => '0000000b', 'n' => 'c', 'p' => array(), 't' => '1' ),
					array( 'i' => '0000000c', 'n' => 'd', 'p' => array(), 't' => self::NOW + 3600 ),
					array( 'i' => "0000000d\n", 'n' => 'e', 'p' => array(), 't' => self::NOW ),
					array( 'i' => '0000000e', 'n' => 'ok', 'p' => array(), 't' => self::NOW ),
					'junk',
				),
			)
		);
		self::assertSame( array( 'ok' ), self::names( $this->queue( $session )->peek( self::NOW ) ) );
	}

	public function test_add_builds_on_what_another_request_stored(): void {
		$session = new ArraySession();
		// Another request handed out the entries this request loaded and saved an empty queue meanwhile.
		$session->data[ SessionQueue::KEY ] = array( array( 'i' => '000000aa', 'n' => 'handed_out', 'p' => array(), 't' => self::NOW ) );
		$session->stored                    = array();
		$queue                              = $this->queue( $session );
		$queue->add( array( array( 'add_to_cart', array() ) ), self::NOW );
		self::assertSame( array( 'add_to_cart' ), self::names( $session->get( SessionQueue::KEY ) ), 'the handed out entry does not come back' );
	}

	public function test_removed_entries_do_not_come_back_before_the_session_is_saved(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$queue->add( array( array( 'first', array() ), array( 'second', array() ) ), self::NOW );
		$session->save();
		self::assertSame( 1, $queue->remove( array( '00000001' ), self::NOW ) );
		// Same request, the session is not saved yet: a later add must not read the removed entry back from storage.
		$queue->add( array( array( 'third', array() ) ), self::NOW );
		self::assertSame( array( 'second', 'third' ), self::names( $session->get( SessionQueue::KEY ) ) );
	}

	public function test_added_entries_survive_a_later_write_in_the_same_request(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$queue->add( array( array( 'first', array() ) ), self::NOW );
		// Not saved yet: storage is still empty, so a second add must still carry the first entry.
		$queue->add( array( array( 'second', array() ) ), self::NOW );
		self::assertSame( array( 'first', 'second' ), self::names( $session->get( SessionQueue::KEY ) ) );
	}

	public function test_remove_unknown_ids_writes_nothing(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$queue->add( array( array( 'a', array() ) ), self::NOW );
		$session->save();
		$before = $session->data;
		self::assertSame( 0, $queue->remove( array( 'ffffffff', 5 ), self::NOW ) );
		self::assertSame( $before, $session->data );
	}

	public function test_removing_the_last_entry_removes_the_key(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$queue->add( array( array( 'a', array() ) ), self::NOW );
		$queue->remove( array( '00000001' ), self::NOW );
		self::assertArrayNotHasKey( SessionQueue::KEY, $session->data );
	}

	public function test_clear(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$queue->add( array( array( 'a', array() ) ), self::NOW );
		$session->save();
		$queue->clear( self::NOW );
		self::assertArrayNotHasKey( SessionQueue::KEY, $session->data );
		self::assertSame( array(), $queue->peek( self::NOW ) );
		$queue->add( array( array( 'b', array() ) ), self::NOW );
		self::assertSame( array( 'b' ), self::names( $session->get( SessionQueue::KEY ) ), 'a cleared entry does not come back from storage' );
	}

	public function test_peek_reads_the_request_copy_without_a_query(): void {
		$session = new ArraySession();
		$queue   = $this->queue( $session );
		$queue->peek( self::NOW );
		self::assertSame( 0, $session->fresh_reads );
	}

	public function test_default_ids_are_eight_hex_characters(): void {
		$session = new ArraySession();
		( new SessionQueue( $session ) )->add( array( array( 'a', array() ), array( 'b', array() ) ), self::NOW );
		$ids = array_column( $session->get( SessionQueue::KEY ), 'i' );
		self::assertMatchesRegularExpression( SessionQueue::ID_RE, $ids[0] );
		self::assertNotSame( $ids[0], $ids[1] );
	}
}
