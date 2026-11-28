<?php
/**
 * The values of an order the plugin reports, read once.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

/**
 * Plain values of a `WC_Order`, so the reconciler and the payload builder run without WooCommerce. `OrderReader`
 * fills it from a live order. It holds no name, email, address or payment detail of the customer: only what an
 * event may carry, plus the customer's roles for the order filter.
 */
final class OrderSnapshot {

	/**
	 * Order id.
	 *
	 * @var int
	 */
	public readonly int $id;

	/**
	 * Status without `wc-`.
	 *
	 * @var string
	 */
	public readonly string $status;

	/**
	 * Order source (`created_via`).
	 *
	 * @var string
	 */
	public readonly string $created_via;

	/**
	 * Roles of the customer; empty for a guest.
	 *
	 * @var list<string>
	 */
	public readonly array $roles;

	/**
	 * Order total: what the customer was charged, tax and shipping included.
	 *
	 * @var float
	 */
	public readonly float $total;

	/**
	 * Currency code of the order.
	 *
	 * @var string
	 */
	public readonly string $currency;

	/**
	 * Tax total.
	 *
	 * @var float
	 */
	public readonly float $tax;

	/**
	 * Shipping total without tax.
	 *
	 * @var float
	 */
	public readonly float $shipping;

	/**
	 * Discount total.
	 *
	 * @var float
	 */
	public readonly float $discount;

	/**
	 * Applied coupon codes.
	 *
	 * @var list<string>
	 */
	public readonly array $coupons;

	/**
	 * Payment gateway id.
	 *
	 * @var string
	 */
	public readonly string $payment;

	/**
	 * Shipping method ids, one per shipping line.
	 *
	 * @var list<string>
	 */
	public readonly array $ship_methods;

	/**
	 * Order lines: `id` (parent product id), `variant` (variation id or 0), `sku`, `name`, `qty`, `price` (unit price
	 * before discounts, tax included), `total` (line total after discounts, tax included), `cat` (first category).
	 *
	 * @var list<array{id: int, variant: int, sku: string, name: string, qty: int|float, price: float, total: float, cat: string}>
	 */
	public readonly array $lines;

	/**
	 * Refunds: `id`, `amount` (positive), `ts`.
	 *
	 * @var list<array{id: int, amount: float, ts: int}>
	 */
	public readonly array $refunds;

	/**
	 * Creation time.
	 *
	 * @var int
	 */
	public readonly int $created;

	/**
	 * Order type for the `type` property: checkout, renewal, subscription, switch, resubscribe, other.
	 *
	 * @var string
	 */
	public readonly string $type;

	/**
	 * Whether the order is being deleted.
	 *
	 * @var bool
	 */
	public readonly bool $deleted;

	/**
	 * Whether the order carries an objection (`ReportedState::OBJECTED_KEY`), its own or that of the subscription it
	 * renews and its parent order. False where none was recorded.
	 *
	 * @var bool
	 */
	public readonly bool $objected;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $data Values by property name; missing ones take empty defaults.
	 */
	public function __construct( array $data ) {
		$this->id           = (int) ( $data['id'] ?? 0 );
		$this->status       = self::bare( (string) ( $data['status'] ?? '' ) );
		$this->created_via  = (string) ( $data['created_via'] ?? '' );
		$this->roles        = array_values( array_map( 'strval', (array) ( $data['roles'] ?? array() ) ) );
		$this->total        = (float) ( $data['total'] ?? 0 );
		$this->currency     = strtoupper( (string) ( $data['currency'] ?? '' ) );
		$this->tax          = (float) ( $data['tax'] ?? 0 );
		$this->shipping     = (float) ( $data['shipping'] ?? 0 );
		$this->discount     = (float) ( $data['discount'] ?? 0 );
		$this->coupons      = array_values( array_map( 'strval', (array) ( $data['coupons'] ?? array() ) ) );
		$this->payment      = (string) ( $data['payment'] ?? '' );
		$this->ship_methods = array_values( array_map( 'strval', (array) ( $data['ship_methods'] ?? array() ) ) );
		$this->lines        = array_values( (array) ( $data['lines'] ?? array() ) );
		$this->refunds      = array_values( (array) ( $data['refunds'] ?? array() ) );
		$this->created      = (int) ( $data['created'] ?? 0 );
		$this->type         = (string) ( $data['type'] ?? 'checkout' );
		$this->deleted      = true === ( $data['deleted'] ?? false );
		$this->objected     = true === ( $data['objected'] ?? false );
	}

	/**
	 * A copy with some values changed.
	 *
	 * @param array<string, mixed> $changes Values by property name.
	 * @return self
	 */
	public function with( array $changes ): self {
		return new self( array_merge( get_object_vars( $this ), $changes ) );
	}

	/**
	 * Whether the order is gone or on its way out: trashed, or being deleted.
	 *
	 * @return bool
	 */
	public function removed(): bool {
		return $this->deleted || 'trash' === $this->status;
	}

	/**
	 * Whether a reported order must be voided: cancelled, failed, trashed or deleted.
	 *
	 * @return bool
	 */
	public function voids(): bool {
		return $this->removed() || in_array( $this->status, array( 'cancelled', 'failed' ), true );
	}

	/**
	 * A refund by id.
	 *
	 * @param int $id Refund id.
	 * @return array{id: int, amount: float, ts: int}|null
	 */
	public function refund( int $id ): ?array {
		foreach ( $this->refunds as $refund ) {
			if ( (int) $refund['id'] === $id ) {
				return $refund;
			}
		}
		return null;
	}

	/**
	 * Status without the `wc-` prefix, lowercase.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function bare( string $status ): string {
		$status = strtolower( trim( $status ) );
		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}
}
