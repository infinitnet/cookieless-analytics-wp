<?php
/**
 * Shared setup of the Admin tests.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueFigures;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;
use PHPUnit\Framework\TestCase;

abstract class AdminTestCase extends TestCase {

	protected const MATERIAL  = 'synthetic-salt-material-for-admin-tests-0123456789';
	protected const ENGINE    = 'https://engine.example.com';
	protected const SITE_KEY  = 'abcdefghij0123456789';
	protected const API_KEY   = 'ab12cd34.Zz_-9Zz_-9Zz_-9Zz_-9Zz_-9Zz_-9Zz_-9Zz_-9abc';
	protected const PROXY_KEY = 'pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7pQ-_7xyz';

	protected ArrayOptionStore $store;

	protected FakeClock $clock;

	protected RecordingTransport $transport;

	/** @var array<string, mixed> */
	protected array $constants = array();

	protected function setUp(): void {
		WpStub::reset();
		$this->store     = new ArrayOptionStore();
		$this->clock     = new FakeClock();
		$this->transport = new RecordingTransport();
		$this->constants = array();
		WpStub::$store   = $this->store;
	}

	protected function options( string $material = self::MATERIAL ): Options {
		return new Options(
			$this->store,
			new Crypto( $material ),
			false,
			fn( string $name ): mixed => $this->constants[ $name ] ?? null
		);
	}

	protected function http(): Http {
		return new Http( $this->transport, '0.0.0-test' );
	}

	protected function plugin(): Plugin {
		return new Plugin( $this->options(), $this->clock, $this->http() );
	}

	protected static function contract( bool $proxy = false, string $name_space = '__ec' ): Contract {
		list( $contract ) = Contract::parse( self::discovery_body( $proxy, $name_space ) );
		self::assertNotNull( $contract );
		return $contract;
	}

	protected static function discovery_body( bool $proxy = false, string $name_space = '__ec' ): string {
		$body = array(
			'v'           => 1,
			'pluginId'    => 'cookieless-analytics',
			'collectPath' => '/_/e',
			'scriptPath'  => '/_/e.js',
			'namespace'   => $name_space,
		);
		if ( $proxy ) {
			$body['proxy'] = true;
		}
		return (string) json_encode( $body );
	}

	/**
	 * Engine URL, site key and a discovery answer.
	 */
	protected function configure( bool $proxy = false ): Options {
		$options = $this->options();
		self::assertSame(
			array(),
			$options->update(
				array(
					'engine_url' => self::ENGINE,
					'site_key'   => self::SITE_KEY,
				)
			)
		);
		$options->save_contract( self::contract( $proxy ), $this->clock->now() - 120 );
		return $options;
	}

	protected static function answer( int $status, string $body = '', array $headers = array() ): HttpResponse {
		return new HttpResponse( $status, $headers, $body );
	}

	protected static function figures( QueueStats $stats ): QueueFigures {
		return new class( $stats ) implements QueueFigures {
			public function __construct( private QueueStats $stats ) {
			}

			public function figures(): QueueStats {
				return $this->stats;
			}
		};
	}

	/**
	 * Output of a callback.
	 */
	protected static function capture( callable $callback ): string {
		ob_start();
		try {
			$callback();
		} finally {
			$out = (string) ob_get_clean();
		}
		return $out;
	}
}
