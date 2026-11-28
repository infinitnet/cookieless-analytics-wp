<?php
/**
 * Tests of the lock statements in the options table, on MariaDB when CAWP_TEST_MYSQL_SOCKET is set.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Support\WpdbLockStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue\SqlDb;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/wpdb-lock-stubs.php';

final class LockSqlTest extends TestCase {

	/** @var list<string> */
	public static array $cache_deletes = array();

	private static ?\mysqli $link = null;

	private mixed $saved = null;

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
		$link->query( 'CREATE DATABASE IF NOT EXISTS cawp_unit_lock' );
		$link->select_db( 'cawp_unit_lock' );
		self::$link = $link;
	}

	public static function tearDownAfterClass(): void {
		if ( null !== self::$link ) {
			self::$link->query( 'DROP DATABASE IF EXISTS cawp_unit_lock' );
			self::$link->close();
			self::$link = null;
		}
	}

	protected function setUp(): void {
		global $wpdb;
		$this->saved         = $wpdb ?? null;
		self::$cache_deletes = array();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	private function use_db( SqlDb $db ): void {
		global $wpdb;
		$wpdb = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	public function test_statements_are_single_atomic_sql(): void {
		$db = new SqlDb();
		$this->use_db( $db );
		$store       = new WpdbLockStore();
		$db->answers = array( 1, 0, 1, 1, 'v' );
		$this->assertTrue( $store->add( 'flush', 'a:b' ) );
		$this->assertSame( "INSERT IGNORE INTO wp_options (option_name, option_value, autoload) VALUES ('cawp_lock_flush', 'a:b', 'off')", $db->last() );
		$this->assertFalse( $store->replace( 'flush', 'a:b', 'c:d' ) );
		$this->assertSame( "UPDATE wp_options SET option_value = 'c:d' WHERE option_name = 'cawp_lock_flush' AND option_value = 'a:b'", $db->last() );
		$this->assertTrue( $store->remove( 'flush', 'a:b' ) );
		$this->assertSame( "DELETE FROM wp_options WHERE option_name = 'cawp_lock_flush' AND option_value = 'a:b'", $db->last() );
		$this->assertContains( 'options:cawp_lock_flush', self::$cache_deletes );
		$this->assertContains( 'options:notoptions', self::$cache_deletes );
	}

	public function test_the_lock_runs_on_mariadb(): void {
		if ( null === self::$link ) {
			$this->markTestSkipped( 'Set CAWP_TEST_MYSQL_SOCKET to run the lock SQL on MariaDB.' );
		}
		$db = new SqlDb( self::$link );
		$db->query( 'DROP TABLE IF EXISTS wp_options' );
		$db->query( "CREATE TABLE wp_options ( option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL DEFAULT '', option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name) ) DEFAULT CHARSET=utf8mb4" );
		$this->use_db( $db );
		$clock = new FakeClock( 1800000000 );
		$store = new WpdbLockStore();
		$a     = new Lock( $store, $clock );
		$b     = new Lock( $store, $clock );

		$token = $a->acquire( 'flush', 120 );
		$this->assertNotNull( $token );
		$this->assertNull( $b->acquire( 'flush', 120 ), 'single flight: the second runner loses' );
		$this->assertTrue( $a->is_held( 'flush' ) );
		$this->assertTrue( $a->extend( 'flush', $token, 120 ) );
		$this->assertFalse( $b->extend( 'flush', 'wrong-token', 120 ), 'compare and swap refuses another token' );
		$this->assertFalse( $b->release( 'flush', 'wrong-token' ) );
		$this->assertTrue( $a->release( 'flush', $token ) );
		$this->assertFalse( $a->is_held( 'flush' ) );

		$stale = $a->acquire( 'flush', 120 );
		$this->assertNotNull( $stale );
		$clock->advance( 121 );
		$this->assertNotNull( $b->acquire( 'flush', 120 ), 'an expired lock is taken over' );
		$this->assertFalse( $a->release( 'flush', $stale ), 'the crashed runner cannot release the new lock' );
		$this->assertSame( 'off', $db->get_var( "SELECT autoload FROM wp_options WHERE option_name = 'cawp_lock_flush'" ) );
		$clock->advance( 121 );
		$this->assertTrue( $a->clear_expired( 'flush' ) );
		$this->assertNull( $db->get_var( "SELECT option_value FROM wp_options WHERE option_name = 'cawp_lock_flush'" ) );
	}
}
