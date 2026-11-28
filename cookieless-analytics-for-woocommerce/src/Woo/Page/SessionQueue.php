<?php
/**
 * Cart events waiting in the visitor's session for a page to send them.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * One list under the key `cawp_q` of the visitor record (TransientStore): at most 20 entries (the oldest go first), each dropped 30 minutes after
 * it was queued. An entry is `{i, n, p, t}`: a random id of 8 hex characters, the event name, the properties and
 * the time it was queued.
 *
 * Writers build on the stored list (SessionStore::fresh()) rather than on the copy loaded at the start of the
 * request, so a request that saves later does not bring back entries another request already handed out. The
 * stored list does not hold this request's own changes before WooCommerce saves the session, so one instance per
 * request remembers what it added and removed and applies that on every read.
 */
final class SessionQueue {

	/** Key in the visitor record. */
	public const KEY = 'cawp_q';

	/** Pattern of an entry id. */
	public const ID_RE = '/^[a-f0-9]{8}$/D';

	/**
	 * The session.
	 *
	 * @var SessionStore
	 */
	private SessionStore $session;

	/**
	 * Returns a new entry id.
	 *
	 * @var \Closure(): string
	 */
	private \Closure $new_id;

	/**
	 * Entries this request added, by id.
	 *
	 * @var array<string, array{i: string, n: string, p: array<string, string|int|float|bool>, t: int}>
	 */
	private array $added = array();

	/**
	 * Ids this request removed.
	 *
	 * @var array<string, true>
	 */
	private array $removed = array();

	/**
	 * Constructor.
	 *
	 * @param SessionStore  $session The session.
	 * @param \Closure|null $new_id  Returns a new entry id, for tests; defaults to 4 random bytes in hex.
	 */
	public function __construct( SessionStore $session, ?\Closure $new_id = null ) {
		$this->session = $session;
		$this->new_id  = $new_id ?? static fn(): string => bin2hex( random_bytes( 4 ) );
	}

	/**
	 * Appends events. Does nothing without a session.
	 *
	 * @param list<array{0: string, 1: array<string, string|int|float|bool>}> $events Event name and properties.
	 * @param int                                                             $now    Current time.
	 * @return int Entries added.
	 */
	public function add( array $events, int $now ): int {
		if ( array() === $events || ! $this->session->exists() ) {
			return 0;
		}
		$list  = $this->current( $now );
		$added = 0;
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || ! isset( $event[0], $event[1] ) || ! Limits::is_event_name( $event[0] ) || ! is_array( $event[1] ) ) {
				continue;
			}
			$entry                      = array(
				'i' => ( $this->new_id )(),
				'n' => $event[0],
				'p' => Limits::clean_props( $event[1] ),
				't' => $now,
			);
			$list[]                     = $entry;
			$this->added[ $entry['i'] ] = $entry;
			++$added;
		}
		$this->write( array_slice( $list, -Limits::SESSION_QUEUE_MAX ) );
		return $added;
	}

	/**
	 * The waiting entries, oldest first. Reads this request's copy of the session (loaded when the request started),
	 * which costs no query; writes read the stored list.
	 *
	 * @param int $now Current time.
	 * @return list<array{i: string, n: string, p: array<string, string|int|float|bool>, t: int}>
	 */
	public function peek( int $now ): array {
		if ( ! $this->session->exists() ) {
			return array();
		}
		return $this->current( $now, false );
	}

	/**
	 * Removes entries by id, from the stored list.
	 *
	 * @param string[] $ids Entry ids.
	 * @param int      $now Current time.
	 * @return int Entries removed.
	 */
	public function remove( array $ids, int $now ): int {
		if ( array() === $ids || ! $this->session->exists() ) {
			return 0;
		}
		$list = $this->current( $now );
		foreach ( $ids as $id ) {
			if ( is_string( $id ) ) {
				$this->removed[ $id ] = true;
			}
		}
		$keep = array_values( array_filter( $list, fn( array $entry ): bool => ! isset( $this->removed[ $entry['i'] ] ) ) );
		if ( count( $keep ) !== count( $list ) ) {
			$this->write( $keep );
		}
		return count( $list ) - count( $keep );
	}

	/**
	 * Removes every entry.
	 *
	 * @param int $now Current time.
	 */
	public function clear( int $now ): void {
		if ( ! $this->session->exists() ) {
			return;
		}
		foreach ( $this->current( $now ) as $entry ) {
			$this->removed[ $entry['i'] ] = true;
		}
		if ( null !== $this->session->get( self::KEY ) || null !== $this->session->fresh( self::KEY ) ) {
			$this->write( array() );
		}
	}

	/**
	 * The stored list with this request's own additions and removals applied.
	 *
	 * @param int  $now   Current time.
	 * @param bool $fresh Whether to read the stored list instead of this request's copy.
	 * @return list<array{i: string, n: string, p: array<string, string|int|float|bool>, t: int}>
	 */
	private function current( int $now, bool $fresh = true ): array {
		$list = self::clean( $fresh ? $this->session->fresh( self::KEY ) : $this->session->get( self::KEY ), $now );
		$seen = array();
		foreach ( $list as $entry ) {
			$seen[ $entry['i'] ] = true;
		}
		foreach ( self::clean( array_values( $this->added ), $now ) as $entry ) {
			if ( ! isset( $seen[ $entry['i'] ] ) ) {
				$list[] = $entry;
			}
		}
		$list = array_values( array_filter( $list, fn( array $entry ): bool => ! isset( $this->removed[ $entry['i'] ] ) ) );
		usort( $list, static fn( array $a, array $b ): int => $a['t'] <=> $b['t'] );
		return array_slice( $list, -Limits::SESSION_QUEUE_MAX );
	}

	/**
	 * Valid entries younger than the time limit, oldest first.
	 *
	 * @param mixed $raw Stored value.
	 * @param int   $now Current time.
	 * @return list<array{i: string, n: string, p: array<string, string|int|float|bool>, t: int}>
	 */
	public static function clean( mixed $raw, int $now ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['i'] ?? null ) || 1 !== preg_match( self::ID_RE, $entry['i'] ) ) {
				continue;
			}
			$time = $entry['t'] ?? null;
			if ( ! is_int( $time ) || $time > $now + 60 || $now - $time >= Limits::SESSION_QUEUE_TTL ) {
				continue;
			}
			if ( ! Limits::is_event_name( $entry['n'] ?? null ) || ! is_array( $entry['p'] ?? null ) ) {
				continue;
			}
			$out[] = array(
				'i' => $entry['i'],
				'n' => $entry['n'],
				'p' => Limits::clean_props( $entry['p'] ),
				't' => $time,
			);
		}
		return array_slice( $out, -Limits::SESSION_QUEUE_MAX );
	}

	/**
	 * Stores a list; an empty list removes the key.
	 *
	 * @param list<array{i: string, n: string, p: array<string, string|int|float|bool>, t: int}> $entries Entries.
	 */
	private function write( array $entries ): void {
		$this->session->set( self::KEY, array() === $entries ? null : $entries );
	}
}
