<?php
/**
 * What the plugin reported for an order.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * The durable record of an order's report, stored as protected order meta `_cawp_reported` through the order CRUD
 * API (works with both order storages). It holds the event name and order reference used, so a refund or void
 * years later matches even if a filter renamed the event meanwhile; the value and currency reported; the time of
 * the first and the last report; the refund ids reported; whether the order was voided; whether the checkout
 * steps were sent. It never holds a session id.
 */
final class ReportedState {

	/** Order meta key; the leading underscore hides it from the custom fields box. */
	public const META_KEY = '_cawp_reported';

	/**
	 * Order meta key of the objection: `1` on an order whose shopper objected (opt-out flag, or a privacy signal the
	 * plugin honors), written when the order is placed. It outlives the outbox row, so a payment weeks later and the
	 * renewals of a subscription bought that way are decided from it. Protected like `META_KEY`.
	 */
	public const OBJECTED_KEY = '_cawp_objected';

	/** Every order meta key of the plugin: hidden from REST answers, removed on uninstall with the data setting. */
	public const META_KEYS = array( self::META_KEY, self::OBJECTED_KEY );

	/**
	 * Purchase event name used, empty while nothing was reported.
	 *
	 * @var string
	 */
	public string $name = '';

	/**
	 * Order reference used.
	 *
	 * @var string
	 */
	public string $ref = '';

	/**
	 * Value reported.
	 *
	 * @var float
	 */
	public float $val = 0.0;

	/**
	 * Currency reported.
	 *
	 * @var string
	 */
	public string $cur = '';

	/**
	 * Time of the first report, 0 while nothing was reported.
	 *
	 * @var int
	 */
	public int $at = 0;

	/**
	 * Time of the last report.
	 *
	 * @var int
	 */
	public int $last = 0;

	/**
	 * Refund ids reported.
	 *
	 * @var list<string>
	 */
	public array $refunds = array();

	/**
	 * Whether the order was voided after its report.
	 *
	 * @var bool
	 */
	public bool $voided = false;

	/**
	 * Whether the checkout step events were sent.
	 *
	 * @var bool
	 */
	public bool $placed = false;

	/**
	 * Reads a stored value; anything malformed counts as nothing reported.
	 *
	 * @param mixed $stored Meta value.
	 * @return self
	 */
	public static function from_meta( mixed $stored ): self {
		$state = new self();
		if ( ! is_array( $stored ) ) {
			return $state;
		}
		$state->placed = true === ( $stored['placed'] ?? false );
		if ( ! Limits::is_event_name( $stored['name'] ?? null ) || ! Limits::is_oid( $stored['ref'] ?? null ) || ! Limits::is_currency( $stored['cur'] ?? null ) || ! is_int( $stored['at'] ?? null ) || $stored['at'] <= 0 ) {
			return $state;
		}
		$state->name   = $stored['name'];
		$state->ref    = $stored['ref'];
		$state->cur    = $stored['cur'];
		$state->at     = $stored['at'];
		$state->val    = is_int( $stored['val'] ?? null ) || is_float( $stored['val'] ?? null ) ? (float) $stored['val'] : 0.0;
		$state->last   = is_int( $stored['last'] ?? null ) ? $stored['last'] : $state->at;
		$state->voided = true === ( $stored['voided'] ?? false );
		foreach ( (array) ( $stored['refunds'] ?? array() ) as $rid ) {
			if ( ( is_string( $rid ) || is_int( $rid ) ) && Limits::is_oid( (string) $rid ) ) {
				$state->refunds[] = (string) $rid;
			}
		}
		$state->refunds = array_values( array_unique( $state->refunds ) );
		return $state;
	}

	/**
	 * Value to store.
	 *
	 * @return array<string, mixed>
	 */
	public function to_meta(): array {
		return array(
			'name'    => $this->name,
			'ref'     => $this->ref,
			'val'     => $this->val,
			'cur'     => $this->cur,
			'at'      => $this->at,
			'last'    => $this->last,
			'refunds' => $this->refunds,
			'voided'  => $this->voided,
			'placed'  => $this->placed,
		);
	}

	/**
	 * Whether a purchase was reported.
	 *
	 * @return bool
	 */
	public function reported(): bool {
		return $this->at > 0 && '' !== $this->ref;
	}

	/**
	 * Whether a refund id was reported.
	 *
	 * @param string $rid Refund id.
	 * @return bool
	 */
	public function has_refund( string $rid ): bool {
		return in_array( $rid, $this->refunds, true );
	}

	/**
	 * Records an acknowledged purchase (first report, correction or report after a void).
	 *
	 * @param string $name Event name.
	 * @param string $ref  Order reference.
	 * @param float  $val  Value.
	 * @param string $cur  Currency.
	 * @param int    $now  Current time.
	 */
	public function record_sale( string $name, string $ref, float $val, string $cur, int $now ): void {
		if ( ! $this->reported() ) {
			$this->at = $now;
		}
		$this->name   = $name;
		$this->ref    = $ref;
		$this->val    = $val;
		$this->cur    = $cur;
		$this->last   = $now;
		$this->voided = false;
	}

	/**
	 * Records an acknowledged refund.
	 *
	 * @param string $rid Refund id.
	 * @param int    $now Current time.
	 */
	public function record_refund( string $rid, int $now ): void {
		if ( ! $this->has_refund( $rid ) ) {
			$this->refunds[] = $rid;
		}
		$this->last = $now;
	}

	/**
	 * Records an acknowledged void.
	 *
	 * @param int $now Current time.
	 */
	public function record_void( int $now ): void {
		$this->voided = true;
		$this->last   = $now;
	}

	/**
	 * Whether a reported value or currency differs from the order's, beyond a rounding difference.
	 *
	 * @param float  $val Order value.
	 * @param string $cur Order currency.
	 * @return bool
	 */
	public function differs( float $val, string $cur ): bool {
		return $cur !== $this->cur || abs( $val - $this->val ) >= 0.005;
	}
}
