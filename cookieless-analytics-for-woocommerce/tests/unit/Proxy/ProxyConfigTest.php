<?php
/**
 * Proxy configuration: when the proxy is in effect, the fixed target, the root install rule.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyConfig;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyRequest;
use Infinitnet\CookielessAnalyticsWP\Proxy\Router;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProxyConfigTest extends ProxyTestCase {

	public function test_active_with_capability_secret_and_passed_check(): void {
		$config = $this->config();
		self::assertTrue( $config->active() );
		self::assertTrue( $config->chosen );
		self::assertSame( self::ENGINE, $config->engine_origin );
		self::assertSame( '/_/e', $config->collect_path );
		self::assertSame( '/_/e.js', $config->script_path );
		self::assertSame( self::ORIGIN, $config->site_origin );
		self::assertSame( self::ORIGIN, $config->forward_origin );
		self::assertSame( self::SECRET, $config->secret() );
	}

	/** @return array<string, array{0: array<string, mixed>, 1: bool, 2: bool, 3: string, 4: string}> */
	public static function inactive(): array {
		return array(
			'direct chosen'        => array( array( 'tag_source' => Options::TAG_DIRECT ), true, true, Contract::PROXY_CHECK_OK, ProxyConfig::NOT_CHOSEN ),
			'edge chosen'          => array( array( 'tag_source' => Options::TAG_EDGE ), true, true, Contract::PROXY_CHECK_OK, ProxyConfig::NOT_CHOSEN ),
			'no capability'        => array( array(), false, true, Contract::PROXY_CHECK_OK, ProxyConfig::NOT_READY ),
			'no secret'            => array( array(), true, false, Contract::PROXY_CHECK_OK, ProxyConfig::NOT_READY ),
			'check denied'         => array( array(), true, true, Contract::PROXY_CHECK_DENIED, ProxyConfig::NOT_READY ),
			'check never ran'      => array( array(), true, true, '', ProxyConfig::NOT_READY ),
			'check for other key'  => array( array( 'site_key' => 'zzzzzzzzzz0123456789' ), true, true, Contract::PROXY_CHECK_OK, ProxyConfig::NOT_READY ),
		);
	}

	/**
	 * @param array<string, mixed> $settings Settings.
	 */
	#[DataProvider( 'inactive' )]
	public function test_inactive( array $settings, bool $capable, bool $secret, string $check, string $reason ): void {
		$config = ProxyConfig::from_options( $this->options( $settings, $capable, $secret, $check ), self::HOME, false );
		self::assertFalse( $config->active() );
		self::assertSame( $reason, $config->reason );
		self::assertSame( '', $config->secret(), 'no secret while not active' );
	}

	public function test_subdirectory_install_cannot_use_the_proxy(): void {
		$config = ProxyConfig::from_options( $this->options(), 'https://www.example.com/blog/', false );
		self::assertFalse( $config->active() );
		self::assertSame( ProxyConfig::SUBDIRECTORY, $config->reason );
		self::assertSame( '/blog/', $config->home_path );
		self::assertTrue( $config->chosen );
		foreach ( array( 'https://www.example.com', 'https://www.example.com/', 'https://www.example.com//' ) as $root ) {
			self::assertSame( '/', ProxyConfig::from_options( $this->options(), $root, false )->home_path, $root );
		}
	}

	public function test_engine_that_is_the_site_itself_is_refused(): void {
		$config = ProxyConfig::from_options( $this->options( array( 'engine_url' => 'https://shop.example.com' ) ), 'http://shop.example.com/', false );
		self::assertSame( ProxyConfig::SELF_TARGET, $config->reason );
		self::assertSame( '', $config->secret() );
	}

	public function test_local_engine_needs_a_local_environment(): void {
		$options = $this->options();
		$this->store->values[ Options::SETTINGS ]['engine_url'] = 'http://127.0.0.1:8787';
		self::assertSame( '', $options->get( 'engine_url' ), 'stored local origin is refused outside local' );
		$local = new Options( $this->store, new \Infinitnet\CookielessAnalyticsWP\Support\Crypto( self::MATERIAL ), true, static fn( string $n ): mixed => null );
		self::assertTrue( ProxyConfig::from_options( $local, 'http://127.0.0.1:9400/', true )->active() );
		self::assertSame( 'https://127.0.0.1:9400', ProxyConfig::from_options( $local, 'http://127.0.0.1:9400/', true )->forward_origin );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
	public static function homes(): array {
		return array(
			'https root'       => array( 'https://Shop.Example.com/', 'https://shop.example.com', 'https://shop.example.com', '/' ),
			'http root'        => array( 'http://shop.example.com', 'http://shop.example.com', 'https://shop.example.com', '/' ),
			'default port'     => array( 'https://shop.example.com:443/', 'https://shop.example.com', 'https://shop.example.com', '/' ),
			'other port'       => array( 'http://127.0.0.1:9400/', 'http://127.0.0.1:9400', 'https://127.0.0.1:9400', '/' ),
			'subdirectory'     => array( 'https://www.example.com/shop', 'https://www.example.com', 'https://www.example.com', '/shop/' ),
			'user info'        => array( 'https://u:p@www.example.com/', '', '', '' ),
			'other scheme'     => array( 'ftp://www.example.com/', '', '', '' ),
			'not a url'        => array( 'nonsense', '', '', '' ),
		);
	}

	#[DataProvider( 'homes' )]
	public function test_split_home( string $url, string $origin, string $forward, string $path ): void {
		$home = ProxyConfig::split_home( $url );
		self::assertSame( $origin, $home['origin'] );
		self::assertSame( $forward, $home['forward'] );
		self::assertSame( $path, $home['path'] );
	}

	public function test_debug_output_hides_the_secret(): void {
		$config = $this->config();
		ob_start();
		var_dump( $config ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- checks __debugInfo().
		$dump = (string) ob_get_clean();
		self::assertStringNotContainsString( self::SECRET, $dump );
		self::assertStringNotContainsString( self::SECRET, print_r( $config, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- checks __debugInfo().
	}

	public function test_router_matches_only_the_exact_event_path(): void {
		self::assertTrue( Router::matches( 'POST', '/_/e', '/_/e' ) );
		self::assertTrue( Router::matches( 'options', '/_/e', '/_/e' ) );
		self::assertFalse( Router::matches( 'GET', '/_/e', '/_/e' ), 'GET falls through to WordPress' );
		self::assertFalse( Router::matches( 'HEAD', '/_/e', '/_/e' ) );
		self::assertFalse( Router::matches( 'POST', '/_/e/', '/_/e' ) );
		self::assertFalse( Router::matches( 'POST', '/blog/_/e', '/_/e' ) );
		self::assertFalse( Router::matches( 'POST', '/_/E', '/_/e' ) );
		self::assertFalse( Router::matches( 'POST', '/_/e', '' ) );
		self::assertSame( '/_/e', ProxyRequest::path_of( '/_/e?x=1#y' ) );
		self::assertSame( '/_/e', ProxyRequest::path_of( '/_/e' ) );
	}

	public function test_request_from_server_variables_is_unslashed(): void {
		$server  = array(
			'REQUEST_METHOD'          => 'POST',
			'REQUEST_URI'             => '/_/e?x=1',
			'REMOTE_ADDR'             => '203.0.113.7',
			'HTTP_USER_AGENT'         => 'Mozilla/5.0 (X11; Linux x86_64) \\"quoted\\"',
			'HTTP_SEC_CH_UA_PLATFORM' => '\\"Linux\\"',
			'HTTP_ACCEPT_LANGUAGE'    => 'en-US,en;q=0.9',
			'CONTENT_LENGTH'          => '12',
			'CONTENT_TYPE'            => 'text/plain',
			'PHP_SELF'                => '/index.php',
			'argv'                    => array(),
		);
		$request = ProxyRequest::from_server( $server, true, static fn( int $max ): string => substr( '{"v":1}', 0, $max ) );
		self::assertSame( 'POST', $request->method );
		self::assertSame( '/_/e', $request->path );
		self::assertSame( '"Linux"', $request->header( 'Sec-CH-UA-Platform' ), 'WordPress slashes $_SERVER; the header is forwarded verbatim' );
		self::assertSame( 'Mozilla/5.0 (X11; Linux x86_64) "quoted"', $request->header( 'user-agent' ) );
		self::assertSame( '12', $request->header( 'content-length' ) );
		self::assertSame( 'text/plain', $request->header( 'content-type' ) );
		self::assertSame( '203.0.113.7', $request->remote );
		self::assertFalse( $request->has( 'php-self' ) );
		self::assertSame( '{"v"', $request->body( 4 ) );
		$raw = ProxyRequest::from_server( $server, false, static fn( int $max ): string => '' );
		self::assertSame( '\\"Linux\\"', $raw->header( 'sec-ch-ua-platform' ), 'outside WordPress nothing is unslashed' );
	}

	public function test_router_answers_only_a_match_and_builds_the_route_lazily(): void {
		$built   = 0;
		$emitted = array();
		$route   = $this->route();
		$router  = new Router(
			static function () use ( &$built, $route ): array {
				return array(
					static function () use ( &$built, $route ) {
						++$built;
						return $route;
					},
					'/_/e',
				);
			},
			static function ( ProxyResponse $r, ?\Closure $after ) use ( &$emitted ): void {
				$emitted[] = $r->outcome;
			}
		);
		$request = static fn(): ProxyRequest => self::request( array(), null, '127.0.0.1' );
		self::assertFalse( $router->handle( '/', $request, 'POST' ) );
		self::assertFalse( $router->handle( '/_/e', $request, 'GET' ) );
		self::assertSame( 0, $built, 'no route built for other requests' );
		self::assertTrue( $router->handle( '/_/e', $request, 'POST' ) );
		self::assertSame( 1, $built );
		self::assertSame( array( 'no_address' ), $emitted );

		$off = new Router( static fn(): ?array => null, static function (): void {
			self::fail( 'emitted while the proxy is not chosen' );
		} );
		self::assertFalse( $off->handle( '/_/e', $request, 'POST' ) );
	}
}
