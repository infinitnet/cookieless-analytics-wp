<?php
/**
 * Single flight lock with expiry.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Keeps two runs of the same job apart, across PHP processes. A lock expires after its time to live, so a
 * process that died while holding it blocks the job for that long at most. Only the holder's token releases
 * or extends it. Stored value: `<expiry>:<token>`.
 */
final class Lock {

	private const NAME_RE = '/^[a-z0-9_]{1,40}$/D';

	/**
	 * Atomic storage.
	 *
	 * @var LockStore
	 */
	private LockStore $store;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param LockStore $store Atomic storage.
	 * @param Clock     $clock Time source.
	 */
	public function __construct( LockStore $store, Clock $clock ) {
		$this->store = $store;
		$this->clock = $clock;
	}

	/**
	 * Takes the lock when it is free or expired.
	 *
	 * @param string $name Lock name, `[a-z0-9_]{1,40}`.
	 * @param int    $ttl  Seconds until the lock expires on its own.
	 * @return string|null The holder's token, or null when another holder has it.
	 * @throws \InvalidArgumentException When the name is invalid.
	 */
	public function acquire( string $name, int $ttl ): ?string {
		self::check_name( $name );
		$token = Crypto::random_hex( 16 );
		$value = $this->value( $ttl, $token );
		if ( $this->store->add( $name, $value ) ) {
			return $token;
		}
		$current = $this->store->read( $name );
		if ( null === $current ) {
			// Released between the two calls: one more try, no loop.
			return $this->store->add( $name, $value ) ? $token : null;
		}
		if ( self::expiry( $current ) > $this->clock->now() ) {
			return null;
		}
		return $this->store->replace( $name, $current, $value ) ? $token : null;
	}

	/**
	 * Extends a held lock.
	 *
	 * @param string $name  Lock name.
	 * @param string $token Holder's token.
	 * @param int    $ttl   New time to live from now.
	 * @return bool False when the lock is no longer held by this token.
	 */
	public function extend( string $name, string $token, int $ttl ): bool {
		self::check_name( $name );
		$current = $this->store->read( $name );
		if ( null === $current || ! hash_equals( self::token( $current ), $token ) ) {
			return false;
		}
		$value = $this->value( $ttl, $token );
		// MySQL counts an update that changes nothing as zero rows, which would read as a lost lock.
		return $value === $current || $this->store->replace( $name, $current, $value );
	}

	/**
	 * Releases a held lock.
	 *
	 * @param string $name  Lock name.
	 * @param string $token Holder's token.
	 * @return bool False when the lock was not held by this token.
	 */
	public function release( string $name, string $token ): bool {
		self::check_name( $name );
		$current = $this->store->read( $name );
		if ( null === $current || ! hash_equals( self::token( $current ), $token ) ) {
			return false;
		}
		return $this->store->remove( $name, $current );
	}

	/**
	 * Whether a lock is held and not expired.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	public function is_held( string $name ): bool {
		self::check_name( $name );
		$current = $this->store->read( $name );
		return null !== $current && self::expiry( $current ) > $this->clock->now();
	}

	/**
	 * Deletes an expired lock, for the daily cleanup.
	 *
	 * @param string $name Lock name.
	 * @return bool True when an expired lock was deleted.
	 */
	public function clear_expired( string $name ): bool {
		self::check_name( $name );
		$current = $this->store->read( $name );
		if ( null === $current || self::expiry( $current ) > $this->clock->now() ) {
			return false;
		}
		return $this->store->remove( $name, $current );
	}

	/**
	 * Builds a stored value.
	 *
	 * @param int    $ttl   Time to live.
	 * @param string $token Token.
	 * @return string
	 */
	private function value( int $ttl, string $token ): string {
		return ( $this->clock->now() + max( 1, $ttl ) ) . ':' . $token;
	}

	/**
	 * Expiry of a stored value; 0 for a malformed one, which counts as expired.
	 *
	 * @param string $value Stored value.
	 * @return int
	 */
	private static function expiry( string $value ): int {
		$at = strstr( $value, ':', true );
		return false !== $at && ctype_digit( $at ) ? (int) $at : 0;
	}

	/**
	 * Token of a stored value.
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	private static function token( string $value ): string {
		$pos = strpos( $value, ':' );
		return false === $pos ? '' : substr( $value, $pos + 1 );
	}

	/**
	 * Refuses invalid names.
	 *
	 * @param string $name Lock name.
	 * @throws \InvalidArgumentException When the name is invalid.
	 */
	private static function check_name( string $name ): void {
		if ( 1 !== preg_match( self::NAME_RE, $name ) ) {
			throw new \InvalidArgumentException( 'Invalid lock name.' );
		}
	}
}
