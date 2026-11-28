<?php
/**
 * Orders through the keyed endpoint: module boot.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\AgentClient;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module;
use Infinitnet\CookielessAnalyticsWP\Support\OptionStore;
use Infinitnet\CookielessAnalyticsWP\Support\QueueControl;
use Infinitnet\CookielessAnalyticsWP\Support\WpOptionStore;
use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\ActionScheduler;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Cleanup;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Control;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Outbox;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\OutboxStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\QueueState;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Runner;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Schema;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;

/**
 * Loaded by `Woo\Module` when WooCommerce is active. Wires the order hooks, the outbox, the runner on Action
 * Scheduler (`cawp_flush`, `cawp_cleanup`, group `cookieless-analytics`), and the queue figures and controls for the
 * admin: `Plugin::provide_queue_figures()` and `Plugin::provide_queue_control()` get the Control object, and two
 * admin-post actions (`Support\QueueControl::SEND_TEST_ACTION`, `RETRY_ACTION`) answer the buttons of the Status
 * tab:
 *
 * - `admin-post.php?action=cawp_send_test` (nonce action `cawp_send_test`): the "Send test" call; a pass resumes a
 *   paused queue;
 * - `admin-post.php?action=cawp_retry_failed` (nonce action `cawp_retry_failed`): puts failed rows back.
 *
 * Both need `manage_options` and redirect to the Status tab with `cawp_queue=<result code>`.
 */
final class Boot implements Module {

	/** Admin-post action and nonce action of "Send test". */
	public const SEND_TEST_ACTION = QueueControl::SEND_TEST_ACTION;

	/** Admin-post action and nonce action of "Retry failed". */
	public const RETRY_ACTION = QueueControl::RETRY_ACTION;

	/** Query argument of the redirect after a button. */
	public const RESULT_ARG = QueueControl::RESULT_ARG;

	/**
	 * Shared services.
	 *
	 * @var Plugin|null
	 */
	private ?Plugin $plugin = null;

	/**
	 * Option storage of the queue.
	 *
	 * @var OptionStore|null
	 */
	private ?OptionStore $store = null;

	/**
	 * Queue figures and controls, built on first use.
	 *
	 * @var Control|null
	 */
	private ?Control $control = null;

	/**
	 * Reconciler, built on first use.
	 *
	 * @var Reconciler|null
	 */
	private ?Reconciler $reconciler = null;

	/**
	 * Outbox, built on first use.
	 *
	 * @var OutboxStore|null
	 */
	private ?OutboxStore $outbox = null;

	/**
	 * Orders, built on first use.
	 *
	 * @var WcOrderStore|null
	 */
	private ?WcOrderStore $orders = null;

	/**
	 * Keyed client, built on first use.
	 *
	 * @var AgentClient|null
	 */
	private ?AgentClient $client = null;

	/**
	 * Scheduling, built on first use.
	 *
	 * @var Scheduler|null
	 */
	private ?Scheduler $scheduler = null;

	/**
	 * Whether the outbox table is current.
	 *
	 * @var bool|null
	 */
	private ?bool $ready = null;

	/**
	 * Constructor. `Plugin::register_modules()` builds it without arguments.
	 *
	 * @param OptionStore|null $store Option storage of the queue, for tests; the options table when null.
	 */
	public function __construct( ?OptionStore $store = null ) {
		$this->store = $store;
	}

	/**
	 * Registers the hooks.
	 *
	 * @param Plugin $plugin Shared services.
	 */
	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		$plugin->provide_queue_figures( $this->control() );
		$plugin->provide_queue_control( $this->control() );

		add_action( 'init', array( $this, 'init' ), 20 );
		add_action( Scheduler::FLUSH, array( $this, 'flush' ) );
		add_action( Scheduler::CLEANUP, array( $this, 'cleanup' ) );
		add_action( 'admin_post_' . self::SEND_TEST_ACTION, array( $this, 'handle_send_test' ) );
		add_action( 'admin_post_' . self::RETRY_ACTION, array( $this, 'handle_retry_failed' ) );
	}

	/**
	 * Creates the table when needed and registers the order hooks. Hook callback of `init`.
	 */
	public function init(): void {
		if ( ! $this->ready() ) {
			return;
		}
		$this->hooks()->register();
		// The daily cleanup also after an update that ran no activation hook; one lookup per admin request.
		if ( function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
			$this->scheduler()->ensure_cleanup( $this->plugin()->clock()->now() );
		}
	}

	/**
	 * Runs the queue. Hook callback of `cawp_flush`.
	 */
	public function flush(): void {
		if ( $this->ready() ) {
			$this->runner()->run();
		}
	}

	/**
	 * Daily cleanup. Hook callback of `cawp_cleanup`.
	 */
	public function cleanup(): void {
		if ( ! $this->ready() ) {
			return;
		}
		( new Cleanup( $this->outbox(), $this->plugin()->lock(), $this->plugin()->clock() ) )->run();
		// A paused queue repeats its key check here too, in case its scheduled run was lost.
		if ( $this->state()->paused() ) {
			$this->runner()->run();
		}
	}

	/**
	 * "Send test" button. Hook callback of `admin_post_cawp_send_test`.
	 */
	public function handle_send_test(): void {
		$this->guard( self::SEND_TEST_ACTION );
		$result = $this->ready() ? $this->control()->send_test() : null;
		$code   = null === $result ? 'not_ready' : ( $result->test_passed() ? 'test_ok' : 'test_failed' );
		$this->back( $code );
	}

	/**
	 * "Retry failed" button. Hook callback of `admin_post_cawp_retry_failed`.
	 */
	public function handle_retry_failed(): void {
		$this->guard( self::RETRY_ACTION );
		$moved = $this->ready() ? $this->control()->retry_failed() : 0;
		$this->back( 'retried_' . $moved );
	}

	/**
	 * The queue figures and controls.
	 *
	 * @return Control
	 */
	public function control(): Control {
		if ( null === $this->control ) {
			$this->control = new Control( $this->outbox(), $this->state(), $this->scheduler(), $this->client(), $this->plugin()->clock() );
		}
		return $this->control;
	}

	/**
	 * The reconciler.
	 *
	 * @return Reconciler
	 */
	public function reconciler(): Reconciler {
		if ( null === $this->reconciler ) {
			$client           = $this->client();
			$this->reconciler = new Reconciler( $this->outbox(), $this->orders(), $this->filter(), $this->scheduler(), $this->plugin()->clock(), static fn(): bool => $client->configured() );
		}
		return $this->reconciler;
	}

	/**
	 * The queue runner.
	 *
	 * @return Runner
	 */
	public function runner(): Runner {
		$plugin = $this->plugin();
		return new Runner( $this->outbox(), $this->orders(), $this->client(), $this->builder(), $this->filter(), $this->reconciler(), $this->state(), $this->scheduler(), $plugin->lock(), $plugin->clock(), $plugin->logger() );
	}

	/**
	 * Whether the outbox table is current; creates it on first use.
	 *
	 * @return bool
	 */
	private function ready(): bool {
		if ( null === $this->ready ) {
			$this->ready = Schema::ensure( $this->option_store() );
		}
		return $this->ready;
	}

	/**
	 * The order hooks.
	 *
	 * @return OrderHooks
	 */
	private function hooks(): OrderHooks {
		$client = $this->client();
		return new OrderHooks(
			$this->reconciler(),
			$this->orders(),
			$this->outbox(),
			$this->filter(),
			$this->scheduler(),
			$this->plugin()->clock(),
			true === $this->plugin()->options()->get( 'send_checkout' ),
			static fn(): bool => $client->configured()
		);
	}

	/**
	 * The payload builder from the current settings.
	 *
	 * @return PayloadBuilder
	 */
	private function builder(): PayloadBuilder {
		$options = $this->plugin()->options();
		return new PayloadBuilder( new OrderRef( $options->ref_secret() ), true === $options->get( 'line_items' ), true === $options->get( 'coupon_codes' ) );
	}

	/**
	 * The outbox.
	 *
	 * @return OutboxStore
	 */
	private function outbox(): OutboxStore {
		if ( null === $this->outbox ) {
			$this->outbox = new Outbox();
		}
		return $this->outbox;
	}

	/**
	 * Orders through the CRUD API.
	 *
	 * @return WcOrderStore
	 */
	private function orders(): WcOrderStore {
		if ( null === $this->orders ) {
			$this->orders = new WcOrderStore( new OrderReader( new Subscriptions() ) );
		}
		return $this->orders;
	}

	/**
	 * The order filter.
	 *
	 * @return OrderFilter
	 */
	private function filter(): OrderFilter {
		return new OrderFilter( $this->plugin()->order_policy() );
	}

	/**
	 * The keyed client.
	 *
	 * @return AgentClient
	 */
	private function client(): AgentClient {
		if ( null === $this->client ) {
			$plugin       = $this->plugin();
			$this->client = new AgentClient( $plugin->http(), $plugin->options(), $plugin->clock() );
		}
		return $this->client;
	}

	/**
	 * The queue state.
	 *
	 * @return QueueState
	 */
	private function state(): QueueState {
		return new QueueState( $this->option_store() );
	}

	/**
	 * Scheduling.
	 *
	 * @return Scheduler
	 */
	private function scheduler(): Scheduler {
		if ( null === $this->scheduler ) {
			$this->scheduler = new ActionScheduler();
		}
		return $this->scheduler;
	}

	/**
	 * Option storage.
	 *
	 * @return OptionStore
	 */
	private function option_store(): OptionStore {
		if ( null === $this->store ) {
			$this->store = new WpOptionStore();
		}
		return $this->store;
	}

	/**
	 * Shared services.
	 *
	 * @return Plugin
	 */
	private function plugin(): Plugin {
		return $this->plugin ?? Plugin::instance();
	}

	/**
	 * Capability and nonce check of an admin button; ends the request on failure.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cookieless-analytics-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirects to the Status tab with a result code.
	 *
	 * @param string $code Result code.
	 */
	private function back( string $code ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => 'cawp',
					'tab'            => 'status',
					self::RESULT_ARG => $code,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}
}
