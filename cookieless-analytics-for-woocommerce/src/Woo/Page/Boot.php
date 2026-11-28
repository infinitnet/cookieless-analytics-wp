<?php
/**
 * Store events sent by the page.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Frontend\Boot as FrontendBoot;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module;

use const Infinitnet\CookielessAnalyticsWP\PLUGIN_FILE;

/**
 * Plan 4.5, loaded by `Woo\Module` when WooCommerce is active. Every event is prepared on the server and sent by
 * the page through the footer queue of `Frontend\Boot`:
 *
 * - Page events (`view_item`, `view_item_list`, `view_cart`, `begin_checkout`) come from the query at
 *   `template_redirect` and are pushed at `wp_footer` priority 10, before the footer block prints at 15. The page
 *   skips them on reload and on back or forward navigation. Product and list events hold no visitor data, so
 *   those pages stay cacheable.
 * - Cart events come from a cart difference (CartEvents): the snapshot is taken at
 *   `woocommerce_cart_loaded_from_session` and compared before the page renders, in the footer and at `shutdown`
 *   (priority 10, after WooCommerce set its cart cookies at 0 and before it saves the session at 20).
 *
 * Delivery of cart events:
 *
 * - On the page itself, when the response could still be marked private: then `template_redirect` sent the
 *   no-cache headers and defined `DONOTCACHEPAGE`, because the page carries this visitor's events. A page whose
 *   headers were already sent keeps them for later, and so does a page a script fetched (the classic cart
 *   script fetches the cart page for "Update cart", remove and undo and keeps only the cart form, so its footer
 *   never runs): its `updated_wc_div` signal makes the inline code call the sync endpoint.
 * - Otherwise into the session queue at `shutdown`, picked up by the next page render or by the sync endpoint,
 *   which the inline code calls after a cart change on the page.
 *
 * The session queue and the session id live in the visitor record (TransientStore) next to the WooCommerce
 * session, never in the session row: WooCommerce 11.3 refuses a Store API checkout when another request saved
 * that row meanwhile. The record is stored at `shutdown` when this request changed it.
 *
 * Nothing per visitor is printed into a response that was not marked private, so a page cache never stores
 * another shopper's events. The inline code itself holds only per page values.
 *
 * Gates: the plugin is configured, the viewer's role is counted, and for cart events the setting "Cart events"
 * and a visitor's front end, AJAX or Store API request. Pages that get no footer queue get no store events either.
 */
final class Boot implements Module {

	/**
	 * Shared services.
	 *
	 * @var Plugin|null
	 */
	private ?Plugin $plugin = null;

	/**
	 * The shop.
	 *
	 * @var Shop|null
	 */
	private ?Shop $shop = null;

	/**
	 * Cart difference of this request.
	 *
	 * @var CartEvents
	 */
	private CartEvents $cart;

	/**
	 * Names and properties.
	 *
	 * @var PageEvents|null
	 */
	private ?PageEvents $events = null;

	/**
	 * The inline code.
	 *
	 * @var FrontCode|null
	 */
	private ?FrontCode $code = null;

	/**
	 * Returns whether this page gets the footer queue.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $delivers;

	/**
	 * Adds inline code to the footer block.
	 *
	 * @var \Closure(string, string): bool
	 */
	private \Closure $add_code;

	/**
	 * Session queue of the current session.
	 *
	 * @var SessionQueue|null
	 */
	private ?SessionQueue $queue = null;

	/**
	 * Session the queue belongs to.
	 *
	 * @var SessionStore|null
	 */
	private ?SessionStore $queue_session = null;

	/**
	 * Whether visits of the current viewer are counted; decided once.
	 *
	 * @var bool|null
	 */
	private ?bool $counted = null;

	/**
	 * What the page shows; set by before_page().
	 *
	 * @var PageContext|null
	 */
	private ?PageContext $page = null;

	/**
	 * Whether before_page() ran.
	 *
	 * @var bool
	 */
	private bool $page_checked = false;

	/**
	 * Whether footer() ran.
	 *
	 * @var bool
	 */
	private bool $footer_done = false;

	/**
	 * Whether this response was marked private (no-cache headers sent), so it may carry visitor data.
	 *
	 * @var bool
	 */
	private bool $private = false;

	/**
	 * Whether the browser runs this response as a page; false for a page a script fetched. Set by before_page().
	 *
	 * @var bool
	 */
	private bool $document = true;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->cart     = new CartEvents();
		$this->delivers = static fn(): bool => false;
		$this->add_code = static fn(): bool => false;
	}

	/**
	 * Registers the hooks.
	 *
	 * @param Plugin $plugin Shared services.
	 */
	public function register( Plugin $plugin ): void {
		foreach ( $this->hooks( $plugin ) as $hook ) {
			add_action( $hook[0], $hook[1], $hook[2], $hook[3] );
		}
	}

	/**
	 * Builds the parts and lists the hooks they need, without registering them.
	 *
	 * @param Plugin        $plugin   Shared services.
	 * @param Shop|null     $shop     Shop to use instead of WooCommerce, for tests.
	 * @param \Closure|null $delivers Whether the page gets the footer queue; defaults to the front end module.
	 * @param \Closure|null $add_code Adds code to the footer block; defaults to the front end module.
	 * @param string|null   $js_file  Path of shop.js, for tests.
	 * @return list<array{0: string, 1: callable, 2: int, 3: int}> Action, callback, priority, accepted arguments.
	 */
	public function hooks( Plugin $plugin, ?Shop $shop = null, ?\Closure $delivers = null, ?\Closure $add_code = null, ?string $js_file = null ): array {
		$this->plugin   = $plugin;
		$this->shop     = $shop ?? new WcShop();
		$this->events   = new PageEvents( new ProductData( $this->shop ) );
		$this->code     = new FrontCode( $js_file ?? dirname( PLUGIN_FILE ) . '/assets/front/shop.js' );
		$this->delivers = $delivers ?? static function () use ( $plugin ): bool {
			$front = $plugin->module( FrontendBoot::class );
			return $front instanceof FrontendBoot && $front->script_tag()->prints_queue();
		};
		$this->add_code = $add_code ?? static function ( string $id, string $js ) use ( $plugin ): bool {
			$front = $plugin->module( FrontendBoot::class );
			return $front instanceof FrontendBoot && $front->footer_queue()->add_code( $id, $js );
		};

		return array(
			array( 'woocommerce_cart_loaded_from_session', array( $this, 'cart_loaded' ), 100, 1 ),
			array( 'woocommerce_cart_emptied', array( $this, 'cart_emptied' ), 10, 0 ),
			array( 'template_redirect', array( $this, 'before_page' ), 20, 0 ),
			array( 'wp_footer', array( $this, 'footer' ), 10, 0 ),
			array( 'shutdown', array( $this, 'shutdown' ), 10, 0 ),
			array( 'wc_ajax_' . SyncEndpoint::ACTION, array( $this, 'sync' ), 10, 0 ),
		);
	}

	/**
	 * Hook callback of `woocommerce_cart_loaded_from_session`.
	 *
	 * @param mixed $cart The cart (`WC_Cart`).
	 */
	public function cart_loaded( mixed $cart = null ): void {
		$this->cart->loaded( CartSnapshot::from_cart( $cart ) );
	}

	/**
	 * Hook callback of `woocommerce_cart_emptied`.
	 */
	public function cart_emptied(): void {
		$this->cart->emptied();
	}

	/**
	 * Hook callback of `template_redirect`: finds the page event and the changes so far, and marks the response
	 * private when it will carry visitor data.
	 */
	public function before_page(): void {
		if ( $this->page_checked || null === $this->shop ) {
			return;
		}
		$this->page_checked = true;
		if ( ! $this->counted() || true !== ( $this->delivers )() ) {
			return;
		}
		$this->derive();
		$this->page     = $this->shop->page();
		$this->document = $this->shop->renders_document();
		$private        = $this->page->is_private() || ( $this->document && ( array() !== $this->cart->pending() || $this->waiting() ) );
		if ( $private ) {
			$this->private = $this->shop->nocache();
		}
	}

	/**
	 * Hook callback of `wp_footer`, priority 10: pushes the cart events and the page event and adds the inline
	 * code to the footer block.
	 */
	public function footer(): void {
		if ( $this->footer_done || null === $this->shop || null === $this->plugin || null === $this->events || null === $this->code ) {
			return;
		}
		$this->footer_done = true;
		$this->before_page();
		if ( null === $this->page ) {
			return;
		}
		$settings = $this->plugin->options()->all();
		$queue    = $this->plugin->page_queue();

		if ( $this->private && $this->document ) {
			$this->deliver_cart_events( $settings );
		}
		if ( ! $this->page->is_private() || $this->private ) {
			$cart  = $this->page->is_private() ? $this->shop->cart() : null;
			$value = $this->page->is_private() ? $this->shop->cart_value() : 0.0;
			$event = $this->events->for_page( $this->page, $settings, $cart, $value );
			if ( null !== $event ) {
				$queue->push( $event[0], $event[1], true );
			}
		}

		$js = $this->code->code( $this->plugin->names(), $this->shop->sync_url(), $this->page->is_private(), true === $settings['send_cart'] );
		if ( '' !== $js ) {
			( $this->add_code )( FrontCode::ID, $js );
		}
	}

	/**
	 * Hook callback of `shutdown`, priority 10: changes not delivered on a page go into the session queue, and the
	 * visitor record is stored when this request changed it.
	 */
	public function shutdown(): void {
		if ( null === $this->shop || null === $this->plugin || null === $this->events ) {
			return;
		}
		$this->queue_changes();
		if ( null !== $this->queue_session ) {
			$this->queue_session->commit();
		}
	}

	/**
	 * Puts the changes not delivered on a page into the session queue.
	 */
	private function queue_changes(): void {
		if ( null === $this->shop || null === $this->plugin || null === $this->events || ! $this->collects() ) {
			return;
		}
		$this->derive();
		$changes = $this->cart->take();
		if ( array() === $changes ) {
			return;
		}
		$session = $this->shop->session();
		if ( null === $session || ! $session->exists() || true === Attribution::from_session( $session )->off ) {
			return;
		}
		$events = $this->events->for_changes( $changes, true === $this->plugin->options()->get( 'coupon_codes' ) );
		$this->queue( $session )->add( $events, $this->plugin->clock()->now() );
	}

	/**
	 * Hook callback of `wc_ajax_cawp_sync`.
	 */
	public function sync(): void {
		if ( null === $this->shop || null === $this->plugin ) {
			return;
		}
		$shop = $this->shop;
		SyncEndpoint::serve(
			static fn(): ?SessionStore => $shop->session(),
			fn( SessionStore $session ): SessionQueue => $this->queue( $session ),
			fn(): bool => $this->counted(),
			$this->plugin->clock()->now()
		);
	}

	/**
	 * Whether visits of the current viewer are counted: the plugin is configured and no role of the viewer is
	 * excluded.
	 *
	 * @return bool
	 */
	public function counted(): bool {
		if ( null === $this->counted ) {
			if ( null === $this->plugin || null === $this->shop || ! $this->plugin->options()->is_configured() ) {
				$this->counted = false;
			} else {
				$excluded      = $this->plugin->options()->get( 'excluded_roles' );
				$excluded      = is_array( $excluded ) ? $excluded : array();
				$this->counted = array() === array_intersect( $this->shop->roles(), $excluded );
			}
		}
		return $this->counted;
	}

	/**
	 * Whether cart changes are derived in this request: counted viewer, setting "Cart events" on, a visitor's
	 * front end, AJAX or Store API request.
	 *
	 * @return bool
	 */
	public function collects(): bool {
		return null !== $this->plugin && null !== $this->shop && $this->counted() && true === $this->plugin->options()->get( 'send_cart' ) && $this->shop->request_allowed();
	}

	/**
	 * The cart difference of this request.
	 *
	 * @return CartEvents
	 */
	public function cart_events(): CartEvents {
		return $this->cart;
	}

	/**
	 * Whether this response was marked private.
	 *
	 * @return bool
	 */
	public function is_private(): bool {
		return $this->private;
	}

	/**
	 * Compares the cart with the snapshot when cart changes are derived in this request.
	 */
	private function derive(): void {
		if ( null === $this->shop || ! $this->cart->has_snapshot() || $this->cart->was_emptied() || ! $this->collects() ) {
			return;
		}
		$current = $this->shop->cart();
		if ( null !== $current ) {
			$this->cart->derive( $current );
		}
	}

	/**
	 * Whether the session queue holds entries for this page.
	 *
	 * @return bool
	 */
	private function waiting(): bool {
		if ( null === $this->shop || null === $this->plugin || ! $this->collects() ) {
			return false;
		}
		$session = $this->shop->session();
		return null !== $session && $session->exists() && array() !== $this->queue( $session )->peek( $this->plugin->clock()->now() );
	}

	/**
	 * Pushes the waiting session entries, then this request's changes, into the page queue. What does not fit
	 * stays: entries in the session, changes for the session queue at `shutdown`.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private function deliver_cart_events( array $settings ): void {
		if ( null === $this->shop || null === $this->plugin || null === $this->events || ! $this->collects() ) {
			return;
		}
		$session = $this->shop->session();
		if ( null === $session || ! $session->exists() || true === Attribution::from_session( $session )->off ) {
			return;
		}
		$this->derive();
		$now   = $this->plugin->clock()->now();
		$queue = $this->plugin->page_queue();
		$store = $this->queue( $session );
		$done  = array();
		foreach ( $store->peek( $now ) as $entry ) {
			if ( ! $queue->push( $entry['n'], $entry['p'] ) ) {
				break;
			}
			$done[] = $entry['i'];
		}
		$store->remove( $done, $now );

		$changes = $this->cart->take();
		$left    = array();
		$codes   = true === ( $settings['coupon_codes'] ?? true );
		foreach ( $changes as $change ) {
			$event = $this->events->for_changes( array( $change ), $codes );
			if ( array() !== $left || ( array() !== $event && ! $queue->push( $event[0][0], $event[0][1] ) ) ) {
				$left[] = $change;
			}
		}
		foreach ( $left as $change ) {
			$this->cart->keep( $change );
		}
	}

	/**
	 * The session queue on a session, one per session and request.
	 *
	 * @param SessionStore $session The session.
	 * @return SessionQueue
	 */
	private function queue( SessionStore $session ): SessionQueue {
		if ( null === $this->queue || $this->queue_session !== $session ) {
			$this->queue         = new SessionQueue( $session );
			$this->queue_session = $session;
		}
		return $this->queue;
	}
}
