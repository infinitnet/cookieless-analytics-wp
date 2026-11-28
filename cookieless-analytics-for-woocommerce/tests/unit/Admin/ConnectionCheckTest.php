<?php
/**
 * The "Test connection" checks.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Admin\ConnectionCheck;
use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConnectionCheckTest extends AdminTestCase {

	private const OPENAPI = '{"openapi":"3.1.0","info":{"title":"Agent API"}}';

	private function check( ?Options $options = null ): ConnectionCheck {
		return new ConnectionCheck( $options ?? $this->options(), $this->http(), $this->clock );
	}

	private function engine_only(): Options {
		$options = $this->options();
		$options->update(
			array(
				'engine_url' => self::ENGINE,
				'site_key'   => self::SITE_KEY,
			)
		);
		return $options;
	}

	/** @return list<string> */
	private function urls(): array {
		return array_map( static fn( array $r ): string => $r['url'], $this->transport->requests );
	}

	public function test_without_engine_url_nothing_is_requested(): void {
		$result = $this->check()->run();

		self::assertSame( array(), $this->transport->requests );
		self::assertSame( 'error', $result['discovery']['status'] );
		self::assertSame( 'not_configured', $result['discovery']['code'] );
		self::assertSame( 'discovery_failed', $result['api_key']['code'] );
		self::assertSame( 'skipped', $result['proxy']['status'] );
		self::assertSame( $this->clock->now(), $result['at'] );
	}

	public function test_discovery_is_stored_and_old_engine_skips_the_proxy_check(): void {
		$options                    = $this->engine_only();
		$this->transport->answers[] = self::answer( 200, self::discovery_body( false, '__xy' ) );

		$result = $this->check( $options )->run();

		self::assertSame( array( self::ENGINE . Contract::DISCOVERY_PATH ), $this->urls() );
		self::assertSame( 'ok', $result['discovery']['status'] );
		self::assertSame( array( 'skipped', 'no_key' ), array( $result['api_key']['status'], $result['api_key']['code'] ) );
		self::assertSame( array( 'skipped', 'no_capability' ), array( $result['proxy']['status'], $result['proxy']['code'] ) );
		self::assertSame( '__xy', $options->contract()?->namespace );
		self::assertFalse( $options->contract()?->supports_proxy() );
		self::assertSame( $this->clock->now(), $options->contract_checked_at() );
		self::assertSame( 'GET', $this->transport->requests[0]['args']['method'] );
		self::assertSame( 0, $this->transport->requests[0]['args']['redirection'] );
	}

	/**
	 * @return iterable<string, array{0: HttpResponse, 1: string, 2: int}>
	 */
	public static function failed_discovery(): iterable {
		yield 'server error' => array( self::answer( 500, 'oops' ), 'http', 500 );
		yield 'not found' => array( self::answer( 404, '{}' ), 'http', 404 );
		yield 'redirect' => array( self::answer( 301, '', array( 'location' => 'https://www.example.com/' ) ), 'redirect', 301 );
		yield 'html page' => array( self::answer( 200, '<html></html>' ), 'not_json', 200 );
		yield 'other plugin' => array( self::answer( 200, '{"v":1,"pluginId":"other","collectPath":"/_/e","scriptPath":"/_/e.js","namespace":"__ec"}' ), 'wrong_plugin', 200 );
		yield 'other version' => array( self::answer( 200, '{"v":2,"pluginId":"cookieless-analytics"}' ), 'wrong_version', 200 );
		yield 'unsafe path' => array( self::answer( 200, '{"v":1,"pluginId":"cookieless-analytics","collectPath":"/collect","scriptPath":"/_/e.js","namespace":"__ec"}' ), 'bad_collect_path', 200 );
		yield 'timeout' => array( HttpResponse::failure( HttpResponse::ERROR_TIMEOUT ), 'timeout', 0 );
		yield 'network' => array( HttpResponse::failure( HttpResponse::ERROR_NETWORK ), 'network', 0 );
	}

	#[DataProvider( 'failed_discovery' )]
	public function test_failed_discovery_sends_no_secret_and_keeps_the_old_contract( HttpResponse $answer, string $code, int $http ): void {
		$options = $this->configure( true );
		self::assertSame( '', $options->set_api_key( self::API_KEY ) );
		self::assertSame( '', $options->set_proxy_secret( self::PROXY_KEY ) );
		$before                     = $options->contract_checked_at();
		$this->transport->answers[] = $answer;

		$result = $this->check( $options )->run();

		self::assertCount( 1, $this->transport->requests, 'Only the discovery call may go to an unproven origin.' );
		self::assertArrayNotHasKey( Contract::HEADER_API_KEY, $this->transport->requests[0]['args']['headers'] );
		self::assertArrayNotHasKey( Contract::HEADER_PROXY_KEY, $this->transport->requests[0]['args']['headers'] );
		self::assertSame( array( 'error', $code, $http ), array_values( $result['discovery'] ) );
		self::assertSame( 'discovery_failed', $result['api_key']['code'] );
		self::assertSame( 'discovery_failed', $result['proxy']['code'] );
		self::assertSame( $before, $options->contract_checked_at() );
		self::assertNotNull( $options->contract() );
	}

	public function test_valid_api_key_is_checked_against_the_openapi_document(): void {
		$options = $this->engine_only();
		$options->set_api_key( self::API_KEY );
		$this->transport->answers = array( self::answer( 200, self::discovery_body() ), self::answer( 200, self::OPENAPI ) );

		$result = $this->check( $options )->run();

		self::assertSame( array( self::ENGINE . Contract::DISCOVERY_PATH, self::ENGINE . Contract::AGENT_OPENAPI ), $this->urls() );
		self::assertSame( self::API_KEY, $this->transport->requests[1]['args']['headers'][ Contract::HEADER_API_KEY ] );
		self::assertSame( 'GET', $this->transport->requests[1]['args']['method'] );
		self::assertSame( array( 'ok', '', 200 ), array_values( $result['api_key'] ) );
	}

	/**
	 * @return iterable<string, array{0: HttpResponse, 1: string}>
	 */
	public static function api_key_answers(): iterable {
		yield 'unknown key' => array( self::answer( 404, '{}' ), 'rejected' );
		yield 'rate limited' => array( self::answer( 429, '{"ok":false,"error":"rate_limited"}', array( 'retry-after' => '30' ) ), 'rate_limited' );
		yield 'server error' => array( self::answer( 502, '' ), 'http' );
		yield 'redirect' => array( self::answer( 302, '' ), 'redirect' );
		yield 'not the document' => array( self::answer( 200, '{"ok":true}' ), 'unexpected' );
		yield 'not json' => array( self::answer( 200, 'hello' ), 'unexpected' );
		yield 'timeout' => array( HttpResponse::failure( HttpResponse::ERROR_TIMEOUT ), 'timeout' );
	}

	#[DataProvider( 'api_key_answers' )]
	public function test_api_key_answers( HttpResponse $answer, string $code ): void {
		$options = $this->engine_only();
		$options->set_api_key( self::API_KEY );
		$this->transport->answers = array( self::answer( 200, self::discovery_body() ), $answer );

		$result = $this->check( $options )->run();

		self::assertSame( 'error', $result['api_key']['status'] );
		self::assertSame( $code, $result['api_key']['code'] );
	}

	public function test_api_key_from_constant_is_used(): void {
		$this->constants[ Options::API_KEY_CONSTANT ] = self::API_KEY;
		$this->transport->answers                     = array( self::answer( 200, self::discovery_body() ), self::answer( 200, self::OPENAPI ) );

		$result = $this->check( $this->engine_only() )->run();

		self::assertSame( 'ok', $result['api_key']['status'] );
		self::assertSame( self::API_KEY, $this->transport->requests[1]['args']['headers'][ Contract::HEADER_API_KEY ] );
	}

	public function test_unreadable_or_invalid_api_key_is_reported_without_a_call(): void {
		$this->engine_only();
		$this->options( 'other-salt-material-that-no-longer-matches-000' )->set_api_key( self::API_KEY );
		$this->transport->answers[] = self::answer( 200, self::discovery_body() );

		$result = $this->check()->run();

		self::assertCount( 1, $this->transport->requests );
		self::assertSame( array( 'error', 'unreadable' ), array( $result['api_key']['status'], $result['api_key']['code'] ) );

		$this->transport->requests                    = array();
		$this->constants[ Options::API_KEY_CONSTANT ] = 'not-a-key';
		$this->transport->answers[]                   = self::answer( 200, self::discovery_body() );
		$result                                       = $this->check()->run();

		self::assertCount( 1, $this->transport->requests );
		self::assertSame( 'invalid_constant', $result['api_key']['code'] );
	}

	public function test_proxy_check_runs_only_with_the_capability_and_stores_a_pass(): void {
		$options = $this->engine_only();
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->set_proxy_secret( self::PROXY_KEY );
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::answer( 200, '{"v":1,"ok":true}' ) );

		$result = $this->check( $options )->run();

		self::assertSame( array( self::ENGINE . Contract::DISCOVERY_PATH, self::ENGINE . Contract::PROXY_CHECK_PATH . '?k=' . self::SITE_KEY ), $this->urls() );
		self::assertSame( self::PROXY_KEY, $this->transport->requests[1]['args']['headers'][ Contract::HEADER_PROXY_KEY ] );
		self::assertArrayNotHasKey( Contract::HEADER_API_KEY, $this->transport->requests[1]['args']['headers'] );
		self::assertSame( array( 'ok', '', 200 ), array_values( $result['proxy'] ) );
		self::assertSame( Contract::PROXY_CHECK_OK, $options->proxy_check()['result'] );
		self::assertSame( self::SITE_KEY, $options->proxy_check()['site_key'] );
		self::assertSame( Options::TAG_PROXY, $options->effective_tag_source() );
	}

	private function proxy_ready(): Options {
		$options = $this->engine_only();
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->set_proxy_secret( self::PROXY_KEY );
		return $options;
	}

	private static function denied(): HttpResponse {
		return self::answer( 403, '{"v":1,"ok":false}' );
	}

	public function test_proxy_refusal_stays_pending_and_is_final_after_the_window(): void {
		$options                  = $this->proxy_ready();
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::denied() );
		$check                    = $this->check( $options );
		$start                    = $this->clock->now();

		$result = $check->run();

		self::assertSame( array( 'pending', 'denied', 403 ), array_values( $result['proxy'] ) );
		self::assertSame(
			array(
				'until'    => $start + ConnectionCheck::PROXY_RETRY_WINDOW,
				'attempts' => 1,
				'last'     => $start,
			),
			$result['retry']
		);
		self::assertTrue( ConnectionCheck::is_pending( $result ) );
		self::assertSame( Contract::PROXY_CHECK_DENIED, $options->proxy_check()['result'] );
		self::assertSame( Options::TAG_DIRECT, $options->effective_tag_source() );
		self::assertSame( $result, ConnectionCheck::clean( $result ) );

		// The browser repeats every second; the server only calls the engine once per interval.
		$calls = 0;
		while ( ConnectionCheck::is_pending( $result ) && $calls < 500 ) {
			++$calls;
			$this->clock->advance( 1 );
			$this->transport->answers = array( self::denied() );
			$result                   = $check->recheck_proxy( $result );
		}

		self::assertFalse( ConnectionCheck::is_pending( $result ) );
		self::assertSame( array( 'error', 'denied', 403 ), array_values( $result['proxy'] ) );
		self::assertNull( $result['retry'] );
		$proxy_calls = count( $this->transport->requests ) - 1;
		self::assertSame( 1 + intdiv( ConnectionCheck::PROXY_RETRY_WINDOW, ConnectionCheck::PROXY_RETRY_INTERVAL ), $proxy_calls );
		self::assertGreaterThanOrEqual( $start + 60, $this->clock->now(), 'A refusal is retried for at least a minute.' );
		self::assertSame( Options::TAG_DIRECT, $options->effective_tag_source() );
	}

	public function test_proxy_secret_that_arrives_late_passes(): void {
		$options                  = $this->proxy_ready();
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::denied() );
		$check                    = $this->check( $options );
		$result                   = $check->run();

		$this->clock->advance( 2 );
		$early = $check->recheck_proxy( $result );
		self::assertSame( $result, $early, 'No call before the pause has passed.' );
		self::assertCount( 2, $this->transport->requests );
		self::assertSame( 3, ConnectionCheck::next_wait( $result, $this->clock->now() ) );

		$this->clock->advance( 3 );
		$this->transport->answers = array( HttpResponse::failure( HttpResponse::ERROR_TIMEOUT ) );
		$result                   = $check->recheck_proxy( $result );
		self::assertSame( array( 'pending', 'timeout' ), array( $result['proxy']['status'], $result['proxy']['code'] ) );
		self::assertSame( 2, $result['retry']['attempts'] );
		self::assertSame( 'Waiting for the engine to apply the proxy secret: 2 checks so far, at most 70 seconds left.', ConnectionCheck::progress_text( $result, $this->clock->now() ) );

		$this->clock->advance( 5 );
		$this->transport->answers = array( self::answer( 200, '{"v":1,"ok":true}' ) );
		$result                   = $check->recheck_proxy( $result );

		self::assertSame( array( 'ok', '', 200 ), array_values( $result['proxy'] ) );
		self::assertNull( $result['retry'] );
		self::assertSame( '', ConnectionCheck::progress_text( $result, $this->clock->now() ) );
		self::assertSame( Options::TAG_PROXY, $options->effective_tag_source() );
		self::assertSame( $result, $check->recheck_proxy( $result ), 'A finished check is not repeated.' );
		self::assertCount( 4, $this->transport->requests );
	}

	public function test_odd_proxy_answer_is_final_at_once(): void {
		$options                  = $this->proxy_ready();
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::answer( 500, 'oops' ) );

		$result = $this->check( $options )->run();

		self::assertSame( array( 'error', 'unexpected' ), array( $result['proxy']['status'], $result['proxy']['code'] ) );
		self::assertNull( $result['retry'] );
	}

	public function test_recheck_stops_when_the_capability_is_gone(): void {
		$options                  = $this->proxy_ready();
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::denied() );
		$check                    = $this->check( $options );
		$result                   = $check->run();
		$options->save_contract( self::contract( false ), $this->clock->now() );

		$this->clock->advance( 5 );
		$result = $check->recheck_proxy( $result );

		self::assertSame( array( 'skipped', 'no_capability' ), array( $result['proxy']['status'], $result['proxy']['code'] ) );
		self::assertNull( $result['retry'] );
		self::assertCount( 2, $this->transport->requests );
	}

	public function test_settle_ends_an_abandoned_retry(): void {
		$options                  = $this->proxy_ready();
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::denied() );
		$result                   = $this->check( $options )->run();
		$until                    = $result['retry']['until'];

		self::assertSame( $result, ConnectionCheck::settle( $result, $until + ConnectionCheck::SETTLE_GRACE ) );
		$settled = ConnectionCheck::settle( $result, $until + ConnectionCheck::SETTLE_GRACE + 1 );
		self::assertSame( array( 'error', 'denied', 403 ), array_values( $settled['proxy'] ) );
		self::assertNull( $settled['retry'] );
	}

	public function test_proxy_check_odd_answer_is_unexpected(): void {
		$options = $this->engine_only();
		$options->set_proxy_secret( self::PROXY_KEY );
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), self::answer( 200, '<html>' ) );

		$result = $this->check( $options )->run();

		self::assertSame( 'unexpected', $result['proxy']['code'] );
		self::assertSame( Contract::PROXY_CHECK_UNEXPECTED, $options->proxy_check()['result'] );
	}

	public function test_proxy_check_without_answer_keeps_the_previous_result(): void {
		$options = $this->engine_only();
		$options->set_proxy_secret( self::PROXY_KEY );
		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, 1000 );
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ), HttpResponse::failure( HttpResponse::ERROR_NETWORK ) );

		$result = $this->check( $options )->run();

		self::assertSame( array( 'pending', 'network' ), array( $result['proxy']['status'], $result['proxy']['code'] ) );
		self::assertSame( 1000, $options->proxy_check()['at'] );
	}

	public function test_proxy_check_skips_without_secret_or_site_key(): void {
		$options                  = $this->engine_only();
		$this->transport->answers = array( self::answer( 200, self::discovery_body( true ) ) );

		$result = $this->check( $options )->run();
		self::assertSame( array( 'skipped', 'no_secret' ), array( $result['proxy']['status'], $result['proxy']['code'] ) );
		self::assertCount( 1, $this->transport->requests );

		$options->update( array( 'site_key' => '' ) );
		$options->set_proxy_secret( self::PROXY_KEY );
		$this->transport->requests = array();
		$this->transport->answers  = array( self::answer( 200, self::discovery_body( true ) ) );

		$result = $this->check( $options )->run();
		self::assertSame( 'no_site_key', $result['proxy']['code'] );
		self::assertCount( 1, $this->transport->requests );
	}

	public function test_result_never_holds_a_secret_and_survives_clean(): void {
		$options = $this->engine_only();
		$options->set_api_key( self::API_KEY );
		$options->set_proxy_secret( self::PROXY_KEY );
		$this->transport->answers = array(
			self::answer( 200, self::discovery_body( true ) ),
			self::answer( 404, '{"echo":"' . self::API_KEY . '"}' ),
			self::answer( 403, '{"v":1,"ok":false,"echo":"' . self::PROXY_KEY . '"}' ),
		);

		$result = $this->check( $options )->run();
		$json   = (string) json_encode( $result );

		self::assertStringNotContainsString( self::API_KEY, $json );
		self::assertStringNotContainsString( self::PROXY_KEY, $json );
		self::assertStringNotContainsString( 'ab12cd34', $json );
		self::assertSame( $result, ConnectionCheck::clean( $result ) );
	}

	public function test_clean_refuses_malformed_results(): void {
		$good = array(
			'at'        => 5,
			'discovery' => array(
				'status' => 'ok',
				'code'   => '',
				'http'   => 200,
			),
			'api_key'   => array(
				'status' => 'skipped',
				'code'   => 'no_key',
				'http'   => 0,
			),
			'proxy'     => array(
				'status' => 'skipped',
				'code'   => 'no_capability',
				'http'   => 0,
			),
			'retry'     => null,
		);
		self::assertSame( $good, ConnectionCheck::clean( $good ) );
		$legacy = $good;
		unset( $legacy['retry'] );
		self::assertSame( $good, ConnectionCheck::clean( $legacy ) );

		$pending                    = $good;
		$pending['proxy']['status'] = 'pending';
		self::assertNull( ConnectionCheck::clean( $pending ), 'Pending needs a retry window.' );
		$pending['retry'] = array(
			'until'    => 80,
			'attempts' => 1,
			'last'     => 5,
		);
		self::assertSame( $pending, ConnectionCheck::clean( $pending ) );
		$pending['retry']['attempts'] = '1';
		self::assertNull( ConnectionCheck::clean( $pending ) );
		$stray          = $good;
		$stray['retry'] = array(
			'until'    => 80,
			'attempts' => 1,
			'last'     => 5,
		);
		self::assertNull( ConnectionCheck::clean( $stray ), 'A retry window without a pending step.' );
		$pending_key                      = $good;
		$pending_key['api_key']['status'] = 'pending';
		self::assertNull( ConnectionCheck::clean( $pending_key ), 'Only the proxy step can be pending.' );
		self::assertNull( ConnectionCheck::clean( false ) );
		self::assertNull( ConnectionCheck::clean( array( 'at' => '5' ) + $good ) );

		$bad                      = $good;
		$bad['proxy']['code']     = '<b>made up</b>';
		$worse                    = $good;
		$worse['api_key']['http'] = '200';
		$missing                  = $good;
		unset( $missing['discovery'] );
		self::assertNull( ConnectionCheck::clean( $bad ) );
		self::assertNull( ConnectionCheck::clean( $worse ) );
		self::assertNull( ConnectionCheck::clean( $missing ) );
	}

	public function test_every_code_has_its_own_description(): void {
		$unknown = ConnectionCheck::describe( 'discovery', array( 'status' => 'error', 'code' => 'nope', 'http' => 0 ) );
		foreach ( ConnectionCheck::CODES as $code ) {
			if ( '' === $code ) {
				continue;
			}
			$text = ConnectionCheck::describe(
				'discovery',
				array(
					'status' => 'error',
					'code'   => $code,
					'http'   => 418,
				)
			);
			self::assertNotSame( $unknown, $text, $code );
			self::assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', $text );
		}
		foreach ( ConnectionCheck::STEPS as $step ) {
			self::assertNotSame( $unknown, ConnectionCheck::describe( $step, array( 'status' => 'ok', 'code' => '', 'http' => 200 ) ) );
		}
		self::assertStringContainsString( 'up to a minute', ConnectionCheck::describe( 'proxy', array( 'status' => 'pending', 'code' => 'denied', 'http' => 403 ) ) );
		self::assertStringContainsString( '418', ConnectionCheck::describe( 'discovery', array( 'status' => 'error', 'code' => 'http', 'http' => 418 ) ) );
	}
}
