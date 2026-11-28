<?php
/**
 * Shared setup of the front end unit tests.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayLockStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;

final class FrontendFixture {

	public const ENGINE       = 'https://engine.example.com';
	public const SITE         = 'https://shop.example.com/';
	public const SITE_KEY     = 'abcdefghij0123456789';
	public const PROXY_SECRET = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcde';

	/**
	 * A plugin on an in-memory option store.
	 */
	public static function plugin( ?ArrayOptionStore $store = null ): Plugin {
		$store   = $store ?? new ArrayOptionStore();
		$clock   = new FakeClock();
		$options = new Options( $store, new Crypto( str_repeat( 's', 40 ) ), false, static fn(): mixed => null );
		return new Plugin( $options, $clock, new Http( new RecordingTransport(), '0.0.0' ), new Lock( new ArrayLockStore(), $clock ) );
	}

	/**
	 * A configured plugin: engine origin, site key and a discovery answer.
	 *
	 * @param array<string, mixed> $settings Extra settings.
	 */
	public static function configured( array $settings = array(), string $name_space = '__ec', bool $proxy = false, string $script_path = '/_/e.js' ): Plugin {
		$plugin = self::plugin();
		$errors = $plugin->options()->update(
			array_merge(
				array(
					'engine_url' => self::ENGINE,
					'site_key'   => self::SITE_KEY,
				),
				$settings
			)
		);
		if ( array() !== $errors ) {
			throw new \RuntimeException( 'Invalid test settings: ' . implode( ',', array_keys( $errors ) ) );
		}
		$body = array(
			'v'           => 1,
			'pluginId'    => 'cookieless-analytics',
			'collectPath' => '/_/e',
			'scriptPath'  => $script_path,
			'namespace'   => $name_space,
		);
		if ( $proxy ) {
			$body['proxy'] = true;
		}
		list( $contract, $error ) = Contract::parse( (string) json_encode( $body ) );
		if ( null === $contract ) {
			throw new \RuntimeException( 'Invalid test contract: ' . $error );
		}
		$plugin->options()->save_contract( $contract, 1 );
		return $plugin;
	}
}
