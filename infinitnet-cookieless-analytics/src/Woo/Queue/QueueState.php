<?php
/**
 * State of the queue as a whole.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

use Infinitnet\CookielessAnalyticsWP\Support\OptionStore;

/**
 * One option, `cawp_queue` (not autoloaded), holds what belongs to the queue and not to a row: the pause after a
 * configuration problem with the time of its next automatic key check (one hour after the pause, then doubling up
 * to one day; a pause less than an hour after the automatic key check resumed the queue continues that doubling, so
 * an engine rule that passes the check and refuses order payloads is not asked twice an hour), the wait after a 429, the last error (a code, never a message from the engine body or a
 * secret), the result of the last "Send test", and daily counts of reported purchases with and without a session
 * for the share of unattributed orders (last 30 days).
 */
final class QueueState {

	public const OPTION = 'cawp_queue';

	/** Days the purchase counts are kept. */
	public const COUNT_DAYS = 30;

	/** Seconds from a pause to its first automatic key check. */
	public const PROBE_FIRST = 3600;

	/** Longest time between two automatic key checks of a paused queue. */
	public const PROBE_MAX = 86400;

	/** Seconds after a resume by the automatic key check in which a new pause continues the backoff. */
	public const PROBE_RESUME_WINDOW = 3600;

	/**
	 * Option storage.
	 *
	 * @var OptionStore
	 */
	private OptionStore $store;

	/**
	 * Constructor.
	 *
	 * @param OptionStore $store Option storage.
	 */
	public function __construct( OptionStore $store ) {
		$this->store = $store;
	}

	/**
	 * Whether the queue is paused because of a configuration problem.
	 *
	 * @return bool
	 */
	public function paused(): bool {
		return true === ( $this->read()['paused'] ?? false );
	}

	/**
	 * Pauses the queue and records why.
	 *
	 * @param string $code Error code.
	 * @param int    $now  Current time.
	 */
	public function pause( string $code, int $now ): void {
		$state   = $this->read();
		$resumed = (int) ( $state['probe_resumed_at'] ?? 0 );
		$probes  = 0;
		if ( $resumed > 0 && $now >= $resumed && $now - $resumed < self::PROBE_RESUME_WINDOW ) {
			$probes = self::next_probes( $state );
		}
		unset( $state['probe_resumed_at'] );
		$state['paused']   = true;
		$state['probes']   = $probes;
		$state['probe_at'] = $now + self::probe_delay( $probes );
		$this->write( self::with_error( $state, $code, $now ) );
	}

	/**
	 * Ends a pause and the backoff of the automatic key check ("Send test", "Test connection").
	 */
	public function resume(): void {
		$state           = $this->read();
		$state['paused'] = false;
		unset( $state['probe_at'], $state['probes'], $state['probe_resumed_at'] );
		$this->write( $state );
	}

	/**
	 * Ends a pause after a passing automatic key check. The number of checks and the time are kept, so a pause in
	 * the next hour continues the backoff instead of starting at one hour again.
	 *
	 * @param int $now Current time.
	 */
	public function resume_after_probe( int $now ): void {
		$state                     = $this->read();
		$state['paused']           = false;
		$state['probe_resumed_at'] = $now;
		unset( $state['probe_at'] );
		$this->write( $state );
	}

	/**
	 * Time of the next automatic key check of a paused queue; 0 means at once.
	 *
	 * @return int
	 */
	public function probe_at(): int {
		return (int) ( $this->read()['probe_at'] ?? 0 );
	}

	/**
	 * Records a failed automatic key check: the next one comes twice as late, at most a day later.
	 *
	 * @param int $now Current time.
	 */
	public function probe_failed( int $now ): void {
		$state             = $this->read();
		$probes            = self::next_probes( $state );
		$state['probes']   = $probes;
		$state['probe_at'] = $now + self::probe_delay( $probes );
		$this->write( $state );
	}

	/**
	 * The count of failed key checks plus one, capped so the doubling cannot overflow.
	 *
	 * @param array<string, mixed> $state State.
	 * @return int
	 */
	private static function next_probes( array $state ): int {
		return min( 16, max( 0, (int) ( $state['probes'] ?? 0 ) ) + 1 );
	}

	/**
	 * Seconds to the next automatic key check: one hour, doubling with each count, at most a day.
	 *
	 * @param int $probes Count.
	 * @return int
	 */
	private static function probe_delay( int $probes ): int {
		return min( self::PROBE_MAX, self::PROBE_FIRST * ( 2 ** $probes ) );
	}

	/**
	 * Time before which no call is made (after a 429), 0 when none.
	 *
	 * @return int
	 */
	public function wait_until(): int {
		return (int) ( $this->read()['wait'] ?? 0 );
	}

	/**
	 * Records a wait after a 429.
	 *
	 * @param int $until Time.
	 * @param int $now   Current time.
	 */
	public function wait( int $until, int $now ): void {
		$state         = $this->read();
		$state['wait'] = $until;
		$this->write( self::with_error( $state, '429', $now ) );
	}

	/**
	 * Records an error.
	 *
	 * @param string $code Error code.
	 * @param int    $now  Current time.
	 */
	public function error( string $code, int $now ): void {
		$this->write( self::with_error( $this->read(), $code, $now ) );
	}

	/**
	 * Last error code and time.
	 *
	 * @return array{code: string, at: int|null}
	 */
	public function last_error(): array {
		$state = $this->read();
		$code  = is_string( $state['error'] ?? null ) ? $state['error'] : '';
		return array(
			'code' => $code,
			'at'   => '' === $code ? null : (int) ( $state['error_at'] ?? 0 ),
		);
	}

	/**
	 * Records the result of a "Send test".
	 *
	 * @param string $code `ok` or an error code.
	 * @param int    $now  Current time.
	 */
	public function record_test( string $code, int $now ): void {
		$state         = $this->read();
		$state['test'] = array(
			'code' => self::code( $code ),
			'at'   => $now,
		);
		$this->write( $state );
	}

	/**
	 * Result of the last "Send test".
	 *
	 * @return array{code: string, at: int}|null
	 */
	public function last_test(): ?array {
		$test = $this->read()['test'] ?? null;
		if ( ! is_array( $test ) || ! is_string( $test['code'] ?? null ) ) {
			return null;
		}
		return array(
			'code' => $test['code'],
			'at'   => (int) ( $test['at'] ?? 0 ),
		);
	}

	/**
	 * Counts one reported purchase.
	 *
	 * @param bool $with_session Whether it was sent with a session id.
	 * @param int  $now          Current time.
	 */
	public function count_purchase( bool $with_session, int $now ): void {
		$state  = $this->read();
		$day    = intdiv( $now, 86400 );
		$counts = array();
		foreach ( (array) ( $state['counts'] ?? array() ) as $key => $pair ) {
			if ( is_int( $key ) && $key > $day - self::COUNT_DAYS && is_array( $pair ) ) {
				$counts[ $key ] = array( (int) ( $pair[0] ?? 0 ), (int) ( $pair[1] ?? 0 ) );
			}
		}
		$pair            = $counts[ $day ] ?? array( 0, 0 );
		$counts[ $day ]  = array( $pair[0] + 1, $pair[1] + ( $with_session ? 0 : 1 ) );
		$state['counts'] = $counts;
		$this->write( $state );
	}

	/**
	 * Reported purchases and those without a session in the last 30 days.
	 *
	 * @param int $now Current time.
	 * @return array{reported: int, unattributed: int}
	 */
	public function purchase_counts( int $now ): array {
		$day = intdiv( $now, 86400 );
		$out = array(
			'reported'     => 0,
			'unattributed' => 0,
		);
		foreach ( (array) ( $this->read()['counts'] ?? array() ) as $key => $pair ) {
			if ( is_int( $key ) && $key > $day - self::COUNT_DAYS && is_array( $pair ) ) {
				$out['reported']     += max( 0, (int) ( $pair[0] ?? 0 ) );
				$out['unattributed'] += max( 0, (int) ( $pair[1] ?? 0 ) );
			}
		}
		return $out;
	}

	/**
	 * Stored state.
	 *
	 * @return array<string, mixed>
	 */
	private function read(): array {
		$state = $this->store->get( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Stores the state.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function write( array $state ): void {
		$this->store->set( self::OPTION, $state, false );
	}

	/**
	 * Adds an error to a state.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $code  Code.
	 * @param int                  $now   Time.
	 * @return array<string, mixed>
	 */
	private static function with_error( array $state, string $code, int $now ): array {
		$state['error']    = self::code( $code );
		$state['error_at'] = $now;
		return $state;
	}

	/**
	 * A safe error code: lowercase letters, digits and underscores, at most 40 characters.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	private static function code( string $code ): string {
		return 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $code ) ? $code : 'error';
	}
}
