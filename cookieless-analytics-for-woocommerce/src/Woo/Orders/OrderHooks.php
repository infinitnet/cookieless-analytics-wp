<?php
/**
 * WooCommerce order hooks.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\OrderPolicy;
use Infinitnet\CookielessAnalyticsWP\Woo\OrderFilter;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\OutboxStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Scheduler;

/**
 * Connects the order lifecycle to the reconciler.
 *
 * - Placement (`woocommerce_checkout_order_created` for the classic checkout,
 *   `woocommerce_store_api_checkout_order_processed` for the Checkout block, and `woocommerce_new_order` as a
 *   fallback for orders other code creates in a visitor request, such as express buttons): the session id, its
 *   time and the objection and signal flags are copied from the visitor record (`Woo\Page\Attribution`, written
 *   by the sync endpoint next to the WooCommerce session) into the order's `sale` row (held until the order
 *   counts), and a `placed` row queues `add_shipping_info` and `add_payment_info` when a valid session id exists.
 *   An objection is also stored on the order (`ReportedState::OBJECTED_KEY`), where it outlives the row and reaches
 *   the renewals of a subscription bought with the order. Nothing is sent inside the shopper's request, and nothing
 *   writes the WooCommerce session row.
 * - The record is read once early in a checkout request (`woocommerce_checkout_process`,
 *   `woocommerce_store_api_checkout_update_customer_from_request`), before WooCommerce creates a customer
 *   account: signing the new customer in changes the session's customer id, which names the record.
 * - Every other change (`woocommerce_new_order`, `woocommerce_order_status_changed`, `woocommerce_order_refunded`,
 *   `woocommerce_update_order`, `woocommerce_trash_order`, `woocommerce_untrash_order`) marks the order; the marked
 *   orders are evaluated once at the end of the request (`shutdown`), however many hooks fired.
 * - `woocommerce_before_delete_order` evaluates at once, from the order object, because the order is gone at the
 *   end of the request.
 * - Legacy order storage: the orders list and the order edit screen are the WordPress posts screens, and their
 *   Trash, Restore and Delete Permanently actions call `wp_trash_post()`, `wp_untrash_post()` and `wp_delete_post()`
 *   directly, which fire none of the WooCommerce order hooks above. While the posts table is authoritative,
 *   `trashed_post` and `untrashed_post` therefore mark a `shop_order` post like the order hooks do, and
 *   `before_delete_post` evaluates it at once. A delete through the data store fires both the WooCommerce hook and
 *   the post hook; the order is evaluated once.
 */
final class OrderHooks {

	/** Post type of an order in the legacy posts storage. */
	public const ORDER_POST_TYPE = 'shop_order';

	/**
	 * Reconciler.
	 *
	 * @var Reconciler
	 */
	private Reconciler $reconciler;

	/**
	 * Orders.
	 *
	 * @var WcOrderStore
	 */
	private WcOrderStore $orders;

	/**
	 * Outbox.
	 *
	 * @var OutboxStore
	 */
	private OutboxStore $outbox;

	/**
	 * Order filter.
	 *
	 * @var OrderFilter
	 */
	private OrderFilter $filter;

	/**
	 * Scheduling.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Whether checkout step events are sent (setting "checkout steps").
	 *
	 * @var bool
	 */
	private bool $send_checkout;

	/**
	 * Whether the connection is set up.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $configured;

	/**
	 * Reads the visitor record of this request; returns null without a WooCommerce session.
	 *
	 * @var \Closure(): ?Attribution
	 */
	private \Closure $session;

	/**
	 * The visitor record read early in this checkout request, when remember() ran.
	 *
	 * @var Attribution|null
	 */
	private ?Attribution $remembered = null;

	/**
	 * Whether remember() read the record in this request.
	 *
	 * @var bool
	 */
	private bool $was_remembered = false;

	/**
	 * Whether this request is a visitor's front end, AJAX or Store API request.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $visitor_request;

	/**
	 * Request headers in `$_SERVER` form.
	 *
	 * @var array<string, mixed>
	 */
	private array $server;

	/**
	 * Orders marked for evaluation at the end of the request.
	 *
	 * @var array<int, true>
	 */
	private array $touched = array();

	/**
	 * Orders whose placement was captured in this request: true when a checkout hook captured it.
	 *
	 * @var array<int, bool>
	 */
	private array $captured = array();

	/**
	 * Whether the shutdown evaluation runs.
	 *
	 * @var bool
	 */
	private bool $flushing = false;

	/**
	 * Orders evaluated for deletion in this request.
	 *
	 * @var array<int, true>
	 */
	private array $deleting = array();

	/**
	 * Whether the legacy posts storage is authoritative for orders.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $legacy_storage;

	/**
	 * Post type of a post id.
	 *
	 * @var \Closure(int): string
	 */
	private \Closure $post_type;

	/**
	 * Constructor.
	 *
	 * @param Reconciler           $reconciler      Reconciler.
	 * @param WcOrderStore         $orders          Orders.
	 * @param OutboxStore          $outbox          Outbox.
	 * @param OrderFilter          $filter          Order filter.
	 * @param Scheduler            $scheduler       Scheduling.
	 * @param Clock                $clock           Time source.
	 * @param bool                 $send_checkout   Whether checkout step events are sent.
	 * @param \Closure             $configured      Whether the connection is set up.
	 * @param \Closure|null        $session         Visitor record reader, for tests.
	 * @param \Closure|null        $visitor_request Visitor request check, for tests.
	 * @param array<string, mixed> $server          Request headers, for tests; `$_SERVER` when empty.
	 * @param \Closure|null        $legacy_storage  Whether the posts storage is authoritative, for tests.
	 * @param \Closure|null        $post_type       Post type of a post id, for tests; `get_post_type()` when null.
	 */
	public function __construct( Reconciler $reconciler, WcOrderStore $orders, OutboxStore $outbox, OrderFilter $filter, Scheduler $scheduler, Clock $clock, bool $send_checkout, \Closure $configured, ?\Closure $session = null, ?\Closure $visitor_request = null, array $server = array(), ?\Closure $legacy_storage = null, ?\Closure $post_type = null ) {
		$this->reconciler      = $reconciler;
		$this->orders          = $orders;
		$this->outbox          = $outbox;
		$this->filter          = $filter;
		$this->scheduler       = $scheduler;
		$this->clock           = $clock;
		$this->send_checkout   = $send_checkout;
		$this->configured      = $configured;
		$this->session         = $session ?? static fn(): ?Attribution => CheckoutSession::current();
		$this->visitor_request = $visitor_request ?? static function (): bool {
			if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
				return false;
			}
			return ! ( function_exists( 'is_admin' ) && is_admin() ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
		};
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- only two header values are read, each compared with '1'.
		$this->server         = array() === $server ? $_SERVER : $server;
		$this->legacy_storage = $legacy_storage ?? static function (): bool {
			$util = 'Automattic\\WooCommerce\\Utilities\\OrderUtil';
			return ! ( class_exists( $util ) && $util::custom_orders_table_usage_is_enabled() );
		};
		$this->post_type      = $post_type ?? static function ( int $post_id ): string {
			return function_exists( 'get_post_type' ) ? (string) get_post_type( $post_id ) : '';
		};
	}

	/**
	 * Registers the hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_checkout_process', array( $this, 'remember' ), 1, 0 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'remember' ), 1, 0 );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'on_placed' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_placed' ), 20 );
		add_action( 'woocommerce_new_order', array( $this, 'on_new_order' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'touch' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( $this, 'touch' ), 20, 1 );
		add_action( 'woocommerce_update_order', array( $this, 'touch' ), 20, 1 );
		add_action( 'woocommerce_trash_order', array( $this, 'touch' ), 20, 1 );
		add_action( 'woocommerce_untrash_order', array( $this, 'touch' ), 20, 1 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'on_before_delete' ), 20, 2 );
		if ( ( $this->legacy_storage )() ) {
			add_action( 'trashed_post', array( $this, 'on_post_changed' ), 20, 1 );
			add_action( 'untrashed_post', array( $this, 'on_post_changed' ), 20, 1 );
			add_action( 'before_delete_post', array( $this, 'on_before_delete_post' ), 20, 1 );
		}
		add_action( 'shutdown', array( $this, 'flush' ), 5 );
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( RestMeta::class, 'hide' ), 99, 1 );
		add_filter( 'woocommerce_rest_prepare_shop_order', array( RestMeta::class, 'hide' ), 99, 1 );
	}

	/**
	 * A post was trashed or restored. Legacy storage only: marks it when it is an order. Hook callback of
	 * `trashed_post` and `untrashed_post`.
	 *
	 * @param mixed $post_id Post id.
	 */
	public function on_post_changed( mixed $post_id ): void {
		$id = (int) $post_id;
		if ( $id > 0 && self::ORDER_POST_TYPE === ( $this->post_type )( $id ) ) {
			$this->touch( $id );
		}
	}

	/**
	 * A post is about to be deleted. Legacy storage only: evaluates it at once when it is an order. Hook callback
	 * of `before_delete_post`.
	 *
	 * @param mixed $post_id Post id.
	 */
	public function on_before_delete_post( mixed $post_id ): void {
		$id = (int) $post_id;
		if ( $id > 0 && self::ORDER_POST_TYPE === ( $this->post_type )( $id ) ) {
			$this->on_before_delete( $id );
		}
	}

	/**
	 * Reads the visitor record before the checkout creates a customer account (which changes the session's customer
	 * id and so the record's name). Hook callback of `woocommerce_checkout_process` and
	 * `woocommerce_store_api_checkout_update_customer_from_request`.
	 */
	public function remember(): void {
		if ( ! $this->was_remembered ) {
			$this->remembered     = ( $this->session )();
			$this->was_remembered = true;
		}
	}

	/**
	 * An order was placed at checkout (classic or Checkout block).
	 *
	 * @param mixed $order `WC_Order`.
	 */
	public function on_placed( mixed $order ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}
		$this->capture( $order, true );
		$this->touch( (int) $order->get_id() );
	}

	/**
	 * An order was created. In a visitor request its placement is captured unless a checkout hook does it.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $order    `WC_Order`, when WooCommerce passes it.
	 */
	public function on_new_order( mixed $order_id, mixed $order = null ): void {
		$id = (int) $order_id;
		if ( is_object( $order ) && method_exists( $order, 'get_status' ) && 'checkout-draft' !== $order->get_status() && ( $this->visitor_request )() ) {
			$this->capture( $order, false );
		}
		$this->touch( $id );
	}

	/**
	 * An order is about to be deleted: evaluated now, while it still exists.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $order    `WC_Order`, when WooCommerce passes it.
	 */
	public function on_before_delete( mixed $order_id, mixed $order = null ): void {
		$id = (int) $order_id;
		if ( $id <= 0 || isset( $this->deleting[ $id ] ) ) {
			return;
		}
		if ( ! is_object( $order ) ) {
			$order = $this->orders->load( $id );
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}
		$this->deleting[ $id ] = true;
		unset( $this->touched[ $id ] );
		$this->reconciler->evaluate_snapshot( $this->orders->read( $order, true ), WcOrderStore::reported_of( $order ) );
	}

	/**
	 * Marks an order for evaluation at the end of the request.
	 *
	 * @param mixed $order_id Order id.
	 */
	public function touch( mixed $order_id ): void {
		$id = (int) $order_id;
		if ( $id > 0 && ! $this->flushing ) {
			$this->touched[ $id ] = true;
		}
	}

	/**
	 * Evaluates the marked orders. Hook callback of `shutdown`.
	 *
	 * @return int Orders evaluated.
	 */
	public function flush(): int {
		$ids            = array_keys( $this->touched );
		$this->touched  = array();
		$this->flushing = true;
		try {
			foreach ( $ids as $id ) {
				$this->reconciler->evaluate( $id );
			}
		} finally {
			$this->flushing = false;
		}
		return count( $ids );
	}

	/**
	 * Orders marked for evaluation.
	 *
	 * @return list<int>
	 */
	public function touched(): array {
		return array_keys( $this->touched );
	}

	/**
	 * Copies the visitor record into the order's rows.
	 *
	 * @param object $order    `WC_Order`.
	 * @param bool   $checkout Whether a checkout hook fired (the checkout steps are queued only then).
	 */
	private function capture( object $order, bool $checkout ): void {
		$id = (int) $order->get_id();
		// `woocommerce_new_order` fires before the checkout hook of the same request: a capture there must not keep the
		// checkout hook from queueing the checkout steps.
		if ( $id <= 0 || ( isset( $this->captured[ $id ] ) && ( $this->captured[ $id ] || ! $checkout ) ) || ! ( $this->configured )() ) {
			return;
		}
		$page = $this->was_remembered ? $this->remembered : ( $this->session )();
		if ( null === $page ) {
			return;
		}
		$this->captured[ $id ] = $checkout;
		$now                   = $this->clock->now();
		$session               = CheckoutSession::capture( $page, $this->server, $now );
		$snapshot              = $this->orders->read( $order );

		$sale = Reconciler::find( $this->outbox->for_order( $id ), Row::OP_SALE, '' );
		if ( null === $sale ) {
			$sale           = new Row( $id, Row::OP_SALE, '', Row::HELD, $now );
			$sale->event_ts = $snapshot->created > 0 ? $snapshot->created : $now;
			$sale->sid      = $session->sid;
			$sale->sid_at   = $session->sid_at;
			$sale->flags    = $session->flags;
			$this->outbox->insert( $sale );
			WcOrderStore::mark_objected( $order, $sale->has( Row::FLAG_OBJECTED ) );
		} elseif ( Row::HELD === $sale->state ) {
			// A later placement of the same order (a draft placed now) brings the newer session data.
			$sale->sid    = $session->sid ?? $sale->sid;
			$sale->sid_at = null === $session->sid ? $sale->sid_at : $session->sid_at;
			$sale->flags  = ( $sale->flags & ~( Row::FLAG_OBJECTED | Row::FLAG_SIGNAL ) ) | $session->flags;
			if ( $sale->has( Row::FLAG_OBJECTED ) ) {
				$sale->sid    = null;
				$sale->sid_at = null;
			}
			$this->outbox->update( $sale );
			WcOrderStore::mark_objected( $order, $sale->has( Row::FLAG_OBJECTED ) );
		}
		// The first queue write: the daily cleanup, and a run when the session id expires, so the id is deleted
		// after 24 hours even if the order never counts and the queue never runs.
		$this->scheduler->ensure_cleanup( $now );
		if ( null !== $sale->sid && null !== $sale->sid_at ) {
			$this->scheduler->flush_at( $sale->sid_at + Limits::SESSION_ID_TTL );
		}

		if ( ! $checkout || ! $this->send_checkout || null === $session->sid ) {
			return;
		}
		if ( OrderPolicy::SKIP_NONE !== $this->filter->rule_out( $snapshot, $sale->has( Row::FLAG_OBJECTED ) ) ) {
			return;
		}
		$placed           = new Row( $id, Row::OP_PLACED, '', Row::DUE, $now );
		$placed->event_ts = $sale->event_ts;
		$placed->sid      = $session->sid;
		$placed->sid_at   = $session->sid_at;
		$placed->flags    = $session->flags;
		if ( $this->outbox->insert( $placed ) ) {
			$this->scheduler->flush_at( $now );
		}
	}
}
