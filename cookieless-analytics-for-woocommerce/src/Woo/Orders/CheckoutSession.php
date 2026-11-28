<?php
/**
 * Session data captured when an order is placed.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\Attribution;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;

/**
 * Reads what the sync endpoint stored for the visitor (`Woo\Page\Attribution`, the visitor record next to the
 * WooCommerce session), plus the privacy signal headers of the request that placed the order, and turns it into
 * the session id, its time and the flags of the order's outbox rows. The session id is never written to order
 * meta: it lives in the outbox rows only and is removed when the purchase is acknowledged, and in any case after
 * 24 hours.
 *
 * One source of truth: the page module writes the record (`Woo\Page\SyncEndpoint`), this class only reads it.
 * Nothing here writes the WooCommerce session row, because the Store API checkout refuses an order (409) when
 * another request saved that row after the checkout request loaded it.
 *
 * Objection: the page's flag decides when it was reported (a stored session id means the page reported that the
 * visitor is counted). Without any report, `Sec-GPC: 1` on a sync call or on the placing request counts as an
 * objection, because the server cannot read the engine's privacy signal setting.
 */
final class CheckoutSession {

	/**
	 * Session id to send, null when none is valid or the shopper objected.
	 *
	 * @var string|null
	 */
	public readonly ?string $sid;

	/**
	 * Time the page reported the session id.
	 *
	 * @var int|null
	 */
	public readonly ?int $sid_at;

	/**
	 * `Row::FLAG_OBJECTED` and `Row::FLAG_SIGNAL`.
	 *
	 * @var int
	 */
	public readonly int $flags;

	/**
	 * Constructor.
	 *
	 * @param string|null $sid    Session id.
	 * @param int|null    $sid_at Time.
	 * @param int         $flags  Flags.
	 */
	public function __construct( ?string $sid, ?int $sid_at, int $flags ) {
		$this->sid    = $sid;
		$this->sid_at = $sid_at;
		$this->flags  = $flags;
	}

	/**
	 * Reads the captured state.
	 *
	 * @param Attribution          $page   What the page reported through the sync endpoint.
	 * @param array<string, mixed> $server Request headers of the placing request, in `$_SERVER` form.
	 * @param int                  $now    Current time.
	 * @return self
	 */
	public static function capture( Attribution $page, array $server, int $now ): self {
		$gpc = $page->gpc || '1' === trim( (string) ( $server['HTTP_SEC_GPC'] ?? '' ) );
		$dnt = $page->dnt || '1' === trim( (string) ( $server['HTTP_DNT'] ?? '' ) );

		$has_sid  = Limits::is_sid( $page->sid ) && $page->sid_at > 0;
		$reported = null !== $page->off || $has_sid;
		$objected = true === $page->off || ( ! $reported && $gpc );

		$flags = ( $objected ? Row::FLAG_OBJECTED : 0 ) | ( $gpc || $dnt ? Row::FLAG_SIGNAL : 0 );
		$fresh = $has_sid && $now - $page->sid_at < Limits::SESSION_ID_TTL && $page->sid_at <= $now + 60;
		if ( $objected || ! $fresh ) {
			return new self( null, null, $flags );
		}
		return new self( $page->sid, $page->sid_at, $flags );
	}

	/**
	 * The visitor record of the current request, read again from storage, or null when this request has no
	 * WooCommerce session object (no visitor session to read).
	 *
	 * @return Attribution|null
	 */
	public static function current(): ?Attribution {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$session = WC()->session ?? null;
		return is_object( $session ) ? Attribution::current() : null;
	}
}
