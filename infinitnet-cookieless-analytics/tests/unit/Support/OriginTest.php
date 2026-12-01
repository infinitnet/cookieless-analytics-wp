<?php
/**
 * Engine origin validation.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\Origin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OriginTest extends TestCase {

	/**
	 * @return array<string, array{string, bool, string}>
	 */
	public static function cases(): array {
		return array(
			'plain'                    => array( 'https://engine.example.com', false, 'https://engine.example.com' ),
			'trailing slash'           => array( 'https://engine.example.com/', false, 'https://engine.example.com' ),
			'upper case'               => array( 'HTTPS://Engine.Example.COM', false, 'https://engine.example.com' ),
			'default port'             => array( 'https://engine.example.com:443', false, 'https://engine.example.com' ),
			'custom port'              => array( 'https://engine.example.com:8443', false, 'https://engine.example.com:8443' ),
			'white space around'       => array( '  https://engine.example.com  ', false, 'https://engine.example.com' ),
			'public ipv4'              => array( 'https://93.184.215.14', false, 'https://93.184.215.14' ),
			'public ipv6'              => array( 'https://[2606:4700::1111]', false, 'https://[2606:4700::1111]' ),
			'plain http'               => array( 'http://engine.example.com', false, '' ),
			'plain http even local ok' => array( 'http://engine.example.com', true, '' ),
			'path'                     => array( 'https://engine.example.com/sub', false, '' ),
			'query'                    => array( 'https://engine.example.com/?a=1', false, '' ),
			'fragment'                 => array( 'https://engine.example.com/#x', false, '' ),
			'user info'                => array( 'https://user:pass@engine.example.com', false, '' ),
			'user only'                => array( 'https://user@engine.example.com', false, '' ),
			'no scheme'                => array( 'engine.example.com', false, '' ),
			'other scheme'             => array( 'ftp://engine.example.com', false, '' ),
			'empty'                    => array( '', false, '' ),
			'space inside'             => array( 'https://engine example.com', false, '' ),
			'backslash'                => array( 'https://engine.example.com\\@evil.example.com', false, '' ),
			'newline inside'           => array( "https://engine.example.com\n.evil.example.com", false, '' ),
			'label with underscore'    => array( 'https://en_gine.example.com', false, '' ),
			'label starts with dash'   => array( 'https://-engine.example.com', false, '' ),
			'trailing dot'             => array( 'https://engine.example.com.', false, '' ),
			'port zero'                => array( 'https://engine.example.com:0', false, '' ),
			'loopback'                 => array( 'https://127.0.0.1', false, '' ),
			'loopback short form'      => array( 'https://127.1', true, '' ),
			'private'                  => array( 'https://10.0.0.5', false, '' ),
			'link local'               => array( 'https://169.254.169.254', false, '' ),
			'ipv6 loopback'            => array( 'https://[::1]', false, '' ),
			'ipv6 unique local'        => array( 'https://[fd00::1]', false, '' ),
			'localhost'                => array( 'https://localhost', false, '' ),
			'sub of localhost'         => array( 'https://engine.localhost', false, '' ),
			'single label'             => array( 'https://engine', false, '' ),
			'loopback allowed'         => array( 'https://127.0.0.1:8787', true, 'https://127.0.0.1:8787' ),
			'loopback http allowed'    => array( 'http://127.0.0.1:8787/', true, 'http://127.0.0.1:8787' ),
			'localhost http allowed'   => array( 'http://localhost:8787', true, 'http://localhost:8787' ),
			'ipv6 loopback allowed'    => array( 'http://[::1]:8787', true, 'http://[::1]:8787' ),
		);
	}

	#[DataProvider( 'cases' )]
	public function test_normalize( string $input, bool $allow_local, string $expected ): void {
		self::assertSame( $expected, Origin::normalize( $input, $allow_local ) );
	}

	public function test_is_valid_requires_the_normalized_form(): void {
		self::assertTrue( Origin::is_valid( 'https://engine.example.com' ) );
		self::assertFalse( Origin::is_valid( 'https://engine.example.com/' ) );
		self::assertFalse( Origin::is_valid( '' ) );
		self::assertFalse( Origin::is_valid( 'http://127.0.0.1:8787' ) );
		self::assertTrue( Origin::is_valid( 'http://127.0.0.1:8787', true ) );
	}
}
