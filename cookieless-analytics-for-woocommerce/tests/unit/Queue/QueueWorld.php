<?php
/**
 * The order queue wired with fakes.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Engine\AgentClient;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Support\Logger;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayLockStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\FakeClock;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\RecordingTransport;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders\OrderFixtures;
use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderRef;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\PayloadBuilder;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\Reconciler;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Control;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\QueueState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Runner;

final class QueueWorld {

	public ArrayOutbox $outbox;

	public ArrayOrderStore $orders;

	public RecordingTransport $transport;

	public FakeClock $clock;

	public FakeScheduler $scheduler;

	public ArrayOptionStore $store;

	public QueueState $state;

	public Options $options;

	public AgentClient $client;

	public OrderFilter $filter;

	public PayloadBuilder $builder;

	public Reconciler $reconciler;

	public Lock $lock;

	public ArrayLockStore $locks;

	/** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
	public array $log = array();

	/**
	 * @param array<string, mixed> $settings Order settings on top of the defaults.
	 */
	public function __construct( array $settings = array(), string $site = 'shop' ) {
		$this->outbox     = new ArrayOutbox();
		$this->orders     = new ArrayOrderStore();
		$this->transport  = new RecordingTransport();
		$this->clock      = new FakeClock( OrderFixtures::NOW );
		$this->scheduler  = new FakeScheduler();
		$this->store      = new ArrayOptionStore();
		$this->state      = new QueueState( $this->store );
		$this->options    = AgentClientTest::options( $site );
		$this->client     = new AgentClient( new Http( $this->transport, '1.0.0' ), $this->options, $this->clock );
		$this->filter     = OrderFixtures::filter( $settings );
		$this->builder    = new PayloadBuilder( new OrderRef( OrderFixtures::SECRET ), true === ( $settings['line_items'] ?? true ), true === ( $settings['coupon_codes'] ?? true ) );
		$client           = $this->client;
		$this->reconciler = new Reconciler( $this->outbox, $this->orders, $this->filter, $this->scheduler, $this->clock, static fn(): bool => $client->configured() );
		$this->locks      = new ArrayLockStore();
		$this->lock       = new Lock( $this->locks, $this->clock );
	}

	public function runner(): Runner {
		$log    = &$this->log;
		$logger = new Logger(
			true,
			static function ( string $level, string $message, array $context ) use ( &$log ): void {
				$log[] = array( $level, $message, $context );
			}
		);
		return new Runner( $this->outbox, $this->orders, $this->client, $this->builder, $this->filter, $this->reconciler, $this->state, $this->scheduler, $this->lock, $this->clock, $logger );
	}

	public function control(): Control {
		return new Control( $this->outbox, $this->state, $this->scheduler, $this->client, $this->clock );
	}

	/**
	 * Adds a sale row as the checkout capture does.
	 */
	public function capture( int $order_id, ?string $sid = OrderFixtures::SID, int $flags = 0, ?int $sid_at = null ): Row {
		$row         = new Row( $order_id, Row::OP_SALE, '', Row::HELD, $this->clock->now() );
		$row->sid    = $sid;
		$row->sid_at = null === $sid ? null : ( $sid_at ?? $this->clock->now() - 60 );
		$row->flags  = $flags;
		$this->outbox->insert( $row );
		return $row;
	}

	/**
	 * Queues an answer of the engine.
	 *
	 * @param list<array{index: int, reason: string}> $rejected Rejected items.
	 */
	public function answer_ok( int $accepted = 1, int $duplicates = 0, array $rejected = array() ): void {
		$this->transport->answers[] = AgentClientTest::ok( $accepted, $duplicates, $rejected );
	}

	public function answer( HttpResponse $response ): void {
		$this->transport->answers[] = $response;
	}

	/**
	 * Events of a recorded call.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function events( int $call ): array {
		return json_decode( $this->transport->requests[ $call ]['args']['body'], true )['events'];
	}

	/**
	 * Every event sent, over all calls.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function all_events(): array {
		$out = array();
		foreach ( array_keys( $this->transport->requests ) as $call ) {
			$out = array_merge( $out, $this->events( $call ) );
		}
		return $out;
	}

	public function ref( int $order_id ): string {
		return ( new OrderRef( OrderFixtures::SECRET ) )->for_order( $order_id );
	}
}
