<?php
/**
 * Figures of the order queue for the status panel.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * A snapshot of the outbox: rows per state, the oldest waiting row, the last error and the pause state. The order
 * module fills it; the status panel and the admin notices read it.
 */
final class QueueStats {

	public const STATES = array( 'held', 'due', 'sent', 'failed', 'skipped' );

	/**
	 * Rows per state, every state of STATES present.
	 *
	 * @var array<string, int>
	 */
	public readonly array $counts;

	/**
	 * Creation time of the oldest due row, null when none is due. Held rows are left out on purpose: every placed
	 * order gets a held `sale` row that carries its session id until the order counts, so an unpaid pending order
	 * would otherwise raise the "queue stale" warning.
	 *
	 * @var int|null
	 */
	public readonly ?int $oldest_waiting;

	/**
	 * Code of the last error (an HTTP status, a transport error or a rejection reason), empty when none.
	 *
	 * @var string
	 */
	public readonly string $last_error;

	/**
	 * Time of the last error, null when none.
	 *
	 * @var int|null
	 */
	public readonly ?int $last_error_at;

	/**
	 * Whether the queue is paused because of a configuration problem.
	 *
	 * @var bool
	 */
	public readonly bool $paused;

	/**
	 * Reported purchases without a session id, for the share of unattributed orders.
	 *
	 * @var int
	 */
	public readonly int $unattributed;

	/**
	 * Reported purchases in the same period.
	 *
	 * @var int
	 */
	public readonly int $reported;

	/**
	 * Orders left out because the engine does not list their currency (skipped rows still kept, at most 30 days).
	 *
	 * @var int
	 */
	public readonly int $unlisted_currency;

	/**
	 * Constructor.
	 *
	 * @param array<string, int> $counts         Rows per state; missing states count 0, unknown ones are ignored.
	 * @param int|null           $oldest_waiting Creation time of the oldest due row.
	 * @param string             $last_error     Last error code.
	 * @param int|null           $last_error_at  Time of the last error.
	 * @param bool               $paused         Pause state.
	 * @param int                $unattributed   Purchases reported without a session id.
	 * @param int                $reported       Purchases reported.
	 * @param int                $unlisted       Orders skipped for a currency the engine does not list.
	 */
	public function __construct( array $counts = array(), ?int $oldest_waiting = null, string $last_error = '', ?int $last_error_at = null, bool $paused = false, int $unattributed = 0, int $reported = 0, int $unlisted = 0 ) {
		$clean = array();
		foreach ( self::STATES as $state ) {
			$clean[ $state ] = max( 0, (int) ( $counts[ $state ] ?? 0 ) );
		}
		$this->counts            = $clean;
		$this->oldest_waiting    = $oldest_waiting;
		$this->last_error        = $last_error;
		$this->last_error_at     = $last_error_at;
		$this->paused            = $paused;
		$this->unattributed      = max( 0, $unattributed );
		$this->reported          = max( 0, $reported );
		$this->unlisted_currency = max( 0, $unlisted );
	}

	/**
	 * Rows that still wait to be sent.
	 *
	 * @return int
	 */
	public function waiting(): int {
		return $this->counts['held'] + $this->counts['due'];
	}

	/**
	 * Age of the oldest waiting row.
	 *
	 * @param int $now Current time.
	 * @return int|null Seconds, null when nothing waits.
	 */
	public function oldest_age( int $now ): ?int {
		return null === $this->oldest_waiting ? null : max( 0, $now - $this->oldest_waiting );
	}

	/**
	 * Share of reported purchases without a session id.
	 *
	 * @return float|null Between 0 and 1, null when nothing was reported.
	 */
	public function unattributed_share(): ?float {
		return 0 === $this->reported ? null : min( 1.0, $this->unattributed / $this->reported );
	}
}
