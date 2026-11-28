<?php
/**
 * Token bucket on plain values.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

/**
 * A bucket holds up to `capacity` tokens and gains `rate` tokens per second. A request takes one token; with none
 * left it is refused and told how long until the next one. The state is a small array the caller stores where it
 * likes (object cache or transient), so this class holds no state and needs no WordPress.
 *
 * A stored state that is not of the expected shape counts as a full bucket, and a clock that went back counts as
 * no time passed, so neither can lock a visitor out or hand out more than the capacity.
 */
final class TokenBucket {

	/**
	 * Most tokens.
	 *
	 * @var float
	 */
	private float $capacity;

	/**
	 * Tokens gained per second.
	 *
	 * @var float
	 */
	private float $rate;

	/**
	 * Constructor.
	 *
	 * @param float $capacity Most tokens, at least 1.
	 * @param float $rate     Tokens per second, more than 0.
	 */
	public function __construct( float $capacity, float $rate ) {
		$this->capacity = max( 1.0, $capacity );
		$this->rate     = max( 0.001, $rate );
	}

	/**
	 * Takes one token.
	 *
	 * @param mixed $state Stored state `array{t: float, at: float}`, or anything else for a full bucket.
	 * @param float $now   Current time in seconds.
	 * @return array{0: bool, 1: array{t: float, at: float}, 2: float} Whether the request may pass, the new state
	 *                                                                 and the seconds until a token is free (0 when
	 *                                                                 it passed).
	 */
	public function take( mixed $state, float $now ): array {
		$tokens = $this->capacity;
		$at     = $now;
		if ( is_array( $state ) && is_numeric( $state['t'] ?? null ) && is_numeric( $state['at'] ?? null ) ) {
			$elapsed = max( 0.0, $now - (float) $state['at'] );
			$tokens  = min( $this->capacity, max( 0.0, (float) $state['t'] ) + $elapsed * $this->rate );
			$at      = max( $now, (float) $state['at'] );
		}
		if ( $tokens >= 1.0 ) {
			return array( true, self::state( $tokens - 1.0, $at ), 0.0 );
		}
		return array( false, self::state( $tokens, $at ), ( 1.0 - $tokens ) / $this->rate );
	}

	/**
	 * Seconds after which an unused bucket is full again, for the storage lifetime.
	 *
	 * @return int
	 */
	public function full_after(): int {
		return (int) ceil( $this->capacity / $this->rate );
	}

	/**
	 * A state value.
	 *
	 * @param float $tokens Tokens left.
	 * @param float $at     Time of the state.
	 * @return array{t: float, at: float}
	 */
	private static function state( float $tokens, float $at ): array {
		return array(
			't'  => round( $tokens, 4 ),
			'at' => $at,
		);
	}
}
