<?php
/**
 * Tests of the outbox SQL and the table definition.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Outbox;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Runner;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Schema;
use PHPUnit\Framework\TestCase;

final class OutboxSqlTest extends TestCase {

	private const NOW = 1800000000;

	private static ?\mysqli $link = null;

	public static function setUpBeforeClass(): void {
		$socket = getenv( 'CAWP_TEST_MYSQL_SOCKET' );
		if ( ! is_string( $socket ) || '' === $socket || ! file_exists( $socket ) || ! class_exists( \mysqli::class ) ) {
			return;
		}
		mysqli_report( MYSQLI_REPORT_OFF );
		$link = mysqli_init();
		if ( false === $link || ! @$link->real_connect( 'localhost', (string) ( getenv( 'CAWP_TEST_MYSQL_USER' ) ?: 'root' ), '', null, 0, $socket ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return;
		}
		$link->query( 'CREATE DATABASE IF NOT EXISTS cawp_unit' );
		$link->select_db( 'cawp_unit' );
		self::$link = $link;
	}

	public static function tearDownAfterClass(): void {
		if ( null !== self::$link ) {
			self::$link->query( 'DROP DATABASE IF EXISTS cawp_unit' );
			self::$link->close();
			self::$link = null;
		}
	}

	private function real(): SqlDb {
		if ( null === self::$link ) {
			$this->markTestSkipped( 'Set CAWP_TEST_MYSQL_SOCKET to run the outbox SQL on MariaDB.' );
		}
		$db = new SqlDb( self::$link );
		$db->query( 'DROP TABLE IF EXISTS wp_cawp_outbox' );
		$db->query( Schema::sql( 'wp_', 'DEFAULT CHARSET=utf8mb4' ) );
		return $db;
	}

	public function test_schema_holds_the_unique_key_and_the_due_index(): void {
		$sql = Schema::sql( 'wp_7_', 'DEFAULT CHARSET=utf8mb4' );
		$this->assertStringContainsString( 'CREATE TABLE wp_7_cawp_outbox (', $sql );
		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $sql, 'dbDelta needs two spaces' );
		$this->assertStringContainsString( 'UNIQUE KEY order_op_ref (order_id,op,ref)', $sql );
		$this->assertStringContainsString( 'KEY state_next (state,next_at)', $sql );
		foreach ( array( 'order_id', 'op', 'ref', 'event_ts', 'sid', 'sid_at', 'flags', 'state', 'attempts', 'next_at', 'last_error', 'meta', 'created', 'updated' ) as $column ) {
			$this->assertMatchesRegularExpression( '/^  ' . $column . ' /m', $sql );
		}
		$store = new ArrayOptionStore();
		$this->assertFalse( Schema::current( $store ) );
		$store->set( Schema::VERSION_OPTION, Schema::VERSION, true );
		$this->assertTrue( Schema::current( $store ) );
		$this->assertTrue( Schema::ensure( $store ), 'a current schema needs no database' );
	}

	public function test_insert_relies_on_the_unique_key(): void {
		$db           = new SqlDb();
		$db->answers  = array( 1, 0 );
		$outbox       = new Outbox( $db );
		$row          = new Row( 101, Row::OP_SALE, '', Row::HELD, self::NOW );
		$row->sid     = "abc'def";
		$row->sid_at  = self::NOW;
		$db->insert_id = 9;

		$this->assertTrue( $outbox->insert( $row ) );
		$this->assertSame( 9, $row->id );
		$this->assertStringStartsWith( 'INSERT IGNORE INTO wp_cawp_outbox ', $db->last() );
		$this->assertStringContainsString( "'abc\\'def'", $db->last(), 'values are escaped' );
		$this->assertFalse( $outbox->insert( new Row( 101, Row::OP_SALE, '', Row::DUE, self::NOW ) ) );
		$this->assertStringContainsString( 'NULL, NULL', $db->last() );
	}

	public function test_move_names_its_start_states(): void {
		$db          = new SqlDb();
		$db->answers = array( 1, 0, 1 );
		$outbox      = new Outbox( $db );
		$this->assertTrue( $outbox->move( 4, array( Row::HELD, Row::DUE ), Row::SKIPPED, self::NOW, 'status' ) );
		$this->assertSame( "UPDATE wp_cawp_outbox SET state = 'skipped', next_at = 1800000000, updated = 1800000000, last_error = 'status' WHERE id = 4 AND state IN ('held', 'due')", $db->last() );
		$this->assertFalse( $outbox->move( 4, array( Row::SENT ), Row::DUE, self::NOW, '', true ) );
		$this->assertStringContainsString( "attempts = 0, last_error = ''", $db->last() );
		$this->assertFalse( $outbox->move( 4, array( 'bogus' ), Row::DUE, self::NOW ) );
		$this->assertFalse( $outbox->move( 4, array( Row::DUE ), 'bogus', self::NOW ) );
	}

	public function test_reads_and_maintenance_statements(): void {
		$db          = new SqlDb();
		$db->answers = array(
			array(
				array(
					'id'       => '3',
					'order_id' => '101',
					'op'       => 'sale',
					'ref'      => '',
					'state'    => 'due',
					'sid'      => null,
					'sid_at'   => null,
					'flags'    => '8',
					'created'  => '5',
				),
			),
			'1799999000',
			array(
				array(
					'state' => 'due',
					'n'     => '4',
				),
				array(
					'state' => 'odd',
					'n'     => '1',
				),
			),
			null,
		);
		$outbox      = new Outbox( $db );
		$rows        = $outbox->due( self::NOW, 50 );
		$this->assertSame( 3, $rows[0]->id );
		$this->assertNull( $rows[0]->sid );
		$this->assertTrue( $rows[0]->has( Row::FLAG_NO_ITEMS ) );
		$this->assertSame( "SELECT * FROM wp_cawp_outbox WHERE state = 'due' AND next_at <= 1800000000 ORDER BY next_at, id LIMIT 50", $db->last() );
		$this->assertSame( 1799999000, $outbox->next_due_at() );
		$this->assertSame(
			array(
				'held'    => 0,
				'due'     => 4,
				'sent'    => 0,
				'failed'  => 0,
				'skipped' => 0,
			),
			$outbox->counts()
		);
		$this->assertNull( $outbox->oldest_waiting() );

		$outbox->expire_sids( self::NOW - 86400 );
		$this->assertStringContainsString( 'SET sid = NULL, sid_at = NULL WHERE sid IS NOT NULL', $db->last() );
		$outbox->purge( Row::SENT, 5 );
		$this->assertSame( "DELETE FROM wp_cawp_outbox WHERE state = 'sent' AND updated < 5", $db->last() );
		$outbox->retry_failed( self::NOW );
		$this->assertStringContainsString( "WHERE state = 'failed'", $db->last() );
		$outbox->skip_held( 5, self::NOW );
		$this->assertStringContainsString( "WHERE state = 'held' AND created < 5", $db->last() );
	}

	public function test_the_statements_run_on_mariadb(): void {
		$db     = $this->real();
		$outbox = new Outbox( $db );

		$row         = new Row( 101, Row::OP_SALE, '', Row::HELD, self::NOW );
		$row->sid    = 'abcdefghij0123456789';
		$row->sid_at = self::NOW - 10;
		$this->assertTrue( $outbox->insert( $row ) );
		$this->assertGreaterThan( 0, $row->id );
		$this->assertFalse( $outbox->insert( new Row( 101, Row::OP_SALE, '', Row::DUE, self::NOW ) ), 'one row per order, operation and reference' );
		$this->assertTrue( $outbox->insert( new Row( 101, Row::OP_REFUND, '7', Row::HELD, self::NOW ) ) );
		$this->assertTrue( $outbox->insert( new Row( 102, Row::OP_SALE, '', Row::DUE, self::NOW - 50 ) ) );

		$this->assertTrue( $outbox->move( $row->id, array( Row::HELD ), Row::DUE, self::NOW ) );
		$this->assertFalse( $outbox->move( $row->id, array( Row::HELD ), Row::DUE, self::NOW ), 'a second mover loses' );
		$due = $outbox->due( self::NOW, 10 );
		$this->assertSame( array( 102, 101 ), array_map( static fn( Row $r ): int => $r->order_id, $due ) );
		$this->assertSame( 'abcdefghij0123456789', $due[1]->sid );
		$this->assertSame( self::NOW - 50, $outbox->next_due_at() );
		$this->assertSame( 2, $outbox->counts()['due'] );
		$this->assertSame( self::NOW - 50, $outbox->oldest_waiting() );
		$this->assertTrue( $outbox->insert( new Row( 104, Row::OP_SALE, '', Row::HELD, self::NOW - 9999 ) ) );
		$this->assertSame( self::NOW - 50, $outbox->oldest_waiting(), 'a sale held for an unpaid order is no delay' );

		$stored             = $due[1];
		$stored->state      = Row::FAILED;
		$stored->last_error = 'invalid_ts';
		$stored->sid        = null;
		$stored->sid_at     = null;
		$stored->flags      = Row::FLAG_NO_TS;
		$outbox->update( $stored );
		$again = $outbox->for_order( 101 );
		$this->assertSame( Row::FAILED, $again[0]->state );
		$this->assertNull( $again[0]->sid );
		$this->assertSame( Row::FLAG_NO_TS, $again[0]->flags );
		$this->assertSame( 1, $outbox->retry_failed( self::NOW + 5 ) );
		$this->assertSame( Row::DUE, $outbox->for_order( 101 )[0]->state );

		$this->assertSame( 0, $outbox->expire_sids( self::NOW - 86400 ) );
		$this->assertSame( 2, $outbox->skip_held( self::NOW + 1, self::NOW ) );
		$this->assertSame( 0, $outbox->purge( Row::SKIPPED, self::NOW ) );
		$this->assertSame( 2, $outbox->purge( Row::SKIPPED, self::NOW + 1 ) );

		$long = new Row( 103, Row::OP_REFUND, str_repeat( '9', 64 ), Row::DUE, self::NOW );
		$this->assertTrue( $outbox->insert( $long ) );
		$this->assertSame( str_repeat( '9', 64 ), $outbox->for_order( 103 )[0]->ref );
	}

	public function test_session_id_expiry_statements_on_mariadb(): void {
		$db     = $this->real();
		$outbox = new Outbox( $db );
		$ttl    = Limits::SESSION_ID_TTL;
		foreach ( array( 201 => self::NOW - $ttl, 202 => self::NOW - $ttl + 1, 203 => null ) as $order => $sid_at ) {
			$row         = new Row( $order, Row::OP_SALE, '', Row::HELD, self::NOW - 100 );
			$row->sid    = null === $sid_at ? null : 'abcdefghij0123456789';
			$row->sid_at = $sid_at;
			$this->assertTrue( $outbox->insert( $row ) );
		}
		$this->assertSame( self::NOW - $ttl, $outbox->oldest_sid_at() );
		$this->assertSame( 1, $outbox->expire_sids( Runner::sid_cutoff( self::NOW ) ), 'an id reported exactly 24 hours ago is expired' );
		$this->assertNull( $outbox->for_order( 201 )[0]->sid );
		$this->assertSame( 'abcdefghij0123456789', $outbox->for_order( 202 )[0]->sid );
		$this->assertSame( self::NOW - $ttl + 1, $outbox->oldest_sid_at() );
		$this->assertSame( 1, $outbox->expire_sids( Runner::sid_cutoff( self::NOW + 1 ) ) );
		$this->assertNull( $outbox->oldest_sid_at() );
	}

	public function test_count_skipped_on_mariadb(): void {
		$db     = $this->real();
		$outbox = new Outbox( $db );
		$row    = new Row( 301, Row::OP_SALE, '', Row::SKIPPED, self::NOW );
		$row->last_error = 'unlisted_currency';
		$this->assertTrue( $outbox->insert( $row ) );
		$other             = new Row( 302, Row::OP_SALE, '', Row::SKIPPED, self::NOW );
		$other->last_error = 'objected';
		$this->assertTrue( $outbox->insert( $other ) );
		$this->assertSame( 1, $outbox->count_skipped( 'unlisted_currency' ) );
		$this->assertSame( 0, $outbox->count_skipped( 'none' ) );
	}

	public function test_oldest_sid_statement(): void {
		$db          = new SqlDb();
		$db->answers = array( null );
		$this->assertNull( ( new Outbox( $db ) )->oldest_sid_at() );
		$this->assertSame( 'SELECT MIN(sid_at) FROM wp_cawp_outbox WHERE sid IS NOT NULL', $db->last() );
	}

	/**
	 * Whether the MariaDB run is required (release checks): CAWP_TEST_MYSQL_REQUIRED=1 turns the skip into a failure.
	 */
	public function test_mariadb_is_reachable_when_required(): void {
		if ( '1' !== getenv( 'CAWP_TEST_MYSQL_REQUIRED' ) ) {
			$this->assertTrue( true );
			return;
		}
		$this->assertNotNull( self::$link, 'CAWP_TEST_MYSQL_REQUIRED=1 but no MariaDB connection (CAWP_TEST_MYSQL_SOCKET, CAWP_TEST_MYSQL_USER)' );
	}
}
