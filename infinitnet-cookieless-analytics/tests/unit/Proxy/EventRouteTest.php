<?php
/**
 * The proxied event path.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Proxy\Breaker;
use Infinitnet\CookielessAnalyticsWP\Proxy\EventRoute;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyConfig;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyRequest;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;

final class EventRouteTest extends ProxyTestCase {

	/** Forwards one request and returns the answer. */
	private function post( ?ProxyRequest $request = null, ?EventRoute $route = null ): \Infinitnet\CookielessAnalyticsWP\Proxy\ProxyResponse {
		list( $response, $after ) = ( $route ?? $this->route() )->handle( $request ?? self::request() );
		if ( null !== $after ) {
			$after();
		}
		return $response;
	}

	public function test_page_view_is_forwarded_rebuilt_with_the_proxy_headers(): void {
		$this->transport->answers[] = self::ok204();
		$body                       = self::body( 'pv', array( 'r' => 'https://www.example.com/a?b=c' ) );
		$response                   = $this->post( self::request( array( 'sec-gpc' => '1', 'dnt' => '1', 'sec-ch-ua-mobile' => '?0', 'sec-ch-ua-platform' => '"Linux"' ), $body ) );

		self::assertSame( 204, $response->status );
		self::assertSame( EventRoute::FORWARDED, $response->outcome );
		self::assertCount( 1, $this->transport->requests );
		$sent = $this->transport->requests[0];
		self::assertSame( 'https://engine.example.com/_/e', $sent['url'], 'fixed target: engine origin plus collectPath' );
		self::assertEquals( json_decode( $body, true ), json_decode( $sent['args']['body'], true ), 'the checked fields of the browser body' );
		self::assertSame( 'POST', $sent['args']['method'] );
		self::assertSame( 0, $sent['args']['redirection'], 'never follows a redirect' );
		self::assertTrue( $sent['args']['sslverify'] );
		self::assertSame( array(), $sent['args']['cookies'] );
		self::assertSame( self::UA, $sent['args']['user-agent'], 'the visitor user agent, never the WordPress one' );
		self::assertSame(
			array(
				'Content-Type'       => 'text/plain',
				'Origin'             => 'https://shop.example.com',
				'X-EC-Proxy-Key'     => self::SECRET,
				'X-EC-Client-IP'     => self::VISITOR,
				'Accept-Language'    => 'en-US,en;q=0.9',
				'Sec-GPC'            => '1',
				'DNT'                => '1',
				'Sec-CH-UA-Mobile'   => '?0',
				'Sec-CH-UA-Platform' => '"Linux"',
			),
			$sent['args']['headers']
		);
	}

	public function test_header_allowlist_drops_everything_else(): void {
		$this->transport->answers[] = self::ok204();
		$this->post(
			self::request(
				array(
					'cookie'             => 'wordpress_logged_in_x=secret',
					'authorization'      => 'Bearer x',
					'referer'            => 'https://shop.example.com/private',
					'x-forwarded-for'    => '198.51.100.1',
					'x-forwarded-host'   => 'evil.example.com',
					'x-api-key'          => 'ab12cd34.secret',
					'x-ec-country'       => 'DE',
					'cf-ipcountry'       => 'DE',
					'host'               => 'evil.example.com',
					'x-real-ip'          => '198.51.100.2',
					'accept'             => '*/*',
					'sec-fetch-mode'     => 'cors',
					'content-length'     => '120',
				),
				self::body()
			)
		);
		$headers = array_change_key_case( $this->sent_headers() );
		foreach ( array( 'cookie', 'authorization', 'referer', 'x-forwarded-for', 'x-forwarded-host', 'x-api-key', 'x-ec-country', 'cf-ipcountry', 'host', 'x-real-ip', 'accept', 'sec-fetch-mode', 'content-length', 'user-agent' ) as $name ) {
			self::assertArrayNotHasKey( $name, $headers, $name );
		}
		self::assertSame( array( 'accept-language', 'content-type', 'origin', 'x-ec-client-ip', 'x-ec-proxy-key' ), self::sorted_keys( $headers ) );
		self::assertSame( self::VISITOR, $headers['x-ec-client-ip'], 'X-Forwarded-For from an untrusted connection is ignored' );
	}

	public function test_target_never_comes_from_the_request(): void {
		$this->transport->answers[] = self::ok204();
		$request                    = new ProxyRequest( 'POST', '/_/e', array( 'user-agent' => self::UA, 'host' => 'internal.example.com', 'x-original-url' => 'http://10.0.0.1/' ), self::VISITOR, self::body( 'pv', array( 'u' => '/http://169.254.169.254/' ) ) );
		$this->post( $request );
		self::assertSame( 'https://engine.example.com/_/e', $this->transport->requests[0]['url'] );
		self::assertSame( 'https://engine.example.com/_/e', $this->route()->target() );
	}

	public function test_origin_sent_to_the_engine_is_the_sites_https_origin(): void {
		$this->transport->answers[] = self::ok204();
		$config                     = $this->config( array(), 'http://127.0.0.1:9400/' );
		$this->post( self::request( array( 'origin' => 'http://127.0.0.1:9400' ) ), $this->route( $config ) );
		self::assertSame( 'https://127.0.0.1:9400', $this->sent_headers()['Origin'] );
	}

	/** @return array<string, array{0: array<string, string|null>, 1: string, 2: string}> */
	public static function dropped(): array {
		return array(
			'foreign origin'          => array( array( 'origin' => 'https://evil.example.com' ), '', EventRoute::FOREIGN_ORIGIN ),
			'null origin'             => array( array( 'origin' => 'null' ), '', EventRoute::FOREIGN_ORIGIN ),
			'origin of another port'  => array( array( 'origin' => 'https://shop.example.com:8443' ), '', EventRoute::FOREIGN_ORIGIN ),
			'origin with http scheme' => array( array( 'origin' => 'http://shop.example.com' ), '', EventRoute::FOREIGN_ORIGIN ),
			'cross site fetch'        => array( array( 'sec-fetch-site' => 'cross-site' ), '', EventRoute::CROSS_SITE ),
			'same site fetch'         => array( array( 'sec-fetch-site' => 'same-site' ), '', EventRoute::CROSS_SITE ),
			'loop: proxy key header'  => array( array( 'x-ec-proxy-key' => self::SECRET ), '', EventRoute::LOOP ),
			'loop: client ip header'  => array( array( 'x-ec-client-ip' => '198.51.100.1' ), '', EventRoute::LOOP ),
			'no user agent'           => array( array( 'user-agent' => null ), '', EventRoute::NO_AGENT ),
			'blank user agent'        => array( array( 'user-agent' => '  ' ), '', EventRoute::NO_AGENT ),
			'user agent with newline' => array( array( 'user-agent' => "Mozilla/5.0\r\nX-EC-Client-IP: 1.2.3.4" ), '', EventRoute::NO_AGENT ),
			'declared length too big' => array( array( 'content-length' => '8193' ), '', EventRoute::TOO_LARGE ),
			'odd content length'      => array( array( 'content-length' => '12abc' ), '', EventRoute::TOO_LARGE ),
			'not json'                => array( array(), 'v=1&t=pv', EventRoute::INVALID_BODY ),
			'json list'               => array( array(), '[1,2]', EventRoute::INVALID_BODY ),
			'empty body'              => array( array(), '', EventRoute::INVALID_BODY ),
			'wrong version'           => array( array(), '{"v":2,"t":"pv","k":"abcdefghij0123456789"}', EventRoute::INVALID_BODY ),
			'version as string'       => array( array(), '{"v":"1","t":"pv","k":"abcdefghij0123456789"}', EventRoute::INVALID_BODY ),
			'unknown type'            => array( array(), '{"v":1,"t":"zz","k":"abcdefghij0123456789"}', EventRoute::INVALID_BODY ),
			'no key'                  => array( array(), '{"v":1,"t":"pv"}', EventRoute::INVALID_BODY ),
			'another site key'        => array( array(), '{"v":1,"t":"pv","k":"zzzzzzzzzz0123456789"}', EventRoute::WRONG_KEY ),
			'loopback connection'     => array( array(), '', EventRoute::NO_ADDRESS ),
		);
	}

	/**
	 * @param array<string, string|null> $headers Headers over the defaults.
	 */
	#[DataProvider( 'dropped' )]
	public function test_dropped_posts_get_204_and_are_not_forwarded( array $headers, string $body, string $outcome ): void {
		$remote   = EventRoute::NO_ADDRESS === $outcome ? '127.0.0.1' : self::VISITOR;
		$response = $this->post( self::request( $headers, '' === $body && EventRoute::INVALID_BODY !== $outcome ? null : $body, $remote ) );
		self::assertSame( 204, $response->status );
		self::assertSame( $outcome, $response->outcome );
		self::assertSame( array(), $this->transport->requests, 'nothing forwarded' );
		self::assertSame( '', $response->body );
		self::assertSame( 'no-store', $response->header( 'cache-control' ) );
	}

	public function test_size_limit_matches_the_engine(): void {
		$limit = Limits::PROXY_BODY_MAX;
		self::assertSame( 8192, $limit );

		$this->transport->answers[] = self::ok204();
		$ok                         = $this->post( self::request( array(), self::sized_body( $limit ) ) );
		self::assertSame( EventRoute::FORWARDED, $ok->outcome, 'exactly 8,192 bytes is accepted' );
		self::assertCount( 1, $this->transport->requests );
		self::assertArrayNotHasKey( 'x', json_decode( $this->transport->requests[0]['args']['body'], true ), 'the padding field is not forwarded' );

		$big = $this->post( self::request( array(), self::sized_body( $limit + 1 ) ) );
		self::assertSame( EventRoute::TOO_LARGE, $big->outcome );
		self::assertCount( 1, $this->transport->requests );
	}

	public function test_unknown_and_revenue_fields_are_not_forwarded(): void {
		$this->transport->answers[] = self::ok204();
		$body                       = self::body( 'ev', array( 'name' => 'signup', 'val' => 99.5, 'cur' => 'USD', 'oid' => 'o1', 'evil' => '<script>', 'p' => array( 'plan' => 'pro', 'bad key' => 'x', 'ctl' => "a\nb", 'on' => true ) ) );
		$this->post( self::request( array(), $body ) );
		$sent = json_decode( $this->transport->requests[0]['args']['body'], true );
		self::assertSame( array( 'h', 'k', 'name', 'p', 'sid', 't', 'u', 'v' ), self::sorted_keys( $sent ), 'no val, cur, oid or unknown field' );
		self::assertSame( array( 'plan' => 'pro', 'on' => true ), $sent['p'], 'invalid property keys and values are dropped' );
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>}> */
	public static function invalid_bodies(): array {
		return array(
			'path with a scheme'  => array( 'pv', array( 'u' => 'https://evil.example.com/' ) ),
			'protocol relative'   => array( 'pv', array( 'u' => '//evil.example.com/' ) ),
			'control in the path' => array( 'pv', array( 'u' => "/a\r\nb" ) ),
			'markup in the path'  => array( 'pv', array( 'u' => '/a<script>alert(1)</script>' ) ),
			'quote in the path'   => array( 'pv', array( 'u' => '/a"onmouseover="x' ) ),
			'space in the path'   => array( 'pv', array( 'u' => '/a b' ) ),
			'bad percent escape'  => array( 'pv', array( 'u' => '/a%zz' ) ),
			'backslash in path'   => array( 'pv', array( 'u' => '/a\\b' ) ),
			'markup in referrer'  => array( 'pv', array( 'r' => 'https://www.example.com/a<b>' ) ),
			'markup in event url' => array( 'ev', array( 'name' => 'x', 'u' => '/<img src=x>' ) ),
			'bad referrer'        => array( 'pv', array( 'r' => 'javascript:alert(1)' ) ),
			'ftp referrer'        => array( 'pv', array( 'r' => 'ftp://files.example.com/a' ) ),
			'width out of range'  => array( 'pv', array( 'w' => 100001 ) ),
			'bad hit id'          => array( 'pv', array( 'h' => 'ABC' ) ),
			'bad session id'      => array( 'pv', array( 'sid' => 'short' ) ),
			'negative duration'   => array( 'en', array( 'd' => -1 ) ),
			'scroll over 100'     => array( 'en', array( 's' => 101 ) ),
			'reserved event name' => array( 'ev', array( 'name' => '_secret' ) ),
			'bad event name'      => array( 'ev', array( 'name' => 'a<b' ) ),
		);
	}

	/**
	 * @param string               $type  Event type.
	 * @param array<string, mixed> $extra Fields over the defaults.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_bodies' )]
	public function test_a_post_with_an_invalid_field_is_not_forwarded( string $type, array $extra ): void {
		$response = $this->post( self::request( array(), self::body( $type, $extra ) ) );
		self::assertSame( EventRoute::INVALID_BODY, $response->outcome );
		self::assertSame( array(), $this->transport->requests );
	}

	public function test_encoded_paths_with_queries_still_pass(): void {
		$this->transport->answers[] = self::ok204();
		$path                       = '/shop/caf%C3%A9-(2)/?a=1&b=x%20y&c=a+b';
		$this->post( self::request( array(), self::body( 'pv', array( 'u' => $path, 'r' => 'https://www.example.com/a?b=c' ) ) ) );
		$sent = json_decode( $this->transport->requests[0]['args']['body'], true );
		self::assertSame( $path, $sent['u'] );
	}

	public function test_visitor_headers_of_another_form_are_not_forwarded(): void {
		$this->transport->answers[] = self::ok204();
		$this->post( self::request( array( 'sec-gpc' => '0', 'dnt' => 'yes', 'sec-ch-ua-mobile' => 'maybe', 'sec-ch-ua-platform' => 'Linux; DROP', 'accept-language' => '<b>en</b>' ) ) );
		$headers = $this->sent_headers();
		foreach ( array( 'Sec-GPC', 'DNT', 'Sec-CH-UA-Mobile', 'Sec-CH-UA-Platform', 'Accept-Language' ) as $name ) {
			self::assertArrayNotHasKey( $name, $headers );
		}
	}

	public function test_no_address_from_a_trusted_proxy_without_the_header(): void {
		$config   = $this->config(
			array(
				'proxy_ip_header'      => 'x-forwarded-for',
				'proxy_trusted_ranges' => array( '127.0.0.1/32' ),
			)
		);
		$response = $this->post( self::request( array(), null, '127.0.0.1' ), $this->route( $config ) );
		self::assertSame( EventRoute::NO_ADDRESS, $response->outcome );
		self::assertSame( array(), $this->transport->requests );
		self::assertSame( EventRoute::NO_ADDRESS, $this->state->get( EventRoute::NOTE_KEY )['code'] ?? null, 'kept for the admin note' );
	}

	public function test_trusted_proxy_address_and_country(): void {
		$this->transport->answers[] = self::ok204();
		$config                     = $this->config(
			array(
				'proxy_ip_header'      => 'cf-connecting-ip',
				'proxy_trusted_ranges' => array( '127.0.0.1/32' ),
				'proxy_country_header' => 'cf-ipcountry',
			)
		);
		$this->post( self::request( array( 'cf-connecting-ip' => '2001:db8::7', 'cf-ipcountry' => 'fi' ), null, '127.0.0.1' ), $this->route( $config ) );
		$headers = $this->sent_headers();
		self::assertSame( '2001:db8::7', $headers['X-EC-Client-IP'] );
		self::assertSame( 'FI', $headers['X-EC-Country'] );
	}

	public function test_country_only_from_a_trusted_proxy_and_only_valid(): void {
		$config = $this->config(
			array(
				'proxy_ip_header'      => 'cf-connecting-ip',
				'proxy_trusted_ranges' => array( '10.0.0.0/8' ),
				'proxy_country_header' => 'cf-ipcountry',
			)
		);
		$this->transport->answers = array( self::ok204(), self::ok204(), self::ok204() );
		// Direct visitor: the country header is the visitor's own and is ignored.
		$this->post( self::request( array( 'cf-ipcountry' => 'DE' ) ), $this->route( $config ) );
		self::assertArrayNotHasKey( 'X-EC-Country', $this->sent_headers() );
		// Trusted proxy, but XX and garbage are dropped.
		foreach ( array( 'XX', 'D1' ) as $value ) {
			$this->post( self::request( array( 'cf-connecting-ip' => '198.51.100.9', 'cf-ipcountry' => $value ), null, '10.0.0.5' ), $this->route( $config ) );
			self::assertArrayNotHasKey( 'X-EC-Country', $this->sent_headers(), $value );
		}
	}

	public function test_not_active_is_never_forwarded(): void {
		$inactive = ProxyConfig::from_options( $this->options( array(), true, true, 'denied' ), self::HOME, false );
		self::assertFalse( $inactive->active() );
		$response = $this->post( null, $this->route( $inactive ) );
		self::assertSame( EventRoute::NOT_ACTIVE, $response->outcome );
		self::assertSame( array(), $this->transport->requests );
	}

	public function test_preflight_allows_only_content_type(): void {
		list( $response, $after ) = $this->route()->handle( self::request( array(), '', self::VISITOR, 'OPTIONS' ) );
		self::assertNull( $after );
		self::assertSame( 204, $response->status );
		self::assertSame( 'content-type', $response->header( 'access-control-allow-headers' ) );
		self::assertSame( 'POST', $response->header( 'access-control-allow-methods' ) );
		self::assertSame( self::ORIGIN, $response->header( 'access-control-allow-origin' ), 'the site itself, not *' );
		self::assertSame( array(), $this->transport->requests );

		$get = $this->post( self::request( array(), '', self::VISITOR, 'GET' ) );
		self::assertSame( EventRoute::BAD_METHOD, $get->outcome );
	}

	public function test_engagement_is_answered_first_and_forwarded_after(): void {
		$this->transport->answers[] = self::ok204();
		list( $response, $after )   = $this->route()->handle( self::request( array(), self::body( 'en' ) ) );
		self::assertSame( 204, $response->status );
		self::assertSame( EventRoute::DEFERRED, $response->outcome );
		self::assertSame( array(), $this->transport->requests, 'not sent before the answer' );
		self::assertInstanceOf( \Closure::class, $after );
		$after();
		self::assertCount( 1, $this->transport->requests );
		$expected = json_decode( self::body( 'en' ), true );
		unset( $expected['u'] );
		self::assertEquals( $expected, json_decode( $this->transport->requests[0]['args']['body'], true ), 'an engagement update carries no path' );
	}

	public function test_events_are_forwarded_before_the_answer(): void {
		$this->transport->answers[] = new HttpResponse( 503, array( 'retry-after' => '7' ) );
		list( $response, $after )   = $this->route()->handle( self::request( array(), self::body( 'ev', array( 'name' => 'signup' ) ) ) );
		self::assertNull( $after );
		self::assertCount( 1, $this->transport->requests );
		self::assertSame( 503, $response->status, 'the engine answer reaches the page script' );
	}

	/** @return array<string, array{0: HttpResponse, 1: int, 2: string, 3: string, 4: bool}> */
	public static function engine_answers(): array {
		return array(
			'204'                 => array( new HttpResponse( 204 ), 204, '', EventRoute::FORWARDED, false ),
			'200'                 => array( new HttpResponse( 200 ), 204, '', EventRoute::FORWARDED, false ),
			'503 retry after'     => array( new HttpResponse( 503, array( 'retry-after' => '42' ) ), 503, '42', EventRoute::ENGINE_BUSY, false ),
			'503 retry after big' => array( new HttpResponse( 503, array( 'retry-after' => '999999' ) ), 503, '3600', EventRoute::ENGINE_BUSY, false ),
			'503 without'         => array( new HttpResponse( 503 ), 503, '', EventRoute::ENGINE_ERROR, true ),
			'503 bad retry after' => array( new HttpResponse( 503, array( 'retry-after' => 'soon' ) ), 503, '', EventRoute::ENGINE_ERROR, true ),
			'403 foreign origin'  => array( new HttpResponse( 403 ), 204, '', EventRoute::ENGINE_REFUSED, true ),
			'302 redirect'        => array( new HttpResponse( 302, array( 'location' => 'https://evil.example.com/' ) ), 204, '', EventRoute::ENGINE_ERROR, true ),
			'404'                 => array( new HttpResponse( 404 ), 204, '', EventRoute::ENGINE_ERROR, true ),
			'500'                 => array( new HttpResponse( 500 ), 503, '5', EventRoute::ENGINE_DOWN, true ),
			'timeout'             => array( HttpResponse::failure( HttpResponse::ERROR_TIMEOUT ), 503, '5', EventRoute::ENGINE_DOWN, true ),
			'network'             => array( HttpResponse::failure( HttpResponse::ERROR_NETWORK ), 503, '5', EventRoute::ENGINE_DOWN, true ),
		);
	}

	#[DataProvider( 'engine_answers' )]
	public function test_engine_answers( HttpResponse $answer, int $status, string $retry_after, string $outcome, bool $counts ): void {
		$this->transport->answers[] = $answer;
		$response                   = $this->post();
		self::assertSame( $status, $response->status );
		self::assertSame( $retry_after, $response->header( 'retry-after' ) );
		self::assertSame( $outcome, $response->outcome );
		self::assertSame( $counts, null !== $this->state->get( EventRoute::BREAKER_KEY ), 'counted toward the breaker' );
		self::assertSame( '', $response->body );
		self::assertStringNotContainsString( self::SECRET, (string) json_encode( array( $response->headers, $response->body, $response->outcome ) ) );
	}

	public function test_breaker_opens_and_answers_204_without_calling_the_engine(): void {
		for ( $i = 0; $i < Breaker::THRESHOLD; $i++ ) {
			$this->transport->answers[] = HttpResponse::failure( HttpResponse::ERROR_TIMEOUT );
			$response                   = $this->post();
			self::assertSame( 503, $response->status );
			$this->time += 1;
		}
		self::assertCount( Breaker::THRESHOLD, $this->transport->requests );
		$open = $this->post();
		self::assertSame( 204, $open->status, 'open circuit: 204, so the page script neither retries nor waits' );
		self::assertSame( EventRoute::BREAKER_OPEN, $open->outcome );
		self::assertCount( Breaker::THRESHOLD, $this->transport->requests, 'no call while open' );
		self::assertSame( EventRoute::BREAKER_OPEN, $this->state->get( EventRoute::NOTE_KEY )['code'] ?? null );

		// After the open time one probe goes out; its success closes the circuit.
		$this->time                += Breaker::BASE_OPEN;
		$this->transport->answers[] = self::ok204();
		self::assertSame( EventRoute::FORWARDED, $this->post()->outcome );
		self::assertNull( $this->state->get( EventRoute::BREAKER_KEY ) );
		$this->transport->answers[] = self::ok204();
		self::assertSame( EventRoute::FORWARDED, $this->post()->outcome );
	}

	public function test_failed_probe_backs_off(): void {
		for ( $i = 0; $i < Breaker::THRESHOLD; $i++ ) {
			$this->transport->answers[] = new HttpResponse( 500 );
			$this->post();
		}
		$this->time                += Breaker::BASE_OPEN;
		$this->transport->answers[] = new HttpResponse( 500 );
		self::assertSame( EventRoute::ENGINE_DOWN, $this->post()->outcome, 'the probe' );
		$calls        = count( $this->transport->requests );
		$this->time  += Breaker::BASE_OPEN;
		self::assertSame( EventRoute::BREAKER_OPEN, $this->post()->outcome, 'second open lasts twice as long' );
		self::assertCount( $calls, $this->transport->requests );
	}

	public function test_visitor_rate_limit_is_silent_and_per_visitor(): void {
		$route = $this->route( null, array( 'visitor_burst' => 3, 'visitor_rate' => 0.01 ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->transport->answers[] = self::ok204();
			self::assertSame( EventRoute::FORWARDED, $this->post( null, $route )->outcome );
		}
		$limited = $this->post( null, $route );
		self::assertSame( 204, $limited->status );
		self::assertSame( EventRoute::VISITOR_RATE, $limited->outcome );
		self::assertCount( 3, $this->transport->requests );

		$this->transport->answers[] = self::ok204();
		self::assertSame( EventRoute::FORWARDED, $this->post( self::request( array(), null, '198.51.100.20' ), $route )->outcome, 'another visitor has its own bucket' );

		$stored = implode( ' ', array_keys( $this->state->values ) ) . (string) json_encode( $this->state->values );
		self::assertStringNotContainsString( self::VISITOR, $stored, 'the address itself is never stored' );
		self::assertStringNotContainsString( '198.51.100.20', $stored );
	}

	public function test_visitor_key_changes_daily(): void {
		$route = $this->route( null, array( 'visitor_burst' => 1, 'visitor_rate' => 0.01 ) );
		$this->transport->answers[] = self::ok204();
		$this->post( null, $route );
		$today = array_filter( array_keys( $this->state->values ), static fn( string $k ): bool => str_starts_with( $k, 'v_' ) );
		$this->time += 86400;
		$this->transport->answers[] = self::ok204();
		$this->post( null, $route );
		$both = array_filter( array_keys( $this->state->values ), static fn( string $k ): bool => str_starts_with( $k, 'v_' ) );
		self::assertCount( 1, $today );
		self::assertCount( 2, $both );
	}

	public function test_site_rate_limit_answers_503_with_retry_after(): void {
		$route = $this->route( null, array( 'site_burst' => 2, 'site_rate' => 0.5 ) );
		$this->transport->answers = array( self::ok204(), self::ok204() );
		$this->post( self::request( array(), null, '198.51.100.1' ), $route );
		$this->post( self::request( array(), null, '198.51.100.2' ), $route );
		$limited = $this->post( self::request( array(), null, '198.51.100.3' ), $route );
		self::assertSame( 503, $limited->status );
		self::assertSame( EventRoute::SITE_RATE, $limited->outcome );
		self::assertSame( '2', $limited->header( 'retry-after' ) );
		self::assertCount( 2, $this->transport->requests );
	}

	public function test_limits_are_bounded(): void {
		$clean = EventRoute::clean_limits(
			array(
				'visitor_burst' => 0,
				'visitor_rate'  => -5,
				'site_burst'    => 1e9,
				'site_rate'     => 'x',
			)
		);
		self::assertSame( 1.0, $clean['visitor_burst'] );
		self::assertSame( 0.01, $clean['visitor_rate'] );
		self::assertSame( 5000.0, $clean['site_burst'] );
		self::assertSame( 20.0, $clean['site_rate'] );
	}

	public function test_secret_never_leaves_except_in_its_header(): void {
		$this->transport->answers = array( self::ok204(), new HttpResponse( 403 ), HttpResponse::failure( HttpResponse::ERROR_NETWORK ) );
		$outputs                  = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$r         = $this->post();
			$outputs[] = array( $r->status, $r->headers, $r->body, $r->outcome );
		}
		$outputs[] = $this->state->values;
		$outputs[] = print_r( $this->config(), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- checks that debug output hides the secret.
		self::assertStringNotContainsString( self::SECRET, (string) json_encode( $outputs ) );
		foreach ( $this->transport->requests as $sent ) {
			$copy = $sent['args'];
			unset( $copy['headers']['X-EC-Proxy-Key'] );
			self::assertStringNotContainsString( self::SECRET, (string) json_encode( array( $sent['url'], $copy ) ) );
		}
	}

	/** A valid page view body of exactly $size bytes. */
	private static function sized_body( int $size ): string {
		$base = self::body( 'pv', array( 'u' => '/' ) );
		$pad  = $size - strlen( $base ) - strlen( ',"x":""' );
		return substr( $base, 0, -1 ) . ',"x":"' . str_repeat( 'a', max( 0, $pad ) ) . '"}';
	}

	/**
	 * Sorted keys.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return list<string>
	 */
	private static function sorted_keys( array $values ): array {
		$keys = array_keys( $values );
		sort( $keys );
		return $keys;
	}
}
