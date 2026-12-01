<?php
/**
 * An order item, product, shipping line or refund double: every `get_x()` returns `data['x']`.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

final class FakeItem {

	/**
	 * @param array<string, mixed> $data Getter values.
	 */
	public function __construct( public array $data = array() ) {
	}

	public function get_product_id(): int {
		return (int) ( $this->data['product_id'] ?? 0 );
	}

	public function get_method_id(): string {
		return (string) ( $this->data['method_id'] ?? '' );
	}

	public function get_amount(): string {
		return (string) ( $this->data['amount'] ?? '0' );
	}

	public function get_sku(): string {
		return (string) ( $this->data['sku'] ?? '' );
	}

	public function __call( string $name, array $args ): mixed {
		if ( str_starts_with( $name, 'get_' ) ) {
			return $this->data[ substr( $name, 4 ) ] ?? null;
		}
		throw new \BadMethodCallException( $name );
	}
}
