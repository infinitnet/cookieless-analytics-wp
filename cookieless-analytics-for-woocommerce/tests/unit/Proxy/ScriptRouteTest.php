<?php
/**
 * The same-origin script route and the daily recheck.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyConfig;
use Infinitnet\CookielessAnalyticsWP\Proxy\Recheck;
use Infinitnet\CookielessAnalyticsWP\Proxy\ScriptRoute;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Options;

final class ScriptRouteTest extends ProxyTestCase {

	private const SCRIPT = '(function(){var c={"c":"/_/e","n":"__ec"};})();';

	private int $now = 1800000000;

	protected function setUp(): void {
		parent::setUp();
		$this->state = new ArrayStateStore( fn(): int => $this->now );
	}

	private function script_route( ?ProxyConfig $config = null ): ScriptRoute {
		return new ScriptRoute( $config ?? $this->config(), new Http( $this->transport, '0.0.0-test' ), $this->state, fn(): int => $this->now );
	}

	private static function js( string $body = self::SCRIPT, string $etag = '"abc123"', string $type = 'text/javascript; charset=utf-8' ): HttpResponse {
		return new HttpResponse(
			200,
			array(
				'content-type'  => $type,
				'etag'          => $etag,
				'cache-control' => 'public, max-age=3600',
			),
			$body
		);
	}

	public function test_serves_the_engine_script_byte_for_byte_with_its_etag(): void {
		$this->transport->answers[] = self::js();
		$r                          = $this->script_route()->serve( '' );
		self::assertSame( 200, $r->status );
		self::assertSame( self::SCRIPT, $r->body );
		self::assertSame( '"abc123"', $r->header( 'etag' ) );
		self::assertSame( 'text/javascript; charset=utf-8', $r->header( 'content-type' ) );
		self::assertSame( 'public, max-age=3600', $r->header( 'cache-control' ) );
		self::assertSame( 'nosniff', $r->header( 'x-content-type-options' ) );
		self::assertSame( 'https://engine.example.com/_/e.js', $this->transport->requests[0]['url'], 'fixed source: engine origin plus scriptPath' );
		self::assertSame( 0, $this->transport->requests[0]['args']['redirection'] );
		self::assertArrayNotHasKey( 'X-EC-Proxy-Key', $this->transport->requests[0]['args']['headers'], 'the secret is not needed for the script' );
		self::assertSame( hash( 'sha256', self::SCRIPT ), $this->state->get( ScriptRoute::CACHE_KEY )['h'] );
	}

	public function test_cached_for_an_hour_then_revalidated(): void {
		$this->transport->answers[] = self::js();
		$route                      = $this->script_route();
		$route->serve( '' );
		$this->now += 3599;
		self::assertSame( 200, $route->serve( '' )->status );
		self::assertCount( 1, $this->transport->requests, 'served from the cache' );

		$this->now                 += 2;
		$this->transport->answers[] = new HttpResponse( 304, array( 'etag' => '"abc123"' ) );
		$r                          = $route->serve( '' );
		self::assertSame( self::SCRIPT, $r->body );
		self::assertCount( 2, $this->transport->requests );
		self::assertSame( '"abc123"', $this->transport->requests[1]['args']['headers']['If-None-Match'] );
		self::assertSame( $this->now, $this->state->get( ScriptRoute::CACHE_KEY )['at'], 'a 304 renews the copy' );
	}

	public function test_304_for_a_matching_if_none_match(): void {
		$this->transport->answers[] = self::js();
		$route                      = $this->script_route();
		$route->serve( '' );
		foreach ( array( '"abc123"', 'W/"abc123"', '"zzz", "abc123"', '*' ) as $header ) {
			$r = $route->serve( $header );
			self::assertSame( 304, $r->status, $header );
			self::assertSame( '', $r->body );
			self::assertSame( '"abc123"', $r->header( 'etag' ) );
		}
		self::assertSame( 200, $route->serve( '"other"' )->status );
	}

	public function test_etag_derived_from_the_hash_when_the_engine_sends_none(): void {
		$this->transport->answers[] = self::js( self::SCRIPT, '' );
		$r                          = $this->script_route()->serve( '' );
		self::assertSame( '"' . substr( hash( 'sha256', self::SCRIPT ), 0, 27 ) . '"', $r->header( 'etag' ) );
	}

	public function test_only_a_javascript_200_within_the_size_limit_is_taken(): void {
		$bad = array(
			'html error page' => self::js( '<html>error</html>', '"x"', 'text/html' ),
			'json'            => self::js( '{}', '"x"', 'application/json' ),
			'no type'         => self::js( self::SCRIPT, '"x"', '' ),
			'empty'           => self::js( '' ),
			'too big'         => self::js( str_repeat( 'a', ScriptRoute::MAX_BYTES + 1 ) ),
			'redirect'        => new HttpResponse( 302, array( 'location' => 'https://evil.example.com/x.js' ) ),
			'not found'       => new HttpResponse( 404, array( 'content-type' => 'text/javascript' ), 'x' ),
			'timeout'         => HttpResponse::failure( HttpResponse::ERROR_TIMEOUT ),
		);
		foreach ( $bad as $label => $answer ) {
			$this->state                = new ArrayStateStore( fn(): int => $this->now );
			$this->transport->answers[] = $answer;
			$r                          = $this->script_route()->serve( '' );
			self::assertSame( 503, $r->status, $label );
			self::assertSame( '', $r->body, $label );
			self::assertSame( 'no-store', $r->header( 'cache-control' ), $label );
			self::assertNull( $this->state->get( ScriptRoute::CACHE_KEY ), $label );
		}
		self::assertTrue( ScriptRoute::acceptable( self::js( self::SCRIPT, '"x"', 'application/javascript' ) ) );
	}

	public function test_stale_copy_while_the_engine_is_down_with_one_refresh_per_lock(): void {
		$this->transport->answers[] = self::js();
		$route                      = $this->script_route();
		$route->serve( '' );
		$this->now                 += ScriptRoute::FRESH + 10;
		$this->transport->answers[] = HttpResponse::failure( HttpResponse::ERROR_NETWORK );
		$r                          = $route->serve( '' );
		self::assertSame( 200, $r->status );
		self::assertSame( self::SCRIPT, $r->body );
		self::assertSame( 'public, max-age=' . ScriptRoute::STALE_MAX_AGE, $r->header( 'cache-control' ) );
		self::assertSame( 'stale', $r->outcome );
		self::assertCount( 2, $this->transport->requests );
		$route->serve( '' );
		self::assertCount( 2, $this->transport->requests, 'no new fetch while the lock holds' );
	}

	public function test_damaged_or_foreign_copy_is_never_served(): void {
		$this->transport->answers[] = self::js();
		$route                      = $this->script_route();
		$route->serve( '' );
		$this->state->values[ ScriptRoute::CACHE_KEY ]['b'] = 'alert(1)';
		self::assertNull( $route->cached(), 'hash mismatch' );
		$this->transport->answers[] = self::js();
		self::assertSame( self::SCRIPT, $route->serve( '' )->body, 'fetched again' );

		$this->state->values[ ScriptRoute::CACHE_KEY ]['src'] = 'https://old-engine.example.com/_/e.js';
		self::assertNull( $route->cached(), 'copy of another engine URL' );
	}

	public function test_not_served_while_the_proxy_is_not_active(): void {
		$config = ProxyConfig::from_options( $this->options( array(), true, false ), self::HOME, false );
		$r      = $this->script_route( $config )->serve( '' );
		self::assertSame( 404, $r->status );
		self::assertSame( array(), $this->transport->requests );
	}

	public function test_recheck_stores_a_refusal_and_keeps_on_network_failure(): void {
		$options = $this->options();
		$http    = new Http( $this->transport, '0.0.0-test' );

		$this->transport->answers = array( new HttpResponse( 200, array(), self::discovery() ), new HttpResponse( 403, array(), '{"v":1,"ok":false}' ) );
		$out                      = ( new Recheck( $options, $http ) )->run( 1800000100 );
		self::assertSame( array( 'discovery' => 'stored', 'proxy' => Contract::PROXY_CHECK_DENIED ), $out );
		self::assertSame( Options::TAG_DIRECT, $options->effective_tag_source(), 'a revoked secret turns the proxy off' );
		self::assertSame( self::SECRET, $this->transport->requests[1]['args']['headers']['X-EC-Proxy-Key'] );
		self::assertSame( 'https://engine.example.com/_emdash/api/plugins/cookieless-analytics/proxy/check?k=' . self::SITE_KEY, $this->transport->requests[1]['url'] );
		self::assertArrayNotHasKey( 'X-EC-Proxy-Key', $this->transport->requests[0]['args']['headers'], 'no secret on discovery' );
		self::assertSame( 0, $this->transport->requests[1]['args']['redirection'] );

		$this->transport->answers = array( new HttpResponse( 200, array(), self::discovery() ), new HttpResponse( 200, array(), '{"v":1,"ok":true}' ) );
		self::assertSame( Contract::PROXY_CHECK_OK, ( new Recheck( $options, $http ) )->run( 1800000200 )['proxy'] );
		self::assertSame( Options::TAG_PROXY, $options->effective_tag_source() );

		$this->transport->answers = array( HttpResponse::failure( HttpResponse::ERROR_NETWORK ), HttpResponse::failure( HttpResponse::ERROR_NETWORK ) );
		self::assertSame( array( 'discovery' => 'kept', 'proxy' => 'kept' ), ( new Recheck( $options, $http ) )->run( 1800000300 ) );
		self::assertSame( Options::TAG_PROXY, $options->effective_tag_source(), 'one bad minute does not switch the tag source' );
	}

	public function test_recheck_turns_off_when_discovery_lost_the_capability(): void {
		$options                  = $this->options();
		$this->transport->answers = array( new HttpResponse( 200, array(), self::discovery( false ) ) );
		$out                      = ( new Recheck( $options, new Http( $this->transport, '0.0.0-test' ) ) )->run( 1800000100 );
		self::assertSame( array( 'discovery' => 'stored', 'proxy' => 'skipped' ), $out );
		self::assertCount( 1, $this->transport->requests, 'no proxy check without the capability' );
		self::assertSame( Options::TAG_DIRECT, $options->effective_tag_source() );
	}

	public function test_recheck_does_nothing_unless_the_proxy_is_chosen(): void {
		$options = $this->options( array( 'tag_source' => Options::TAG_DIRECT ) );
		$out     = ( new Recheck( $options, new Http( $this->transport, '0.0.0-test' ) ) )->run( 1800000100 );
		self::assertSame( array( 'discovery' => 'skipped', 'proxy' => 'skipped' ), $out );
		self::assertSame( array(), $this->transport->requests );
	}
}
