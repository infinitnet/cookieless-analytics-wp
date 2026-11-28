<?php
/**
 * Tests of the outbox table creation memo.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Schema;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class SchemaRetryTest extends TestCase {

	#[RunInSeparateProcess]
	public function test_a_failed_create_is_not_repeated_on_every_request(): void {
		require __DIR__ . '/schema-stubs.php';
		global $wpdb;
		$wpdb = new class() { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			public string $prefix = 'wp_';
			public ?string $table = null;
			public function get_charset_collate(): string {
				return '';
			}
			public function esc_like( string $text ): string {
				return $text;
			}
			public function prepare( string $sql, mixed ...$args ): string {
				return $sql;
			}
			public function get_var( string $sql ): ?string {
				return $this->table;
			}
		};
		$store = new ArrayOptionStore();

		$this->assertFalse( Schema::ensure( $store ), 'the database user cannot create the table' );
		$this->assertSame( 1, \Cawp_Schema_Stubs::$deltas );
		$this->assertSame( array( Schema::RETRY_TRANSIENT => array( 1, Schema::RETRY_AFTER ) ), \Cawp_Schema_Stubs::$transients );
		$this->assertFalse( Schema::ensure( $store ) );
		$this->assertFalse( Schema::ensure( $store ) );
		$this->assertSame( 1, \Cawp_Schema_Stubs::$deltas, 'no dbDelta() while the retry transient lives' );

		\Cawp_Schema_Stubs::$transients = array();
		$wpdb->table                    = 'wp_cawp_outbox';
		$this->assertTrue( Schema::ensure( $store ) );
		$this->assertSame( 2, \Cawp_Schema_Stubs::$deltas );
		$this->assertTrue( Schema::current( $store ) );
		$this->assertTrue( Schema::ensure( $store ) );
		$this->assertSame( 2, \Cawp_Schema_Stubs::$deltas, 'a current schema runs no dbDelta()' );
	}
}
