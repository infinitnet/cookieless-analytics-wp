<?php
/**
 * WooCommerce module gate.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo;

use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module as PluginModule;

use const Infinitnet\CookielessAnalyticsWP\MIN_WC;

/**
 * Loads the store parts only when WooCommerce is active in at least the minimum version; otherwise the rest of
 * the plugin keeps working. It loads `Page\Boot` (store events sent by the page) and `Orders\Boot` (orders sent
 * by the server), each with its own hooks.
 */
final class Module implements PluginModule {

	/** WooCommerce is active in a supported version and the store parts are loaded. */
	public const STATUS_ACTIVE = 'active';

	/** WooCommerce is not active. */
	public const STATUS_MISSING = 'missing';

	/** WooCommerce is older than the minimum. */
	public const STATUS_TOO_OLD = 'too_old';

	/**
	 * Boot classes of the store parts, loaded when they exist.
	 */
	public const BOOTS = array(
		Page\Boot::class,
		Orders\Boot::class,
	);

	/**
	 * Result of the gate.
	 *
	 * @var string
	 */
	private string $status = self::STATUS_MISSING;

	/**
	 * Store parts loaded.
	 *
	 * @var list<string>
	 */
	private array $loaded = array();

	/**
	 * Decides whether the store parts load.
	 *
	 * @param string|null $wc_version Running WooCommerce version, null when WooCommerce is not active.
	 * @param string      $minimum    Minimum version.
	 * @return string One of the STATUS_* constants.
	 */
	public static function gate( ?string $wc_version, string $minimum ): string {
		if ( null === $wc_version || '' === trim( $wc_version ) ) {
			return self::STATUS_MISSING;
		}
		return version_compare( $wc_version, $minimum, '>=' ) ? self::STATUS_ACTIVE : self::STATUS_TOO_OLD;
	}

	/**
	 * Registers the store parts when the gate passes.
	 *
	 * @param Plugin $plugin Shared services.
	 */
	public function register( Plugin $plugin ): void {
		if ( ! defined( 'WC_VERSION' ) || ! class_exists( 'WooCommerce', false ) ) {
			$this->status = self::STATUS_MISSING;
			return;
		}
		$this->status = self::gate( (string) constant( 'WC_VERSION' ), MIN_WC );
		if ( self::STATUS_ACTIVE !== $this->status ) {
			return;
		}
		$this->loaded = $plugin->register_modules( self::BOOTS );
	}

	/**
	 * Result of the gate, for the status panel.
	 *
	 * @return string One of the STATUS_* constants.
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Store parts loaded by register().
	 *
	 * @return list<string>
	 */
	public function loaded(): array {
		return $this->loaded;
	}
}
