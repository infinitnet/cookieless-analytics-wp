<?php
/**
 * The order reference sent as `oid`.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

/**
 * `<order id>.<10 hex characters of HMAC-SHA256(order id, per site secret)>`. WooCommerce order ids are guessable;
 * with "Accept revenue from browsers" on, anyone could post the next order id first and keep its row's session.
 * The suffix cannot be guessed from outside, it is stable for an order, and it differs between two sites that
 * share one engine site, so no prefix setting is needed.
 */
final class OrderRef {

	/** Hex characters of the HMAC kept. */
	public const SUFFIX = 10;

	/**
	 * Per site secret, 64 hex characters.
	 *
	 * @var string
	 */
	private string $secret;

	/**
	 * Constructor.
	 *
	 * @param string $secret Per site order reference secret.
	 * @throws \InvalidArgumentException When the secret is too short to protect anything.
	 */
	public function __construct( string $secret ) {
		if ( strlen( $secret ) < 32 ) {
			throw new \InvalidArgumentException( 'The order reference secret is missing.' );
		}
		$this->secret = $secret;
	}

	/**
	 * Reference of an order.
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	public function for_order( int $order_id ): string {
		return $order_id . '.' . substr( hash_hmac( 'sha256', (string) $order_id, $this->secret ), 0, self::SUFFIX );
	}

	/**
	 * Whether a reference belongs to an order under this secret.
	 *
	 * @param int    $order_id  Order id.
	 * @param string $reference Reference.
	 * @return bool
	 */
	public function matches( int $order_id, string $reference ): bool {
		return hash_equals( $this->for_order( $order_id ), $reference );
	}
}
