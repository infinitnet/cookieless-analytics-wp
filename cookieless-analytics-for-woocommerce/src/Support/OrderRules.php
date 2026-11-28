<?php
/**
 * The order policy built from the settings.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Pure implementation of OrderPolicy. Countable statuses are the paid statuses WooCommerce reports plus the extra
 * statuses of the settings (default on-hold). Draft, pending and failed orders never count. Sources default to
 * checkout, Store API and subscription renewals; with "orders created outside checkout" every source counts.
 */
final class OrderRules implements OrderPolicy {

	/** Sources reported by default. */
	public const DEFAULT_SOURCES = array( 'checkout', 'store-api', 'subscription' );

	/** Statuses that never count, whatever a setting or filter says. */
	public const NEVER = array( 'checkout-draft', 'draft', 'auto-draft', 'pending', 'failed', 'cancelled', 'refunded', 'trash' );

	/**
	 * Countable statuses without prefix.
	 *
	 * @var list<string>
	 */
	private array $statuses;

	/**
	 * Accepted sources; null accepts every source.
	 *
	 * @var list<string>|null
	 */
	private ?array $sources;

	/**
	 * Excluded roles.
	 *
	 * @var list<string>
	 */
	private array $excluded_roles;

	/**
	 * Whether objected orders are skipped.
	 *
	 * @var bool
	 */
	private bool $skip_objected;

	/**
	 * Whether orders are reported at all.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * Constructor.
	 *
	 * @param string[]      $paid_statuses  Paid statuses from WooCommerce.
	 * @param string[]      $extra_statuses Statuses counted on top (settings).
	 * @param string[]|null $sources        Accepted sources; null for every source.
	 * @param string[]      $excluded_roles Excluded roles.
	 * @param bool          $skip_objected  Whether objected orders are skipped.
	 * @param bool          $enabled        Whether orders are reported at all.
	 */
	public function __construct( array $paid_statuses, array $extra_statuses, ?array $sources, array $excluded_roles, bool $skip_objected, bool $enabled = true ) {
		$statuses = array();
		foreach ( array_merge( $paid_statuses, $extra_statuses ) as $status ) {
			$status = self::bare( (string) $status );
			if ( '' !== $status && ! in_array( $status, self::NEVER, true ) ) {
				$statuses[ $status ] = true;
			}
		}
		$this->statuses       = array_keys( $statuses );
		$this->sources        = null === $sources ? null : array_values( array_unique( array_map( 'strval', $sources ) ) );
		$this->excluded_roles = array_values( array_unique( array_map( 'strval', $excluded_roles ) ) );
		$this->skip_objected  = $skip_objected;
		$this->enabled        = $enabled;
	}

	/**
	 * Builds the rules from settings.
	 *
	 * @param array<string, mixed> $settings      Settings from Options::all().
	 * @param string[]             $paid_statuses Paid statuses from WooCommerce.
	 * @param string[]|null        $sources       Sources after the `cawp_order_sources` filter; null to derive from settings.
	 * @return self
	 */
	public static function from_settings( array $settings, array $paid_statuses, ?array $sources = null ): self {
		if ( null === $sources && true !== ( $settings['external_orders'] ?? false ) ) {
			$sources = self::DEFAULT_SOURCES;
		}
		return new self(
			$paid_statuses,
			(array) ( $settings['extra_statuses'] ?? array() ),
			$sources,
			(array) ( $settings['excluded_roles'] ?? array() ),
			true === ( $settings['skip_objected'] ?? false ),
			false !== ( $settings['send_orders'] ?? true )
		);
	}

	/**
	 * Whether orders are reported at all.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Whether a status counts.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public function counts_status( string $status ): bool {
		return in_array( self::bare( $status ), $this->statuses, true );
	}

	/**
	 * Whether a source is reported.
	 *
	 * @param string $created_via Source.
	 * @return bool
	 */
	public function accepts_source( string $created_via ): bool {
		return null === $this->sources || in_array( $created_via, $this->sources, true );
	}

	/**
	 * Whether a role is excluded.
	 *
	 * @param string[] $roles Roles.
	 * @return bool
	 */
	public function excludes_roles( array $roles ): bool {
		return array() !== array_intersect( array_map( 'strval', $roles ), $this->excluded_roles );
	}

	/**
	 * Whether objected orders are skipped.
	 *
	 * @return bool
	 */
	public function skips_objected(): bool {
		return $this->skip_objected;
	}

	/**
	 * Why an order is not reported; checks run in a fixed order.
	 *
	 * @param string   $status      Status.
	 * @param string   $created_via Source.
	 * @param string[] $roles       Roles.
	 * @param bool     $objected    Objection.
	 * @return string
	 */
	public function skip_reason( string $status, string $created_via, array $roles, bool $objected ): string {
		if ( ! $this->enabled ) {
			return self::SKIP_DISABLED;
		}
		if ( ! $this->accepts_source( $created_via ) ) {
			return self::SKIP_SOURCE;
		}
		if ( $this->excludes_roles( $roles ) ) {
			return self::SKIP_ROLE;
		}
		if ( $objected && $this->skip_objected ) {
			return self::SKIP_OBJECTED;
		}
		if ( ! $this->counts_status( $status ) ) {
			return self::SKIP_STATUS;
		}
		return self::SKIP_NONE;
	}

	/**
	 * Status without the `wc-` prefix, lowercase.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function bare( string $status ): string {
		$status = strtolower( trim( $status ) );
		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}
}
