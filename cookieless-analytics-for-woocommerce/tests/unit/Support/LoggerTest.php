<?php
/**
 * Debug log redaction.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Support\Logger;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase {

	/** @var list<array{string, string, array<string, mixed>}> */
	private array $lines = array();

	private function logger( bool $enabled ): Logger {
		return new Logger(
			$enabled,
			function ( string $level, string $message, array $context ): void {
				$this->lines[] = array( $level, $message, $context );
			}
		);
	}

	public function test_off_writes_nothing(): void {
		$this->logger( false )->error( 'boom' );
		self::assertSame( array(), $this->lines );
	}

	public function test_secrets_ids_and_addresses_never_reach_the_log(): void {
		$api_key = 'ab12cd34.' . str_repeat( 'Zz_-9', 8 ) . 'abc';
		$secret  = str_repeat( 'pQ-_7', 8 ) . 'xyz';
		$this->logger( true )->warning(
			"key {$api_key} secret {$secret} sid abcdefghij0123456789 ref 1042.0a1b2c3d4e from 203.0.113.9 and 2001:db8::7 at 10:00:00",
			array(
				'api_key'     => $api_key,
				'proxy_key'   => $secret,
				'sid'         => 'abcdefghij0123456789',
				'client_ip'   => '203.0.113.9',
				'headers'     => array( 'X-EC-Proxy-Key' => $secret ),
				'status'      => 429,
				'retry'       => true,
				'note'        => "sent {$secret}",
				'nested'      => array( 'order_sid' => 'x', 'body' => "api {$api_key}" ),
				'object'      => new \stdClass(),
			)
		);
		self::assertCount( 1, $this->lines );
		list( $level, $message, $context ) = $this->lines[0];
		self::assertSame( 'warning', $level );
		self::assertSame( 'key [api key] secret [secret] sid [id] ref [order ref] from [ip] and [ip] at 10:00:00', $message );
		self::assertSame(
			array(
				'status' => 429,
				'retry'  => true,
				'note'   => 'sent [secret]',
				'nested' => array( 'body' => 'api [api key]' ),
			),
			$context
		);
		$dump = (string) json_encode( $this->lines );
		self::assertStringNotContainsString( $secret, $dump );
		self::assertStringNotContainsString( substr( $api_key, 9 ), $dump );
	}

	public function test_levels(): void {
		$logger = $this->logger( true );
		$logger->debug( 'a' );
		$logger->error( 'b' );
		$logger->log( 'notice', 'c' );
		self::assertSame( array( 'debug', 'error', 'notice' ), array_column( $this->lines, 0 ) );
	}
}
