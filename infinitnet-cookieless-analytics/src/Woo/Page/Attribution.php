<?php
/**
 * What the page told the server about the visit: the session id, or that the visitor objected.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * One entry under the key `cawp_sid` of the visitor record (TransientStore, next to the WooCommerce session),
 * written only by the sync endpoint. The order module reads it when an order is placed, with current() in that
 * request, and copies it into its outbox rows; it never reaches order meta.
 *
 * Fields:
 *
 * - `sid`: the page session id (`^[a-z0-9]{20}$`), empty when the page reported an objection or never sent one.
 * - `sid_at`: when that id was reported. An id is an alias that expires after one day, see valid_sid().
 * - `off`: what the page reported: true (opt-out flag or an honored privacy signal, from `window.<ns>.off` or the
 *   opt-out `localStorage` key), false (counted), null (no sync call reported a state yet).
 * - `gpc`, `dnt`: whether the latest sync request carried `Sec-GPC: 1` or `DNT: 1`.
 * - `at`: time of the latest sync call.
 *
 * objected() applies the plan's rule: a reported flag is authoritative; without one `Sec-GPC: 1` counts as an
 * objection.
 */
final class Attribution {

	/** Key in the visitor record. */
	public const KEY = 'cawp_sid';

	/**
	 * Page session id or empty.
	 *
	 * @var string
	 */
	public readonly string $sid;

	/**
	 * Time the id was reported, 0 without one.
	 *
	 * @var int
	 */
	public readonly int $sid_at;

	/**
	 * Reported objection state; null while none was reported.
	 *
	 * @var bool|null
	 */
	public readonly ?bool $off;

	/**
	 * Whether the latest sync request carried `Sec-GPC: 1`.
	 *
	 * @var bool
	 */
	public readonly bool $gpc;

	/**
	 * Whether the latest sync request carried `DNT: 1`.
	 *
	 * @var bool
	 */
	public readonly bool $dnt;

	/**
	 * Time of the latest sync call, 0 before the first.
	 *
	 * @var int
	 */
	public readonly int $at;

	/**
	 * Constructor. An invalid session id is stored as empty.
	 *
	 * @param string    $sid    Page session id.
	 * @param int       $sid_at Time the id was reported.
	 * @param bool|null $off    Reported objection state.
	 * @param bool      $gpc    `Sec-GPC: 1` seen.
	 * @param bool      $dnt    `DNT: 1` seen.
	 * @param int       $at     Time of the latest sync call.
	 */
	public function __construct( string $sid = '', int $sid_at = 0, ?bool $off = null, bool $gpc = false, bool $dnt = false, int $at = 0 ) {
		$valid        = Limits::is_sid( $sid ) && true !== $off;
		$this->sid    = $valid ? $sid : '';
		$this->sid_at = $valid ? max( 0, $sid_at ) : 0;
		$this->off    = $off;
		$this->gpc    = $gpc;
		$this->dnt    = $dnt;
		$this->at     = max( 0, $at );
	}

	/**
	 * Reads the record from a stored value.
	 *
	 * @param mixed $raw Value of the session key.
	 * @return self An empty record for anything that is not a record.
	 */
	public static function from_array( mixed $raw ): self {
		if ( ! is_array( $raw ) ) {
			return new self();
		}
		$off = $raw['off'] ?? null;
		return new self(
			is_string( $raw['sid'] ?? null ) ? $raw['sid'] : '',
			is_int( $raw['sid_at'] ?? null ) ? $raw['sid_at'] : 0,
			is_bool( $off ) ? $off : null,
			true === ( $raw['gpc'] ?? false ),
			true === ( $raw['dnt'] ?? false ),
			is_int( $raw['at'] ?? null ) ? $raw['at'] : 0
		);
	}

	/**
	 * The record of the current visitor as stored right now: what the order module calls while an order is placed.
	 * It reads past this request's cache, because the sync call that reported the session id ran in another
	 * request. It only reads; nothing writes the WooCommerce session row.
	 *
	 * @return self An empty record without a WooCommerce session.
	 */
	public static function current(): self {
		$store = TransientStore::current();
		return null === $store ? new self() : self::from_array( $store->fresh( self::KEY ) );
	}

	/**
	 * Reads the record from a SessionStore.
	 *
	 * @param mixed $session Store.
	 * @return self
	 */
	public static function from_session( mixed $session ): self {
		if ( ! is_object( $session ) || ! method_exists( $session, 'get' ) ) {
			return new self();
		}
		return self::from_array( $session->get( self::KEY ) );
	}

	/**
	 * The stored form.
	 *
	 * @return array{sid: string, sid_at: int, off: bool|null, gpc: bool, dnt: bool, at: int}
	 */
	public function to_array(): array {
		return array(
			'sid'    => $this->sid,
			'sid_at' => $this->sid_at,
			'off'    => $this->off,
			'gpc'    => $this->gpc,
			'dnt'    => $this->dnt,
			'at'     => $this->at,
		);
	}

	/**
	 * The record after a sync call that carried a session id: counted, signals of that request.
	 *
	 * @param string $sid Page session id.
	 * @param bool   $gpc `Sec-GPC: 1`.
	 * @param bool   $dnt `DNT: 1`.
	 * @param int    $now Current time.
	 * @return self
	 */
	public function with_sid( string $sid, bool $gpc, bool $dnt, int $now ): self {
		return new self( $sid, $now, false, $gpc, $dnt, $now );
	}

	/**
	 * The record after a sync call that reported the objection flag: no session id is kept.
	 *
	 * @param bool $gpc `Sec-GPC: 1`.
	 * @param bool $dnt `DNT: 1`.
	 * @param int  $now Current time.
	 * @return self
	 */
	public function with_objection( bool $gpc, bool $dnt, int $now ): self {
		return new self( '', 0, true, $gpc, $dnt, $now );
	}

	/**
	 * The record after a sync call that reported neither (the page script was not ready): the signals are updated,
	 * a reported state and session id stay.
	 *
	 * @param bool $gpc `Sec-GPC: 1`.
	 * @param bool $dnt `DNT: 1`.
	 * @param int  $now Current time.
	 * @return self
	 */
	public function with_signals( bool $gpc, bool $dnt, int $now ): self {
		return new self( $this->sid, $this->sid_at, $this->off, $gpc, $dnt, $now );
	}

	/**
	 * The session id when it can still be attached: reported at most one day ago (`Limits::SESSION_ID_TTL`), not in
	 * the future, and the visitor did not object.
	 *
	 * @param int $now Current time.
	 * @return string Empty when there is none.
	 */
	public function valid_sid( int $now ): string {
		if ( '' === $this->sid || $this->objected() || $this->sid_at > $now + 60 || $now - $this->sid_at >= Limits::SESSION_ID_TTL ) {
			return '';
		}
		return $this->sid;
	}

	/**
	 * Whether the visitor objected: the reported flag when there is one, otherwise `Sec-GPC: 1`.
	 *
	 * @return bool
	 */
	public function objected(): bool {
		return null === $this->off ? $this->gpc : $this->off;
	}
}
