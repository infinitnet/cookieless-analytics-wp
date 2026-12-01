<?php
/**
 * Discovery answer and proxy check parsing.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Engine;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase {

	/**
	 * Discovery body like the engine answers it.
	 *
	 * @param array<string, mixed> $override Fields to change; null removes a field.
	 */
	private static function body( array $override = array() ): string {
		$data = array_merge(
			array(
				'v'           => 1,
				'pluginId'    => 'cookieless-analytics',
				'collectPath' => '/_/e',
				'scriptPath'  => '/_/e.js',
				'namespace'   => '__ec',
				'proxy'       => true,
			),
			$override
		);
		return (string) json_encode( array_filter( $data, static fn( $v ): bool => null !== $v ) );
	}

	public function test_parses_an_answer_with_the_proxy_capability(): void {
		list( $contract, $error ) = Contract::parse( self::body() );
		self::assertSame( '', $error );
		self::assertNotNull( $contract );
		self::assertSame( '/_/e', $contract->collect_path );
		self::assertSame( '/_/e.js', $contract->script_path );
		self::assertSame( '__ec', $contract->namespace );
		self::assertTrue( $contract->supports_proxy() );
		self::assertSame( '__ecq', $contract->names()->queue );
	}

	public function test_an_answer_without_the_proxy_field_means_no_proxy(): void {
		list( $contract, $error ) = Contract::parse( self::body( array( 'proxy' => null ) ) );
		self::assertSame( '', $error );
		self::assertNotNull( $contract );
		self::assertFalse( $contract->supports_proxy() );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function non_true_proxy_values(): array {
		return array(
			'false'  => array( false ),
			'string' => array( 'true' ),
			'one'    => array( 1 ),
			'object' => array( array( 'v' => 1 ) ),
		);
	}

	#[DataProvider( 'non_true_proxy_values' )]
	public function test_only_a_literal_true_enables_the_proxy( mixed $value ): void {
		list( $contract ) = Contract::parse( self::body( array( 'proxy' => $value ) ) );
		self::assertNotNull( $contract );
		self::assertFalse( $contract->supports_proxy() );
	}

	public function test_custom_paths_and_namespace(): void {
		list( $contract ) = Contract::parse(
			self::body(
				array(
					'collectPath' => '/x/in',
					'scriptPath'  => '/x/s.js',
					'namespace'   => '__shop',
				)
			)
		);
		self::assertNotNull( $contract );
		self::assertSame( '/x/in', $contract->collect_path );
		self::assertSame( 'data-shop-optout', $contract->names()->attr_optout );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function invalid_answers(): array {
		return array(
			'html error page'       => array( '<html>502</html>', 'not_json' ),
			'empty'                 => array( '', 'not_json' ),
			'json list'             => array( '[1,2]', 'not_json' ),
			'foreign plugin'        => array( self::body( array( 'pluginId' => 'other' ) ), 'wrong_plugin' ),
			'no plugin id'          => array( self::body( array( 'pluginId' => null ) ), 'wrong_plugin' ),
			'other version'         => array( self::body( array( 'v' => 2 ) ), 'wrong_version' ),
			'version as string'     => array( self::body( array( 'v' => '1' ) ), 'wrong_version' ),
			'collect path relative' => array( self::body( array( 'collectPath' => '_/e' ) ), 'bad_collect_path' ),
			'collect path double'   => array( self::body( array( 'collectPath' => '//evil.example.com/e' ) ), 'bad_collect_path' ),
			'collect path dots'     => array( self::body( array( 'collectPath' => '/a/../e' ) ), 'bad_collect_path' ),
			'collect path reserved' => array( self::body( array( 'collectPath' => '/_emdash/x' ) ), 'bad_collect_path' ),
			'collect path word'     => array( self::body( array( 'collectPath' => '/collect' ) ), 'bad_collect_path' ),
			'collect path query'    => array( self::body( array( 'collectPath' => '/e?x=1' ) ), 'bad_collect_path' ),
			'collect path long'     => array( self::body( array( 'collectPath' => '/' . str_repeat( 'a', 64 ) ) ), 'bad_collect_path' ),
			'script path missing'   => array( self::body( array( 'scriptPath' => null ) ), 'bad_script_path' ),
			'script path word'      => array( self::body( array( 'scriptPath' => '/tracker.js' ) ), 'bad_script_path' ),
			'namespace invalid'     => array( self::body( array( 'namespace' => 'a-b' ) ), 'bad_namespace' ),
			'namespace word'        => array( self::body( array( 'namespace' => '__pixel' ) ), 'bad_namespace' ),
			'namespace number'      => array( self::body( array( 'namespace' => 5 ) ), 'bad_namespace' ),
		);
	}

	#[DataProvider( 'invalid_answers' )]
	public function test_invalid_answers_are_refused_not_defaulted( string $body, string $error ): void {
		self::assertSame( array( null, $error ), Contract::parse( $body ) );
	}

	public function test_storage_round_trip_validates_again(): void {
		list( $contract ) = Contract::parse( self::body() );
		self::assertNotNull( $contract );
		$stored = $contract->to_array();
		self::assertSame(
			array(
				'collect_path' => '/_/e',
				'script_path'  => '/_/e.js',
				'namespace'    => '__ec',
				'proxy'        => true,
			),
			$stored
		);
		self::assertEquals( $contract, Contract::from_array( $stored ) );

		$stored['script_path'] = 'https://evil.example.com/x.js';
		self::assertNull( Contract::from_array( $stored ) );
		self::assertNull( Contract::from_array( array() ) );
	}

	/**
	 * @return array<string, array{int, string, string}>
	 */
	public static function proxy_check_answers(): array {
		return array(
			'secret belongs to the site' => array( 200, '{"v":1,"ok":true}', Contract::PROXY_CHECK_OK ),
			'denied'                     => array( 403, '{"v":1,"ok":false}', Contract::PROXY_CHECK_DENIED ),
			'200 with ok false'          => array( 200, '{"v":1,"ok":false}', Contract::PROXY_CHECK_UNEXPECTED ),
			'403 with ok true'           => array( 403, '{"v":1,"ok":true}', Contract::PROXY_CHECK_UNEXPECTED ),
			'route missing on old engine' => array( 404, 'Not found', Contract::PROXY_CHECK_UNEXPECTED ),
			'server error'               => array( 500, '{"error":"x"}', Contract::PROXY_CHECK_UNEXPECTED ),
			'transport error'            => array( 0, '', Contract::PROXY_CHECK_UNEXPECTED ),
			'other version'              => array( 200, '{"v":2,"ok":true}', Contract::PROXY_CHECK_UNEXPECTED ),
			'ok as string'               => array( 200, '{"v":1,"ok":"true"}', Contract::PROXY_CHECK_UNEXPECTED ),
		);
	}

	#[DataProvider( 'proxy_check_answers' )]
	public function test_proxy_check_answers( int $status, string $body, string $expected ): void {
		self::assertSame( $expected, Contract::proxy_check_result( $status, $body ) );
	}

	public function test_routes_and_headers(): void {
		self::assertSame( '/_emdash/api/plugins/cookieless-analytics/contract', Contract::DISCOVERY_PATH );
		self::assertSame( '/_emdash/api/plugins/cookieless-analytics/agent/v1/events', Contract::AGENT_EVENTS_PATH );
		self::assertSame( '/_emdash/api/plugins/cookieless-analytics/proxy/check?k=abcdefghij0123456789', Contract::proxy_check_path( 'abcdefghij0123456789' ) );
		self::assertSame( '', Contract::proxy_check_path( 'abc&x=1' ) );
		self::assertSame( 'X-EC-Proxy-Key', Contract::HEADER_PROXY_KEY );
		self::assertSame( 'X-EC-Client-IP', Contract::HEADER_CLIENT_IP );
		self::assertSame( 'X-EC-Country', Contract::HEADER_COUNTRY );
		self::assertSame( 'X-Api-Key', Contract::HEADER_API_KEY );
	}
}
