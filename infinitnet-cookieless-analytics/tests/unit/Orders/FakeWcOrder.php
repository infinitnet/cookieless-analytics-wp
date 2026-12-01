<?php
/**
 * A WooCommerce order double with the CRUD getters the plugin calls.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Orders;

/**
 * Records every meta write, so tests can prove the plugin writes order meta through the CRUD API only.
 */
final class FakeWcOrder {

	/** @var array<string, mixed> */
	public array $meta = array();

	/** @var list<string> */
	public array $calls = array();

	/**
	 * @param array<string, mixed> $data Getter values by name without `get_`.
	 */
	public function __construct( public array $data = array() ) {
	}

	public function __call( string $name, array $args ): mixed {
		$this->calls[] = $name;
		if ( str_starts_with( $name, 'get_' ) ) {
			return $this->data[ substr( $name, 4 ) ] ?? null;
		}
		throw new \BadMethodCallException( $name );
	}

	public function get_id(): int {
		return (int) ( $this->data['id'] ?? 0 );
	}

	public function get_status(): string {
		return (string) ( $this->data['status'] ?? 'pending' );
	}

	public function get_items( string $type = 'line_item' ): array {
		return 'line_item' === $type ? (array) ( $this->data['items'] ?? array() ) : array();
	}

	public function get_refunds(): array {
		return (array) ( $this->data['refunds'] ?? array() );
	}

	public function get_meta( string $key, bool $single = true ): mixed {
		$this->calls[] = 'get_meta';
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( string $key, mixed $value ): void {
		$this->calls[]      = 'update_meta_data';
		$this->meta[ $key ] = $value;
	}

	public function save_meta_data(): void {
		$this->calls[] = 'save_meta_data';
	}

	/**
	 * Deletes a meta key, as `WC_Data::delete_meta_data()`.
	 *
	 * @param string $key Key.
	 */
	public function delete_meta_data( string $key ): void {
		$this->calls[] = 'delete_meta_data';
		unset( $this->meta[ $key ] );
	}

	/**
	 * A paid order with one simple and one variable line, a shipping line and one refund.
	 */
	public static function sample(): self {
		return new self(
			array(
				'id'               => 101,
				'status'           => 'processing',
				'created_via'      => 'checkout',
				'customer_id'      => 7,
				'total'            => '59.90',
				'currency'         => 'EUR',
				'total_tax'        => '9.56',
				'shipping_total'   => '4.90',
				'total_discount'   => '5.00',
				'coupon_codes'     => array( 'spring10' ),
				'payment_method'   => 'cod',
				'shipping_methods' => array( new FakeItem( array( 'method_id' => 'flat_rate' ) ) ),
				'date_created'     => new \DateTimeImmutable( '@' . ( OrderFixtures::NOW - 600 ) ),
				'items'            => array(
					new FakeItem(
						array(
							'product_id'   => 11,
							'variation_id' => 0,
							'name'         => 'Example mug',
							'quantity'     => 2,
							'subtotal'     => '20.00',
							'subtotal_tax' => '5.00',
							'total'        => '18.00',
							'total_tax'    => '4.50',
							'product'      => new FakeItem( array( 'sku' => 'SKU-11' ) ),
						)
					),
					new FakeItem(
						array(
							'product_id'   => 12,
							'variation_id' => 31,
							'name'         => 'Example shirt',
							'quantity'     => 1,
							'subtotal'     => '25.00',
							'subtotal_tax' => '5.00',
							'total'        => '25.00',
							'total_tax'    => '5.00',
							'product'      => null,
						)
					),
				),
				'refunds'          => array(
					new FakeItem(
						array(
							'id'           => 501,
							'amount'       => '10.00',
							'date_created' => new \DateTimeImmutable( '@' . ( OrderFixtures::NOW - 30 ) ),
						)
					),
				),
				// Personal data the reader must never pick up.
				'billing_email'    => 'shopper@example.com',
				'billing_phone'    => '+1 555 0100',
			)
		);
	}
}
