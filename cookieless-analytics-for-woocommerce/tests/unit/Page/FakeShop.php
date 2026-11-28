<?php
/**
 * Shop on plain values.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Woo\Page\CartSnapshot;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\PageContext;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\SessionStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\Shop;

final class FakeShop implements Shop {

	public ?SessionStore $session;

	public ?CartSnapshot $cart = null;

	public float $value = 0.0;

	public PageContext $page;

	public bool $request_allowed = true;

	/** @var bool What renders_document() returns: false for a page a script fetched (classic cart.js). */
	public bool $document = true;

	/** @var list<string> */
	public array $roles = array();

	/** @var bool What nocache() returns: whether headers could still be sent. */
	public bool $headers_open = true;

	public int $nocache_calls = 0;

	public string $sync_url = '/?wc-ajax=cawp_sync';

	/** @var array<int, FakeProduct> */
	public array $products = array();

	/** @var array<int, string> */
	public array $categories = array();

	public string $currency = 'EUR';

	/** @var array<string, string> */
	public array $coupon_types = array();

	public function __construct( ?SessionStore $session = null ) {
		$this->session = $session ?? new ArraySession();
		$this->page    = new PageContext();
	}

	public function add_product( FakeProduct $product, string $category = '' ): self {
		$this->products[ $product->id ] = $product;
		if ( '' !== $category ) {
			$this->categories[ $product->id ] = $category;
		}
		return $this;
	}

	public function session(): ?SessionStore {
		return $this->session;
	}

	public function cart(): ?CartSnapshot {
		return $this->cart;
	}

	public function cart_value(): float {
		return $this->value;
	}

	public function page(): PageContext {
		return $this->page;
	}

	public function renders_document(): bool {
		return $this->document;
	}

	public function request_allowed(): bool {
		return $this->request_allowed;
	}

	public function roles(): array {
		return $this->roles;
	}

	public function nocache(): bool {
		++$this->nocache_calls;
		return $this->headers_open;
	}

	public function sync_url(): string {
		return $this->sync_url;
	}

	public function product( int $id ): ?object {
		return $this->products[ $id ] ?? null;
	}

	public function price( object $product ): float {
		return $product instanceof FakeProduct ? $product->price : 0.0;
	}

	public function category( int $product_id ): string {
		return $this->categories[ $product_id ] ?? '';
	}

	public function currency(): string {
		return $this->currency;
	}

	public function coupon_type( string $code ): string {
		return $this->coupon_types[ $code ] ?? '';
	}
}
