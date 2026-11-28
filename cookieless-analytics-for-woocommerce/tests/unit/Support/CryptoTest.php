<?php
/**
 * Encryption of stored secrets.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase {

	private const MATERIAL = 'synthetic-salt-material-for-tests-0123456789';

	public function test_round_trip_with_a_fresh_nonce_each_time(): void {
		$crypto = new Crypto( self::MATERIAL );
		$secret = 'ab12cd34.' . str_repeat( 'Q', 43 );
		$first  = $crypto->encrypt( $secret );
		$second = $crypto->encrypt( $secret );
		self::assertStringStartsWith( 'cawp1:', $first );
		self::assertNotSame( $first, $second );
		self::assertStringNotContainsString( $secret, $first );
		self::assertStringNotContainsString( str_repeat( 'Q', 43 ), base64_decode( substr( $first, 6 ) ) );
		self::assertSame( $secret, $crypto->decrypt( $first ) );
		self::assertSame( $secret, $crypto->decrypt( $second ) );
	}

	public function test_other_salts_cannot_decrypt(): void {
		$stored = ( new Crypto( self::MATERIAL ) )->encrypt( 'value' );
		self::assertNull( ( new Crypto( self::MATERIAL . '-rotated' ) )->decrypt( $stored ) );
	}

	public function test_damaged_or_foreign_values_are_refused(): void {
		$crypto = new Crypto( self::MATERIAL );
		$stored = $crypto->encrypt( 'value' );
		$raw    = (string) base64_decode( substr( $stored, 6 ) );
		$raw[30] = chr( ord( $raw[30] ) ^ 1 );
		self::assertNull( $crypto->decrypt( 'cawp1:' . base64_encode( $raw ) ) );
		self::assertNull( $crypto->decrypt( 'value' ) );
		self::assertNull( $crypto->decrypt( 'cawp1:' ) );
		self::assertNull( $crypto->decrypt( 'cawp1:%%%' ) );
		self::assertNull( $crypto->decrypt( 'cawp1:' . base64_encode( 'short' ) ) );
		self::assertNull( $crypto->decrypt( 'cawp2:' . substr( $stored, 6 ) ) );
	}

	public function test_short_material_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		new Crypto( 'too-short' );
	}

	public function test_random_hex(): void {
		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/D', Crypto::random_hex() );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{20}$/D', Crypto::random_hex( 10 ) );
		self::assertNotSame( Crypto::random_hex(), Crypto::random_hex() );
		self::assertTrue( Crypto::available() );
	}
}
