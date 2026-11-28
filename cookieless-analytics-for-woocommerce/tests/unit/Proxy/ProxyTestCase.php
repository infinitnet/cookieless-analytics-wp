<?php
/**
 * Shared setup of the proxy tests.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Proxy\EventRoute;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyConfig;
use Infinitnet\CookielessAnalyticsWP\Proxy\ProxyRequest;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;
use PHPUnit\Framework\TestCase;

abstract class ProxyTestCase extends TestCase {

	protected const MATERIAL = 'synthetic-salt-material-for-proxy-tests-0123456789';
	protected const ENGINE   = 'https://engine.example.com';
	protected const HOME     = 'https://shop.example.com/';
	protected const ORIGIN   = 'https://shop.example.com';
	protected const SITE_KEY = 'abcdefghij0123456789';
	protected const SECRET   = 'pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7xyz';
	protected const UA       = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
	protected const VISITOR  = '203.0.113.7';

	protected ArrayOptionStore $store;

	protected RecordingTransport $transport;

	protected ArrayStateStore $state;

	protected float $time = 1800000000.0;

	protected function setUp(): void {
		$this->store     = new ArrayOptionStore();
		$this->transport = new RecordingTransport();
		$this->state     = new ArrayStateStore();
		$this->time      = 1800000000.0;
	}

	/**
	 * Options with the proxy chosen and, by default, in effect.
	 *
	 * @param array<string, mixed> $settings Extra settings.
	 * @param bool                 $capable  Discovery reported `proxy: true`.
	 * @param bool                 $secret   A proxy secret is stored.
	 * @param string               $check    Stored proxy check result.
	 */
	protected function options( array $settings = array(), bool $capable = true, bool $secret = true, string $check = Contract::PROXY_CHECK_OK ): Options {
		$options = new Options( $this->store, new Crypto( self::MATERIAL ), false, static fn( string $name ): mixed => null );
		$errors  = $options->update(
			array_merge(
				array(
					'engine_url' => self::ENGINE,
					'site_key'   => self::SITE_KEY,
					'tag_source' => Options::TAG_PROXY,
				),
				$settings
			)
		);
		self::assertSame( array(), $errors );
		list( $contract ) = Contract::parse( self::discovery( $capable ) );
		self::assertNotNull( $contract );
		$options->save_contract( $contract, 1799999000 );
		if ( $secret ) {
			self::assertSame( '', $options->set_proxy_secret( self::SECRET ) );
		}
		if ( '' !== $check ) {
			$options->save_proxy_check( $check, self::SITE_KEY, 1799999000 );
		}
		return $options;
	}

	protected static function discovery( bool $proxy = true, string $collect = '/_/e' ): string {
		$body = array(
			'v'           => 1,
			'pluginId'    => 'cookieless-analytics',
			'collectPath' => $collect,
			'scriptPath'  => '/_/e.js',
			'namespace'   => '__ec',
		);
		if ( $proxy ) {
			$body['proxy'] = true;
		}
		return (string) json_encode( $body );
	}

	/**
	 * An active configuration.
	 *
	 * @param array<string, mixed> $settings Extra settings.
	 * @param string               $home     Home URL.
	 */
	protected function config( array $settings = array(), string $home = self::HOME ): ProxyConfig {
		return ProxyConfig::from_options( $this->options( $settings ), $home, false );
	}

	/**
	 * The event route with the test doubles.
	 *
	 * @param ProxyConfig|null     $config Configuration; active by default.
	 * @param array<string, mixed> $limits Limits.
	 */
	protected function route( ?ProxyConfig $config = null, array $limits = array() ): EventRoute {
		return new EventRoute(
			$config ?? $this->config(),
			$this->transport,
			$this->state,
			fn(): float => $this->time,
			static fn( int $day ): string => 'day-key-' . $day,
			$limits
		);
	}

	/**
	 * A page view body of the site key.
	 *
	 * @param string               $type  Event type.
	 * @param array<string, mixed> $extra Extra fields.
	 */
	protected static function body( string $type = 'pv', array $extra = array() ): string {
		$base = array(
			'v'   => 1,
			't'   => $type,
			'k'   => self::SITE_KEY,
			'sid' => 'abcdefghijklmnopqrst',
			'h'   => 'abcdef123456',
			'u'   => '/shop/',
		);
		if ( 'en' === $type ) {
			$base['d'] = 1200;
		}
		return (string) json_encode( array_merge( $base, $extra ) );
	}

	/**
	 * A browser post.
	 *
	 * @param array<string, string> $headers Headers over the defaults; a null value removes one.
	 * @param string|null           $body    Body; a page view by default.
	 * @param string                $remote  `REMOTE_ADDR`.
	 * @param string                $method  Method.
	 */
	protected static function request( array $headers = array(), ?string $body = null, string $remote = self::VISITOR, string $method = 'POST' ): ProxyRequest {
		$base = array(
			'user-agent'      => self::UA,
			'origin'          => self::ORIGIN,
			'sec-fetch-site'  => 'same-origin',
			'content-type'    => 'text/plain;charset=UTF-8',
			'accept-language' => 'en-US,en;q=0.9',
		);
		$all  = array_filter( array_merge( $base, $headers ), static fn( $v ): bool => null !== $v );
		return new ProxyRequest( $method, '/_/e', $all, $remote, $body ?? self::body() );
	}

	protected static function ok204(): HttpResponse {
		return new HttpResponse( 204, array( 'cache-control' => 'no-store' ), '' );
	}

	/** Headers of the last forwarded request. */
	protected function sent_headers(): array {
		$last = end( $this->transport->requests );
		self::assertIsArray( $last, 'nothing was forwarded' );
		return $last['args']['headers'];
	}
}
