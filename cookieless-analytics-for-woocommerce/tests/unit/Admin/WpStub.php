<?php
/**
 * State of the WordPress function stubs the Admin tests use.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

/**
 * The stubs in functions.php live in the namespace `Infinitnet\CookielessAnalyticsWP\Admin`. An unqualified call in
 * that namespace resolves to them before the global function, so the Admin classes run against them without
 * WordPress and without touching any global function another lane's tests may define. Production code never sees
 * them: they exist only when this file was loaded.
 */
final class WpStub {

	/** @var array<string, bool> Capabilities of the current user. */
	public static array $caps = array();

	/** @var bool Whether the request is an admin request. */
	public static bool $is_admin = true;

	/** @var array<string, mixed> Transients. */
	public static array $transients = array();

	/** @var list<string> Deleted options. */
	public static array $deleted = array();

	/** @var list<array{0: string, 1: mixed, 2: int}> Hooks added: name, callback, priority. */
	public static array $hooks = array();

	/** @var list<string> Nonce actions checked with check_admin_referer(). */
	public static array $referer_checks = array();

	/** @var bool Whether check_admin_referer() passes. */
	public static bool $nonce_ok = true;

	/** @var array<string, array{args: array<mixed>}> register_setting() calls by option. */
	public static array $settings = array();

	/** @var array<string, list<array{id: string, title: string, callback: callable, args: array<string, mixed>}>> Fields by page. */
	public static array $fields = array();

	/** @var array<string, array<string, mixed>> Menu pages by slug. */
	public static array $menu = array();

	/** @var list<array{0: string, 1: string}> Privacy policy texts: name, content. */
	public static array $privacy = array();

	/** @var array<string, string> Inline style and script by kind. */
	public static array $inline = array();

	/** @var string Current screen id. */
	public static string $screen = 'dashboard';

	/** @var \Infinitnet\CookielessAnalyticsWP\Support\OptionStore|null Store that delete_option() also deletes from, so it acts like the options table. */
	public static ?\Infinitnet\CookielessAnalyticsWP\Support\OptionStore $store = null;

	/** @var string Home URL. */
	public static string $home = 'https://shop.example.com/';

	/**
	 * Resets every stub to a signed-in administrator on the dashboard.
	 */
	public static function reset(): void {
		self::$caps           = array( 'manage_options' => true );
		self::$is_admin       = true;
		self::$transients     = array();
		self::$deleted        = array();
		self::$hooks          = array();
		self::$referer_checks = array();
		self::$nonce_ok       = true;
		self::$settings       = array();
		self::$fields         = array();
		self::$menu           = array();
		self::$privacy        = array();
		self::$inline         = array();
		self::$screen         = 'dashboard';
		self::$home           = 'https://shop.example.com/';
		self::$store          = null;
	}

	/**
	 * Hook callbacks added for a name.
	 *
	 * @param string $name Hook name.
	 * @return list<mixed>
	 */
	public static function callbacks( string $name ): array {
		$out = array();
		foreach ( self::$hooks as $hook ) {
			if ( $name === $hook[0] ) {
				$out[] = $hook[1];
			}
		}
		return $out;
	}
}

require_once __DIR__ . '/functions.php';
