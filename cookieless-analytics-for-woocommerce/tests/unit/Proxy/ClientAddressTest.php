<?php
/**
 * Visitor address derivation.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Proxy;

use Infinitnet\CookielessAnalyticsWP\Proxy\ClientAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientAddressTest extends TestCase {

	/** @return array<string, array{0: string, 1: string}> */
	public static function normalized(): array {
		return array(
			'ipv4'                     => array( '203.0.113.7', '203.0.113.7' ),
			'ipv6 shortened'           => array( '2001:DB8:0:0:0:0:0:1', '2001:db8::1' ),
			'ipv6 already short'       => array( '2001:db8::1', '2001:db8::1' ),
			'mapped dotted'            => array( '::ffff:203.0.113.7', '203.0.113.7' ),
			'mapped hex'               => array( '::ffff:cb00:7107', '203.0.113.7' ),
			'mapped full zeros'        => array( '0:0:0:0:0:ffff:203.0.113.7', '203.0.113.7' ),
			'mapped longest form'      => array( '0000:0000:0000:0000:0000:ffff:255.255.255.255', '255.255.255.255' ),
			'mapped loopback'          => array( '::ffff:127.0.0.1', '127.0.0.1' ),
			'list'                     => array( '203.0.113.7, 198.51.100.2', '' ),
			'list without space'       => array( '203.0.113.7,198.51.100.2', '' ),
			'brackets'                 => array( '[2001:db8::1]', '' ),
			'port'                     => array( '203.0.113.7:443', '' ),
			'zone id'                  => array( 'fe80::1%eth0', '' ),
			'leading zero ipv4'        => array( '203.000.113.007', '' ),
			'short ipv4'               => array( '127.1', '' ),
			'too long'                 => array( str_repeat( '0', 46 ), '' ),
			'host name'                => array( 'www.example.com', '' ),
			'empty'                    => array( '', '' ),
			'trailing newline'         => array( "203.0.113.7\n", '' ),
			'space inside'             => array( '203.0.113. 7', '' ),
			'ipv6 two double colons'   => array( '2001::db8::1', '' ),
			'unspecified ipv6 allowed' => array( '::', '::' ),
			'ipv4 compatible in hex'   => array( '::1.2.3.4', '::102:304' ),
			'ipv4 compatible short'    => array( '::0.0.1.0', '::100' ),
			'ipv4 compatible loopback' => array( '::0.0.0.1', '::1' ),
			'nat64 dotted in hex'      => array( '64:ff9b::203.0.113.7', '64:ff9b::cb00:7107' ),
		);
	}

	#[DataProvider( 'normalized' )]
	public function test_normalize( string $in, string $out ): void {
		self::assertSame( $out, ClientAddress::normalize( $in ) );
		if ( '' !== $out ) {
			self::assertLessThanOrEqual( ClientAddress::MAX_LENGTH, strlen( $out ) );
			self::assertMatchesRegularExpression( '/^[0-9a-f:.]+$/D', $out );
		}
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function visitors(): array {
		return array(
			'public ipv4'       => array( '203.0.113.7', true ),
			'private ipv4'      => array( '10.1.2.3', true ),
			'private ipv6'      => array( 'fd00::1', true ),
			'loopback'          => array( '127.0.0.1', false ),
			'loopback range'    => array( '127.255.0.9', false ),
			'loopback ipv6'     => array( '::1', false ),
			'unspecified'       => array( '0.0.0.0', false ),
			'unspecified ipv6'  => array( '::', false ),
			'mapped loopback'   => array( ClientAddress::normalize( '::ffff:7f00:1' ), false ),
			'empty'             => array( '', false ),
			'link local ipv6'   => array( 'fe80::1', true ),
			'just below 127/8'  => array( '126.255.255.255', true ),
			'just above 127/8'  => array( '128.0.0.0', true ),
		);
	}

	#[DataProvider( 'visitors' )]
	public function test_is_visitor( string $ip, bool $expected ): void {
		self::assertSame( $expected, ClientAddress::is_visitor( $ip ) );
	}

	public function test_ranges(): void {
		self::assertTrue( ClientAddress::in_range( '10.1.2.3', '10.0.0.0/8' ) );
		self::assertFalse( ClientAddress::in_range( '11.0.0.1', '10.0.0.0/8' ) );
		self::assertTrue( ClientAddress::in_range( '192.168.1.130', '192.168.1.128/25' ) );
		self::assertFalse( ClientAddress::in_range( '192.168.1.127', '192.168.1.128/25' ) );
		self::assertTrue( ClientAddress::in_range( '127.0.0.1', '127.0.0.1/32' ) );
		self::assertFalse( ClientAddress::in_range( '127.0.0.2', '127.0.0.1/32' ) );
		self::assertTrue( ClientAddress::in_range( '2001:db8:1::5', '2001:db8::/32' ) );
		self::assertFalse( ClientAddress::in_range( '2001:db9::5', '2001:db8::/32' ) );
		self::assertTrue( ClientAddress::in_range( '203.0.113.7', '0.0.0.0/0' ) );
		self::assertFalse( ClientAddress::in_range( '203.0.113.7', '2001:db8::/32' ), 'families never mix' );
		self::assertFalse( ClientAddress::in_range( '203.0.113.7', '203.0.113.0/33' ) );
		self::assertFalse( ClientAddress::in_range( '203.0.113.7', '203.0.113.0' ) );
		self::assertFalse( ClientAddress::in_range( '203.0.113.7', 'nonsense/8' ) );
		self::assertFalse( ClientAddress::in_range( '', '0.0.0.0/0' ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function hops(): array {
		return array(
			'plain'          => array( ' 203.0.113.7 ', '203.0.113.7' ),
			'ipv4 port'      => array( '203.0.113.7:51234', '203.0.113.7' ),
			'ipv6 brackets'  => array( '[2001:db8::1]', '2001:db8::1' ),
			'ipv6 port'      => array( '[2001:db8::1]:443', '2001:db8::1' ),
			'quoted ipv6'    => array( '"[2001:db8::1]:443"', '2001:db8::1' ),
			'mapped'         => array( '::ffff:198.51.100.2', '198.51.100.2' ),
			'obfuscated'     => array( '_hidden', '' ),
			'unknown'        => array( 'unknown', '' ),
			'zone in brkt'   => array( '[fe80::1%25eth0]', '' ),
			'ipv4 brackets'  => array( '[203.0.113.7]', '' ),
			'bad port'       => array( '203.0.113.7:abc', '' ),
			'empty'          => array( '', '' ),
		);
	}

	#[DataProvider( 'hops' )]
	public function test_parse_hop( string $in, string $out ): void {
		self::assertSame( $out, ClientAddress::parse_hop( $in ) );
	}

	public function test_remote_addr_by_default(): void {
		$r = ClientAddress::derive( '203.0.113.7', array( 'x-forwarded-for' => '198.51.100.9' ), '', array() );
		self::assertSame( '203.0.113.7', $r['ip'] );
		self::assertFalse( $r['trusted'] );
	}

	public function test_header_ignored_without_trusted_ranges(): void {
		$r = ClientAddress::derive( '203.0.113.7', array( 'x-forwarded-for' => '198.51.100.9' ), 'x-forwarded-for', array() );
		self::assertSame( '203.0.113.7', $r['ip'], 'a header the visitor can set is never read without trusted ranges' );
	}

	public function test_header_ignored_from_an_untrusted_connection(): void {
		$r = ClientAddress::derive( '203.0.113.7', array( 'cf-connecting-ip' => '198.51.100.9' ), 'cf-connecting-ip', array( '10.0.0.0/8' ) );
		self::assertSame( '203.0.113.7', $r['ip'] );
		self::assertFalse( $r['trusted'] );
	}

	public function test_header_read_from_a_trusted_proxy(): void {
		$r = ClientAddress::derive( '10.0.0.5', array( 'cf-connecting-ip' => '198.51.100.9' ), 'cf-connecting-ip', array( '10.0.0.0/8' ) );
		self::assertSame( '198.51.100.9', $r['ip'] );
		self::assertTrue( $r['trusted'] );
		self::assertSame( '', $r['reason'] );
	}

	public function test_loopback_reverse_proxy_needs_the_header(): void {
		$none = ClientAddress::derive( '127.0.0.1', array( 'x-forwarded-for' => '198.51.100.9' ), '', array() );
		self::assertSame( '', $none['ip'], 'REMOTE_ADDR is the local reverse proxy: never forwarded' );
		self::assertSame( ClientAddress::NOT_VISITOR, $none['reason'] );

		$ok = ClientAddress::derive( '127.0.0.1', array( 'x-forwarded-for' => '198.51.100.9' ), 'x-forwarded-for', array( '127.0.0.1/32' ) );
		self::assertSame( '198.51.100.9', $ok['ip'] );
	}

	public function test_list_read_from_the_right_skipping_trusted_hops(): void {
		// Client, a spoofed entry the client prepended, then two trusted hops.
		$xff = '1.2.3.4, 198.51.100.9, 10.0.0.7, 10.0.0.6';
		$r   = ClientAddress::derive( '10.0.0.5', array( 'x-forwarded-for' => $xff ), 'x-forwarded-for', array( '10.0.0.0/8' ) );
		self::assertSame( '198.51.100.9', $r['ip'], 'the first address outside the trusted ranges, from the right' );
	}

	public function test_list_entirely_trusted_gives_its_leftmost(): void {
		$r = ClientAddress::derive( '10.0.0.5', array( 'x-forwarded-for' => '10.9.9.9, 10.0.0.7' ), 'x-forwarded-for', array( '10.0.0.0/8' ) );
		self::assertSame( '10.9.9.9', $r['ip'] );
	}

	public function test_unreadable_hop_ends_without_address(): void {
		$r = ClientAddress::derive( '10.0.0.5', array( 'x-forwarded-for' => '198.51.100.9, garbage, 10.0.0.7' ), 'x-forwarded-for', array( '10.0.0.0/8' ) );
		self::assertSame( '', $r['ip'] );
		self::assertSame( ClientAddress::BAD_HEADER, $r['reason'] );
	}

	public function test_missing_or_oversized_header_gives_no_address(): void {
		$missing = ClientAddress::derive( '10.0.0.5', array(), 'x-forwarded-for', array( '10.0.0.0/8' ) );
		self::assertSame( '', $missing['ip'], 'no fallback to the proxy address' );
		self::assertSame( ClientAddress::NO_HEADER, $missing['reason'] );

		$many = ClientAddress::derive( '10.0.0.5', array( 'x-forwarded-for' => implode( ',', array_fill( 0, 21, '198.51.100.9' ) ) ), 'x-forwarded-for', array( '10.0.0.0/8' ) );
		self::assertSame( '', $many['ip'] );

		$long = ClientAddress::derive( '10.0.0.5', array( 'x-forwarded-for' => str_repeat( ' ', 1100 ) . '198.51.100.9' ), 'x-forwarded-for', array( '10.0.0.0/8' ) );
		self::assertSame( '198.51.100.9', $long['ip'], 'surrounding blanks are trimmed before the size check' );
		$long = ClientAddress::derive( '10.0.0.5', array( 'x-forwarded-for' => str_repeat( '198.51.100.9,', 90 ) . '198.51.100.9' ), 'x-forwarded-for', array( '10.0.0.0/8' ) );
		self::assertSame( ClientAddress::BAD_HEADER, $long['reason'] );
	}

	public function test_header_naming_a_loopback_or_unspecified_address_is_refused(): void {
		foreach ( array( '127.0.0.1', '::1', '0.0.0.0', '::', '::ffff:127.0.0.1', '::ffff:7f00:1' ) as $value ) {
			$r = ClientAddress::derive( '10.0.0.5', array( 'cf-connecting-ip' => $value ), 'cf-connecting-ip', array( '10.0.0.0/8' ) );
			self::assertSame( '', $r['ip'], $value );
		}
	}

	public function test_mapped_addresses_are_forwarded_as_ipv4(): void {
		$r = ClientAddress::derive( '::ffff:10.0.0.5', array( 'x-real-ip' => '::ffff:cb00:7107' ), 'x-real-ip', array( '10.0.0.0/8' ) );
		self::assertTrue( $r['trusted'], 'a mapped REMOTE_ADDR matches its IPv4 range' );
		self::assertSame( '203.0.113.7', $r['ip'] );
		$plain = ClientAddress::derive( '::ffff:203.0.113.7', array(), '', array() );
		self::assertSame( '203.0.113.7', $plain['ip'] );
	}

	public function test_ipv6_proxy_and_visitor(): void {
		$r = ClientAddress::derive( '2001:db8:ffff::10', array( 'x-forwarded-for' => '2001:db8:1::99, 2001:db8:ffff::11' ), 'x-forwarded-for', array( '2001:db8:ffff::/48' ) );
		self::assertSame( '2001:db8:1::99', $r['ip'] );
	}

	public function test_forwarded_header(): void {
		$value = 'for=192.0.2.43;proto=https, for="[2001:db8:cafe::17]:4711";by=203.0.113.60, For=10.0.0.7';
		$r     = ClientAddress::derive( '10.0.0.5', array( 'forwarded' => $value ), 'forwarded', array( '10.0.0.0/8' ) );
		self::assertSame( '2001:db8:cafe::17', $r['ip'] );
		$bad = ClientAddress::derive( '10.0.0.5', array( 'forwarded' => 'proto=https' ), 'forwarded', array( '10.0.0.0/8' ) );
		self::assertSame( '', $bad['ip'] );
	}

	public function test_bad_remote_addr(): void {
		foreach ( array( '', 'unix:/run/php.sock', '203.0.113.7, 10.0.0.1', '[2001:db8::1]' ) as $remote ) {
			$r = ClientAddress::derive( $remote, array( 'x-forwarded-for' => '198.51.100.9' ), 'x-forwarded-for', array( '0.0.0.0/0' ) );
			self::assertSame( '', $r['ip'], $remote );
			self::assertSame( ClientAddress::BAD_REMOTE, $r['reason'] );
		}
	}

	public function test_result_is_always_one_plain_address(): void {
		$inputs = array( '198.51.100.9', '[2001:db8::1]:8080', '::ffff:198.51.100.9', '2001:0db8:0000:0000:0000:0000:0000:0001' );
		foreach ( $inputs as $value ) {
			$r = ClientAddress::derive( '10.0.0.5', array( 'x-forwarded-for' => $value ), 'x-forwarded-for', array( '10.0.0.0/8' ) );
			self::assertNotSame( '', $r['ip'], $value );
			self::assertMatchesRegularExpression( '/^[0-9a-f:.]{2,45}$/D', $r['ip'], $value );
			self::assertStringNotContainsString( ',', $r['ip'] );
		}
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function countries(): array {
		return array(
			'upper'     => array( 'DE', 'DE' ),
			'lower'     => array( ' fi ', 'FI' ),
			'unknown'   => array( 'XX', '' ),
			'tor'       => array( 'T1', '' ),
			'three'     => array( 'DEU', '' ),
			'empty'     => array( '', '' ),
			'newline'   => array( "DE\n", 'DE' ),
			'injection' => array( "DE\r\nX-Evil: 1", '' ),
		);
	}

	#[DataProvider( 'countries' )]
	public function test_country( string $in, string $out ): void {
		self::assertSame( $out, ClientAddress::country( $in ) );
	}
}
