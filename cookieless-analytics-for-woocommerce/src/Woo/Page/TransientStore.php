<?php
/**
 * The visitor's record next to the WooCommerce session, in one transient.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * SessionStore on a transient named after the WooCommerce session: `cawp_v_` plus 32 hex characters of a salted
 * hash of the session's customer id. It exists only while the visitor has a WooCommerce session, and it is never
 * the reason one starts: the plugin sets no cookie.
 *
 * Why not the WooCommerce session row itself: since WooCommerce 11.3 the Store API checkout refuses an order with
 * 409 "Your cart changed during checkout" when another request saved the session row after the checkout request
 * loaded it (`SessionConcurrencyGuard`, `Checkout::throw_if_persisted_session_changed()`). The sync call runs
 * while the shopper is on the checkout page, so a write of the session row there would break orders. A request
 * also saves the whole row, so a write from the sync call could put back an older cart. This record is separate,
 * so neither can happen.
 *
 * Writes are merged per key: commit() reads the stored record again and replaces only the keys this request
 * changed. A session id never outlives its day: commit() drops an expired one, and the transient expires when the
 * stored id would (a record without an id lives one day after its last write).
 */
final class TransientStore implements SessionStore {

	/** Prefix of the transient name. */
	public const PREFIX = 'cawp_v_';

	/**
	 * The WooCommerce session object.
	 *
	 * @var object
	 */
	private object $session;

	/**
	 * Reads the stored record: `fn( string $name, bool $fresh ): mixed`.
	 *
	 * @var \Closure
	 */
	private \Closure $read;

	/**
	 * Writes the record: `fn( string $name, ?array $record, int $ttl ): void`; null deletes it.
	 *
	 * @var \Closure
	 */
	private \Closure $write;

	/**
	 * Hashes the customer id: `fn( string $id ): string`.
	 *
	 * @var \Closure
	 */
	private \Closure $hash;

	/**
	 * Current time.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $now;

	/**
	 * This request's copy; null before the first read.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $data = null;

	/**
	 * Keys this request changed.
	 *
	 * @var array<string, true>
	 */
	private array $changed = array();

	/**
	 * Constructor. The closures replace the WordPress calls, for tests.
	 *
	 * @param object        $session `WC()->session`.
	 * @param \Closure|null $now     Current time.
	 * @param \Closure|null $read    Reads the stored record.
	 * @param \Closure|null $write   Writes or deletes the record.
	 * @param \Closure|null $hash    Hashes the customer id.
	 */
	public function __construct( object $session, ?\Closure $now = null, ?\Closure $read = null, ?\Closure $write = null, ?\Closure $hash = null ) {
		$this->session = $session;
		$this->now     = $now ?? static fn(): int => time();
		$this->read    = $read ?? static function ( string $name, bool $fresh ): mixed {
			if ( $fresh && ! wp_using_ext_object_cache() ) {
				// Forget what this request cached of the option, so the next read sees what another request saved.
				$missing = wp_cache_get( 'notoptions', 'options' );
				if ( is_array( $missing ) && isset( $missing[ '_transient_' . $name ] ) ) {
					unset( $missing[ '_transient_' . $name ] );
					wp_cache_set( 'notoptions', $missing, 'options' );
				}
				wp_cache_delete( '_transient_' . $name, 'options' );
				wp_cache_delete( '_transient_timeout_' . $name, 'options' );
			}
			return get_transient( $name );
		};
		$this->write   = $write ?? static function ( string $name, ?array $record, int $ttl ): void {
			if ( null === $record ) {
				delete_transient( $name );
			} else {
				set_transient( $name, $record, $ttl );
			}
		};
		$this->hash    = $hash ?? static fn( string $id ): string => wp_hash( 'cawp_v|' . $id );
	}

	/**
	 * Whether this store belongs to the given session object.
	 *
	 * @param object $session `WC()->session`.
	 * @return bool
	 */
	public function wraps( object $session ): bool {
		return $this->session === $session;
	}

	/**
	 * Whether the visitor already has a WooCommerce session.
	 *
	 * @return bool
	 */
	public function exists(): bool {
		return method_exists( $this->session, 'has_session' ) && true === (bool) $this->session->has_session() && '' !== $this->name();
	}

	/**
	 * Name of the transient; empty when the session has no customer id.
	 *
	 * @return string
	 */
	public function name(): string {
		$id = method_exists( $this->session, 'get_customer_id' ) ? $this->session->get_customer_id() : '';
		if ( ! is_scalar( $id ) || '' === (string) $id ) {
			return '';
		}
		$hash = (string) ( $this->hash )( (string) $id );
		return 1 === preg_match( '/^[a-f0-9]{32,}$/D', $hash ) ? self::PREFIX . substr( $hash, 0, 32 ) : '';
	}

	/**
	 * A value of this request's copy.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( string $key ): mixed {
		return $this->copy()[ $key ] ?? null;
	}

	/**
	 * Sets a value of this request's copy; null removes it. commit() stores it.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function set( string $key, mixed $value ): void {
		$this->copy();
		if ( null === $value ) {
			unset( $this->data[ $key ] );
		} else {
			$this->data[ $key ] = $value;
		}
		$this->changed[ $key ] = true;
	}

	/**
	 * The value as stored right now.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function fresh( string $key ): mixed {
		return $this->stored( true )[ $key ] ?? null;
	}

	/**
	 * Stores the changed keys on top of the stored record.
	 */
	public function commit(): void {
		if ( array() === $this->changed || ! $this->exists() ) {
			return;
		}
		$record = $this->stored( true );
		foreach ( array_keys( $this->changed ) as $key ) {
			if ( null !== $this->data && array_key_exists( $key, $this->data ) ) {
				$record[ $key ] = $this->data[ $key ];
			} else {
				unset( $record[ $key ] );
			}
		}
		$this->changed = array();
		$now           = ( $this->now )();
		$record        = self::prune( $record, $now );
		$this->data    = $record;
		( $this->write )( $this->name(), array() === $record ? null : $record, self::ttl( $record, $now ) );
	}

	/**
	 * Drops a session id that can no longer be attached (older than a day, or from the future).
	 *
	 * @param array<string, mixed> $record Record.
	 * @param int                  $now    Current time.
	 * @return array<string, mixed>
	 */
	public static function prune( array $record, int $now ): array {
		if ( ! isset( $record[ Attribution::KEY ] ) ) {
			return $record;
		}
		$attribution = Attribution::from_array( $record[ Attribution::KEY ] );
		if ( '' !== $attribution->sid && '' === $attribution->valid_sid( $now ) ) {
			$attribution = new Attribution( '', 0, $attribution->off, $attribution->gpc, $attribution->dnt, $attribution->at );
		}
		$record[ Attribution::KEY ] = $attribution->to_array();
		return $record;
	}

	/**
	 * Lifetime of the transient: until the stored session id expires, or one day without one.
	 *
	 * @param array<string, mixed> $record Record after prune().
	 * @param int                  $now    Current time.
	 * @return int Seconds, at least 60.
	 */
	public static function ttl( array $record, int $now ): int {
		$attribution = Attribution::from_array( $record[ Attribution::KEY ] ?? null );
		if ( '' === $attribution->sid ) {
			return Limits::SESSION_ID_TTL;
		}
		return max( 60, min( Limits::SESSION_ID_TTL, $attribution->sid_at + Limits::SESSION_ID_TTL - $now ) );
	}

	/**
	 * The store of the current WooCommerce session.
	 *
	 * @return self|null
	 */
	public static function current(): ?self {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		return is_object( $wc ) && isset( $wc->session ) && is_object( $wc->session ) ? new self( $wc->session ) : null;
	}

	/**
	 * This request's copy, read once.
	 *
	 * @return array<string, mixed>
	 */
	private function copy(): array {
		if ( null === $this->data ) {
			$this->data = $this->stored( false );
		}
		return $this->data;
	}

	/**
	 * The stored record.
	 *
	 * @param bool $fresh Whether to bypass what this request cached.
	 * @return array<string, mixed>
	 */
	private function stored( bool $fresh ): array {
		if ( ! $this->exists() ) {
			return array();
		}
		$raw = ( $this->read )( $this->name(), $fresh );
		return is_array( $raw ) ? $raw : array();
	}
}
