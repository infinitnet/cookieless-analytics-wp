<?php
/**
 * The visitor record in a transient next to the WooCommerce session.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SessionQueue;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\TransientStore;
use PHPUnit\Framework\TestCase;

/**
 * The parts of `WC_Session_Handler` the store reads. It has no get() or set() on purpose: the WooCommerce session
 * row is never read or written.
 */
final class FakeWcSessionHandler {

	public function __construct( public bool $has = true, public string|int $customer = 't_0123456789abcdef' ) {
	}

	public function has_session(): bool {
		return $this->has;
	}

	public function get_customer_id(): string|int {
		return $this->customer;
	}
}

final class TransientStoreTest extends TestCase {

	private const NOW = 1800000000;
	private const SID = 'abcdefghij0123456789';

	/** @var array<string, array{0: array<string, mixed>, 1: int}> Transients: record and lifetime. */
	private array $transients = array();

	/** @var list<array{0: string, 1: bool}> Reads: name and fresh flag. */
	private array $reads = array();

	private int $now = self::NOW;

	private function store( ?FakeWcSessionHandler $handler = null ): TransientStore {
		return new TransientStore(
			$handler ?? new FakeWcSessionHandler(),
			fn(): int => $this->now,
			function ( string $name, bool $fresh ): mixed {
				$this->reads[] = array( $name, $fresh );
				return $this->transients[ $name ][0] ?? false;
			},
			function ( string $name, ?array $record, int $ttl ): void {
				if ( null === $record ) {
					unset( $this->transients[ $name ] );
				} else {
					$this->transients[ $name ] = array( $record, $ttl );
				}
			},
			static fn( string $id ): string => md5( 'salt|' . $id )
		);
	}

	private function record_name(): string {
		return 'cawp_v_' . md5( 'salt|t_0123456789abcdef' );
	}

	public function test_name_is_a_salted_hash_of_the_customer_id(): void {
		$name = $this->store()->name();
		self::assertSame( $this->record_name(), $name );
		self::assertMatchesRegularExpression( '/^cawp_v_[a-f0-9]{32}$/D', $name );
		self::assertStringNotContainsString( '0123456789abcdef', $name, 'the customer id itself is not in the name' );
		self::assertNotSame( $name, $this->store( new FakeWcSessionHandler( true, 42 ) )->name() );
	}

	public function test_no_session_no_record(): void {
		$store = $this->store( new FakeWcSessionHandler( false ) );
		self::assertFalse( $store->exists() );
		$store->set( 'cawp_rl', array( 1, 1 ) );
		$store->commit();
		self::assertSame( array(), $this->transients, 'a visitor without a WooCommerce session gets nothing stored' );
		self::assertNull( $store->fresh( 'cawp_rl' ) );
	}

	public function test_session_without_customer_id_does_not_exist(): void {
		self::assertFalse( $this->store( new FakeWcSessionHandler( true, '' ) )->exists() );
		self::assertFalse( ( new TransientStore( new \stdClass() ) )->exists() );
	}

	public function test_hash_that_is_not_hex_gives_no_name(): void {
		$store = new TransientStore( new FakeWcSessionHandler(), null, null, null, static fn(): string => 'not-hex' );
		self::assertSame( '', $store->name() );
		self::assertFalse( $store->exists() );
	}

	public function test_set_get_commit(): void {
		$store = $this->store();
		$store->set( 'cawp_rl', array( self::NOW, 1 ) );
		self::assertSame( array( self::NOW, 1 ), $store->get( 'cawp_rl' ) );
		self::assertSame( array(), $this->transients, 'nothing is stored before commit()' );
		$store->commit();
		self::assertSame( array( 'cawp_rl' => array( self::NOW, 1 ) ), $this->transients[ $this->record_name() ][0] );
		self::assertSame( 86400, $this->transients[ $this->record_name() ][1] );
	}

	public function test_commit_without_changes_writes_nothing(): void {
		$this->transients[ $this->record_name() ] = array( array( 'cawp_rl' => array( 1, 1 ) ), 5 );
		$store                             = $this->store();
		$store->get( 'cawp_rl' );
		$store->commit();
		self::assertSame( 5, $this->transients[ $this->record_name() ][1] );
	}

	public function test_commit_merges_only_the_changed_keys(): void {
		$this->transients[ $this->record_name() ] = array( array( 'cawp_q' => array( 'loaded' ) ), 100 );
		$store                             = $this->store();
		self::assertSame( array( 'loaded' ), $store->get( 'cawp_q' ) );
		// A concurrent sync call stores a session id and empties the queue meanwhile.
		$this->transients[ $this->record_name() ] = array( array( Attribution::KEY => ( new Attribution() )->with_sid( self::SID, false, false, self::NOW )->to_array() ), 100 );
		$store->set( 'cawp_rl', array( self::NOW, 3 ) );
		$store->commit();
		$record = $this->transients[ $this->record_name() ][0];
		self::assertSame( self::SID, $record[ Attribution::KEY ]['sid'], 'the session id of the other request stays' );
		self::assertArrayNotHasKey( 'cawp_q', $record, 'the loaded queue is not written back' );
		self::assertSame( array( self::NOW, 3 ), $record['cawp_rl'] );
	}

	public function test_removed_key_is_removed_and_an_empty_record_deleted(): void {
		$this->transients[ $this->record_name() ] = array( array( 'cawp_q' => array( 'x' ) ), 100 );
		$store                             = $this->store();
		$store->set( 'cawp_q', null );
		$store->commit();
		self::assertArrayNotHasKey( $this->record_name(), $this->transients );
	}

	public function test_fresh_reads_again_and_get_reads_once(): void {
		$this->transients[ $this->record_name() ] = array( array( 'cawp_q' => array( 'first' ) ), 100 );
		$store                             = $this->store();
		self::assertSame( array( 'first' ), $store->get( 'cawp_q' ) );
		$this->transients[ $this->record_name() ] = array( array( 'cawp_q' => array( 'second' ) ), 100 );
		self::assertSame( array( 'first' ), $store->get( 'cawp_q' ), 'the copy is read once per request' );
		self::assertSame( array( 'second' ), $store->fresh( 'cawp_q' ) );
		self::assertSame( array( array( $this->record_name(), false ), array( $this->record_name(), true ) ), $this->reads );
	}

	public function test_damaged_record_reads_as_empty(): void {
		$this->transients[ $this->record_name() ] = array( array(), 100 );
		$store                             = new TransientStore( new FakeWcSessionHandler(), null, static fn(): mixed => 'junk', null, static fn( string $id ): string => md5( 'salt|' . $id ) );
		self::assertNull( $store->get( 'cawp_q' ) );
		self::assertNull( $store->fresh( 'cawp_q' ) );
	}

	public function test_session_id_lives_at_most_one_day(): void {
		$store = $this->store();
		$store->set( Attribution::KEY, ( new Attribution() )->with_sid( self::SID, false, false, self::NOW )->to_array() );
		$store->commit();
		self::assertSame( 86400, $this->transients[ $this->record_name() ][1] );

		// Ten hours later a cart change writes the queue: the transient ends when the id would expire.
		$this->now = self::NOW + 36000;
		$later     = $this->store();
		$later->set( SessionQueue::KEY, array( 'x' ) );
		$later->commit();
		self::assertSame( 86400 - 36000, $this->transients[ $this->record_name() ][1] );
		self::assertSame( self::SID, $this->transients[ $this->record_name() ][0][ Attribution::KEY ]['sid'] );

		// A write after the id expired drops it and keeps the flags.
		$this->now = self::NOW + 86400;
		$expired   = $this->store();
		$expired->set( SessionQueue::KEY, array( 'y' ) );
		$expired->commit();
		$record = $this->transients[ $this->record_name() ][0];
		self::assertSame( '', $record[ Attribution::KEY ]['sid'] );
		self::assertFalse( $record[ Attribution::KEY ]['off'] );
		self::assertSame( 86400, $this->transients[ $this->record_name() ][1] );
	}

	public function test_ttl_and_prune(): void {
		self::assertSame( 86400, TransientStore::ttl( array(), self::NOW ) );
		$record = array( Attribution::KEY => ( new Attribution() )->with_sid( self::SID, false, false, self::NOW - 86370 )->to_array() );
		self::assertSame( 60, TransientStore::ttl( $record, self::NOW ), 'at least a minute' );
		self::assertSame( array( 'cawp_q' => array() ), TransientStore::prune( array( 'cawp_q' => array() ), self::NOW ) );
		self::assertSame( self::SID, TransientStore::prune( $record, self::NOW )[ Attribution::KEY ]['sid'] );
		self::assertSame( '', TransientStore::prune( $record, self::NOW + 30 )[ Attribution::KEY ]['sid'] );
	}

	public function test_wraps(): void {
		$handler = new FakeWcSessionHandler();
		self::assertTrue( ( new TransientStore( $handler ) )->wraps( $handler ) );
		self::assertFalse( ( new TransientStore( $handler ) )->wraps( new FakeWcSessionHandler() ) );
	}

	public function test_queue_and_attribution_work_on_the_store(): void {
		$store = $this->store();
		$queue = new SessionQueue( $store, static fn(): string => 'aaaaaaaa' );
		$queue->add( array( array( 'add_to_cart', array( 'qty' => 1 ) ) ), self::NOW );
		$store->set( Attribution::KEY, ( new Attribution() )->with_sid( self::SID, true, false, self::NOW )->to_array() );
		$store->commit();
		$again = $this->store();
		self::assertSame( 'add_to_cart', ( new SessionQueue( $again ) )->peek( self::NOW )[0]['n'] );
		self::assertSame( self::SID, Attribution::from_session( $again )->sid );
		self::assertTrue( Attribution::from_session( $again )->gpc );
	}
}
