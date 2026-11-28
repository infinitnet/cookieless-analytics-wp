<?php
/**
 * Order policy decisions.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\OrderPolicy;
use Infinitnet\CookielessAnalyticsWP\Support\OrderRules;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderRulesTest extends TestCase {

	private const PAID = array( 'processing', 'completed' );

	public function test_defaults_count_paid_statuses_and_on_hold(): void {
		$rules = OrderRules::from_settings( Options::defaults(), self::PAID );
		self::assertTrue( $rules->enabled() );
		foreach ( array( 'processing', 'completed', 'on-hold', 'wc-processing', 'WC-On-Hold' ) as $status ) {
			self::assertTrue( $rules->counts_status( $status ), $status );
		}
		foreach ( array( 'pending', 'failed', 'cancelled', 'refunded', 'checkout-draft', 'trash', 'draft', '' ) as $status ) {
			self::assertFalse( $rules->counts_status( $status ), $status );
		}
	}

	public function test_never_statuses_stay_out_even_when_configured(): void {
		$settings                   = Options::defaults();
		$settings['extra_statuses'] = array( 'pending', 'failed', 'custom-paid' );
		$rules                      = OrderRules::from_settings( $settings, array( 'processing', 'wc-completed', 'failed' ) );
		self::assertFalse( $rules->counts_status( 'pending' ) );
		self::assertFalse( $rules->counts_status( 'failed' ) );
		self::assertTrue( $rules->counts_status( 'custom-paid' ) );
		self::assertTrue( $rules->counts_status( 'completed' ) );
		self::assertFalse( $rules->counts_status( 'on-hold' ), 'on-hold is a setting, removed here' );
	}

	public function test_sources(): void {
		$rules = OrderRules::from_settings( Options::defaults(), self::PAID );
		foreach ( OrderRules::DEFAULT_SOURCES as $source ) {
			self::assertTrue( $rules->accepts_source( $source ) );
		}
		self::assertFalse( $rules->accepts_source( 'admin' ) );
		self::assertFalse( $rules->accepts_source( 'rest-api' ) );
		self::assertFalse( $rules->accepts_source( '' ) );

		$settings                    = Options::defaults();
		$settings['external_orders'] = true;
		self::assertTrue( OrderRules::from_settings( $settings, self::PAID )->accepts_source( 'admin' ) );

		$filtered = OrderRules::from_settings( Options::defaults(), self::PAID, array( 'checkout', 'pos' ) );
		self::assertTrue( $filtered->accepts_source( 'pos' ) );
		self::assertFalse( $filtered->accepts_source( 'store-api' ) );
	}

	public function test_roles(): void {
		$rules = OrderRules::from_settings( Options::defaults(), self::PAID );
		self::assertTrue( $rules->excludes_roles( array( 'customer', 'shop_manager' ) ) );
		self::assertFalse( $rules->excludes_roles( array( 'customer' ) ) );
		self::assertFalse( $rules->excludes_roles( array() ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>, string, string, list<string>, bool, string}>
	 */
	public static function decisions(): array {
		$skip                  = Options::defaults();
		$skip['skip_objected'] = true;
		$off                   = Options::defaults();
		$off['send_orders']    = false;
		return array(
			'guest checkout'            => array( Options::defaults(), 'processing', 'checkout', array(), false, OrderPolicy::SKIP_NONE ),
			'objected but reported'     => array( Options::defaults(), 'processing', 'store-api', array(), true, OrderPolicy::SKIP_NONE ),
			'objected and skipped'      => array( $skip, 'processing', 'checkout', array( 'customer' ), true, OrderPolicy::SKIP_OBJECTED ),
			'pending'                   => array( Options::defaults(), 'pending', 'checkout', array(), false, OrderPolicy::SKIP_STATUS ),
			'admin order'               => array( Options::defaults(), 'completed', 'admin', array(), false, OrderPolicy::SKIP_SOURCE ),
			'editor order'              => array( Options::defaults(), 'completed', 'checkout', array( 'editor' ), false, OrderPolicy::SKIP_ROLE ),
			'source checked before role' => array( Options::defaults(), 'pending', 'admin', array( 'editor' ), true, OrderPolicy::SKIP_SOURCE ),
			'orders switched off'       => array( $off, 'processing', 'checkout', array(), false, OrderPolicy::SKIP_DISABLED ),
		);
	}

	/**
	 * @param array<string, mixed> $settings Settings.
	 * @param list<string>         $roles    Roles.
	 */
	#[DataProvider( 'decisions' )]
	public function test_skip_reason( array $settings, string $status, string $source, array $roles, bool $objected, string $expected ): void {
		self::assertSame( $expected, OrderRules::from_settings( $settings, self::PAID )->skip_reason( $status, $source, $roles, $objected ) );
	}
}
