<?php
/**
 * Circuit breaker toward the engine, on plain values.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * Stops forwarding while the engine keeps failing, so a down or refusing engine never ties up PHP workers.
 *
 * - Closed: every post is forwarded. A failure counts; failures more than WINDOW seconds apart start a new count,
 *   and a success clears it. THRESHOLD failures in a row open the circuit.
 * - Open: nothing is forwarded for BASE_OPEN seconds, doubling with every open in a row up to MAX_OPEN.
 * - Half open: once the open time passed, one post is let through as a probe; other posts are held for
 *   PROBE_HOLD seconds. The probe's success closes the circuit, its failure opens it again for longer.
 *
 * The state is a small array the caller stores; a state that is not of the expected shape counts as closed.
 */
final class Breaker {

	/** Failures in a row that open the circuit. */
	public const THRESHOLD = 5;

	/** Failures further apart than this many seconds start a new count. */
	public const WINDOW = 60;

	/** Seconds the circuit stays open the first time. */
	public const BASE_OPEN = 60;

	/** Longest open time in seconds. */
	public const MAX_OPEN = 900;

	/** Seconds other posts are held while a probe is under way. */
	public const PROBE_HOLD = 10;

	/**
	 * Whether a post may be forwarded now, and the state to store (a probe marks itself).
	 *
	 * @param mixed $state Stored state.
	 * @param float $now   Current time in seconds.
	 * @return array{0: bool, 1: array{f: int, last: float, until: float, opens: int, probe: float}}
	 */
	public function allow( mixed $state, float $now ): array {
		$s = self::clean( $state );
		if ( 0 === $s['opens'] ) {
			return array( true, $s );
		}
		if ( $now < $s['until'] ) {
			return array( false, $s );
		}
		if ( $s['probe'] > 0.0 && $now - $s['probe'] < self::PROBE_HOLD ) {
			return array( false, $s );
		}
		$s['probe'] = $now;
		return array( true, $s );
	}

	/**
	 * State after a successful forward: closed.
	 *
	 * @return array{f: int, last: float, until: float, opens: int, probe: float}
	 */
	public function success(): array {
		return self::clean( null );
	}

	/**
	 * State after a failed forward.
	 *
	 * @param mixed $state Stored state.
	 * @param float $now   Current time in seconds.
	 * @return array{f: int, last: float, until: float, opens: int, probe: float}
	 */
	public function failure( mixed $state, float $now ): array {
		$s = self::clean( $state );
		if ( $s['opens'] > 0 ) {
			// A failed probe, or a post that was under way when the circuit opened: open again, longer.
			if ( $now >= $s['until'] ) {
				$s['opens'] = min( $s['opens'] + 1, 16 );
				$s['until'] = $now + self::open_time( $s['opens'] );
			}
			$s['probe'] = 0.0;
			$s['last']  = $now;
			return $s;
		}
		$s['f']    = $now - $s['last'] > self::WINDOW ? 1 : $s['f'] + 1;
		$s['last'] = $now;
		if ( $s['f'] >= self::THRESHOLD ) {
			$s['opens'] = 1;
			$s['until'] = $now + self::open_time( 1 );
			$s['probe'] = 0.0;
		}
		return $s;
	}

	/**
	 * Whether the circuit is open (or half open) in a state.
	 *
	 * @param mixed $state Stored state.
	 * @return bool
	 */
	public function is_open( mixed $state ): bool {
		return self::clean( $state )['opens'] > 0;
	}

	/**
	 * Open time for the n-th open in a row.
	 *
	 * @param int $opens Opens in a row, from 1.
	 * @return int Seconds.
	 */
	public static function open_time( int $opens ): int {
		return (int) min( self::MAX_OPEN, self::BASE_OPEN * ( 2 ** max( 0, min( $opens, 16 ) - 1 ) ) );
	}

	/**
	 * A state of the expected shape.
	 *
	 * @param mixed $state Stored state.
	 * @return array{f: int, last: float, until: float, opens: int, probe: float}
	 */
	private static function clean( mixed $state ): array {
		$s = is_array( $state ) ? $state : array();
		return array(
			'f'     => is_int( $s['f'] ?? null ) ? max( 0, $s['f'] ) : 0,
			'last'  => is_numeric( $s['last'] ?? null ) ? (float) $s['last'] : 0.0,
			'until' => is_numeric( $s['until'] ?? null ) ? (float) $s['until'] : 0.0,
			'opens' => is_int( $s['opens'] ?? null ) ? max( 0, min( $s['opens'], 16 ) ) : 0,
			'probe' => is_numeric( $s['probe'] ?? null ) ? (float) $s['probe'] : 0.0,
		);
	}
}
