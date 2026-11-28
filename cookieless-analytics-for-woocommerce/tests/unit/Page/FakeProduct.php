<?php
/**
 * A product with the getters of `WC_Product` the page events read.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

final class FakeProduct {

	public function __construct(
		public int $id,
		public string $name = '',
		public string $sku = '',
		public string $type = 'simple',
		public int $parent = 0,
		public float $price = 0.0
	) {
	}

	public function get_id(): int {
		return $this->id;
	}

	public function get_parent_id(): int {
		return $this->parent;
	}

	public function get_sku(): string {
		return $this->sku;
	}

	public function get_name(): string {
		return $this->name;
	}

	public function get_type(): string {
		return $this->type;
	}

	public function is_type( string $type ): bool {
		return $this->type === $type;
	}
}
