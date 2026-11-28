<?php
/**
 * Plugin wiring and module registry.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\EventBuffer;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\Lock;
use Infinitnet\CookielessAnalyticsWP\Support\Logger;
use Infinitnet\CookielessAnalyticsWP\Support\Module;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\OrderPolicy;
use Infinitnet\CookielessAnalyticsWP\Support\OrderRules;
use Infinitnet\CookielessAnalyticsWP\Support\PageQueue;
use Infinitnet\CookielessAnalyticsWP\Support\QueueControl;
use Infinitnet\CookielessAnalyticsWP\Support\QueueFigures;
use Infinitnet\CookielessAnalyticsWP\Support\SystemClock;
use Infinitnet\CookielessAnalyticsWP\Support\WpdbLockStore;
use Infinitnet\CookielessAnalyticsWP\Support\WpOptionStore;
use Infinitnet\CookielessAnalyticsWP\Support\WpTransport;

/**
 * Single entry point: registers the plugin's hooks, loads the modules and hands out the shared services.
 *
 * Each module class listed in MODULES registers its own hooks, so a new part of the plugin adds a module instead of
 * editing this file. A listed class that does not exist is skipped. Services are built on first use, so nothing touches the
 * database or the salts while the plugin file loads.
 */
final class Plugin {

	/**
	 * Module classes, loaded on `plugins_loaded` in this order when they exist.
	 */
	public const MODULES = array(
		Frontend\Boot::class,
		Admin\Boot::class,
		Woo\Module::class,
		Proxy\Boot::class,
	);

	/**
	 * Shared instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Loaded modules by class.
	 *
	 * @var array<string, Module>
	 */
	private array $modules = array();

	/**
	 * Settings and secrets.
	 *
	 * @var Options|null
	 */
	private ?Options $options;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * HTTP client.
	 *
	 * @var Http|null
	 */
	private ?Http $http;

	/**
	 * Locks.
	 *
	 * @var Lock|null
	 */
	private ?Lock $lock;

	/**
	 * Debug log.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger = null;

	/**
	 * Footer queue of the current request.
	 *
	 * @var PageQueue
	 */
	private PageQueue $page_queue;

	/**
	 * Queue figures, provided by the order module.
	 *
	 * @var QueueFigures|null
	 */
	private ?QueueFigures $queue_figures = null;

	/**
	 * Queue control ("Retry failed", resume, last "Send test"), provided by the order module.
	 *
	 * @var QueueControl|null
	 */
	private ?QueueControl $queue_control = null;

	/**
	 * Order policy built from the settings.
	 *
	 * @var OrderPolicy|null
	 */
	private ?OrderPolicy $order_policy = null;

	/**
	 * Constructor. Arguments replace the WordPress backed services, for tests.
	 *
	 * @param Options|null $options Settings and secrets.
	 * @param Clock|null   $clock   Time source.
	 * @param Http|null    $http    HTTP client.
	 * @param Lock|null    $lock    Locks.
	 */
	public function __construct( ?Options $options = null, ?Clock $clock = null, ?Http $http = null, ?Lock $lock = null ) {
		$this->options    = $options;
		$this->clock      = $clock ?? new SystemClock();
		$this->http       = $http;
		$this->lock       = $lock;
		$this->page_queue = new EventBuffer();
	}

	/**
	 * Returns the shared instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks once.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		// After WooCommerce defined its version constant, which happens while plugins load.
		add_action( 'plugins_loaded', array( $this, 'load_modules' ), 20 );
	}

	/**
	 * Activation: creates the order reference secret so it exists before the first order. It is also created on
	 * first use, because an update over an active plugin does not run this hook. With WooCommerce it also schedules
	 * the daily queue cleanup and one queue run, which picks up rows left from before a deactivation and keeps a run
	 * for the next session id expiry; the order module schedules both again on admin requests and on the first
	 * queue write.
	 */
	public static function activate(): void {
		$plugin = self::instance();
		$plugin->options()->ref_secret();
		if ( class_exists( 'WooCommerce' ) && function_exists( 'did_action' ) && did_action( 'action_scheduler_init' ) > 0 ) {
			$scheduler = new Woo\Queue\ActionScheduler();
			$now       = $plugin->clock()->now();
			$scheduler->ensure_cleanup( $now );
			$scheduler->flush_at( $now );
		}
	}

	/**
	 * Deactivation: removes the plugin's scheduled jobs (`cawp_flush`, `cawp_cleanup`, `cawp_proxy_daily_check`), which
	 * would otherwise keep firing without a callback. A network deactivation does this on every site of the network,
	 * as uninstall does. Settings, the order queue and the order meta stay.
	 *
	 * @param mixed $network_wide Whether the plugin is deactivated for the whole network (passed by WordPress).
	 */
	public static function deactivate( mixed $network_wide = false ): void {
		if ( true === (bool) $network_wide && function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
			$site_ids = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => 0,
					'update_site_meta_cache' => false,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::unschedule_site( true );
				restore_current_blog();
			}
			return;
		}
		self::unschedule_site( false );
	}

	/**
	 * Removes the scheduled jobs of the current site.
	 *
	 * @param bool $check_table Whether to look for the site's Action Scheduler table first: on a network, a site
	 *                          without WooCommerce has none, and only the WP-Cron fallback can hold the jobs there.
	 */
	private static function unschedule_site( bool $check_table ): void {
		global $wpdb;
		$table = is_object( $wpdb ) ? $wpdb->prefix . 'actionscheduler_actions' : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- network deactivation, one look per site.
		if ( ! $check_table || ( '' !== $table && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) ) {
			Woo\Queue\ActionScheduler::unschedule_all();
		} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( Woo\Queue\Scheduler::FLUSH );
			wp_clear_scheduled_hook( Woo\Queue\Scheduler::CLEANUP );
		}
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( Proxy\Recheck::HOOK );
		}
	}

	/**
	 * Hook callback of `plugins_loaded`.
	 */
	public function load_modules(): void {
		$this->register_modules( self::MODULES );
	}

	/**
	 * Builds and registers the given module classes that exist and implement Module; each class once.
	 *
	 * @param string[] $classes Module classes.
	 * @return list<string> Classes registered by this call.
	 */
	public function register_modules( array $classes ): array {
		$done = array();
		foreach ( $classes as $class ) {
			if ( isset( $this->modules[ $class ] ) || ! class_exists( $class ) || ! is_subclass_of( $class, Module::class ) ) {
				continue;
			}
			$module                  = new $class();
			$this->modules[ $class ] = $module;
			$module->register( $this );
			$done[] = $class;
		}
		return $done;
	}

	/**
	 * A loaded module.
	 *
	 * @param string $class_name Module class.
	 * @return Module|null
	 */
	public function module( string $class_name ): ?Module {
		return $this->modules[ $class_name ] ?? null;
	}

	/**
	 * Settings and secrets.
	 *
	 * @return Options
	 */
	public function options(): Options {
		if ( null === $this->options ) {
			$this->options = new Options( new WpOptionStore(), Crypto::available() ? Crypto::from_salts() : null, self::allow_local() );
		}
		return $this->options;
	}

	/**
	 * Time source.
	 *
	 * @return Clock
	 */
	public function clock(): Clock {
		return $this->clock;
	}

	/**
	 * HTTP client for the engine origin.
	 *
	 * @return Http
	 */
	public function http(): Http {
		if ( null === $this->http ) {
			$this->http = new Http( new WpTransport(), VERSION, self::allow_local() );
		}
		return $this->http;
	}

	/**
	 * Locks in the options table.
	 *
	 * @return Lock
	 */
	public function lock(): Lock {
		if ( null === $this->lock ) {
			$this->lock = new Lock( new WpdbLockStore(), $this->clock );
		}
		return $this->lock;
	}

	/**
	 * Debug log, on only while the setting is on.
	 *
	 * @return Logger
	 */
	public function logger(): Logger {
		if ( null === $this->logger ) {
			$this->logger = new Logger( true === $this->options()->get( 'debug_log' ) );
		}
		return $this->logger;
	}

	/**
	 * Footer queue of the current request.
	 *
	 * @return PageQueue
	 */
	public function page_queue(): PageQueue {
		return $this->page_queue;
	}

	/**
	 * Registers the source of the queue figures (the order module's outbox).
	 *
	 * @param QueueFigures $figures Source.
	 */
	public function provide_queue_figures( QueueFigures $figures ): void {
		$this->queue_figures = $figures;
	}

	/**
	 * Queue figures for the status panel.
	 *
	 * @return QueueFigures|null Null while no queue exists (no WooCommerce, or the order module is off).
	 */
	public function queue_figures(): ?QueueFigures {
		return $this->queue_figures;
	}

	/**
	 * Registers the write side of the queue (the order module's queue control).
	 *
	 * @param QueueControl $control Control.
	 */
	public function provide_queue_control( QueueControl $control ): void {
		$this->queue_control = $control;
	}

	/**
	 * Queue control for the Status tab buttons.
	 *
	 * @return QueueControl|null Null while no queue exists (no WooCommerce, or the order module is off).
	 */
	public function queue_control(): ?QueueControl {
		return $this->queue_control;
	}

	/**
	 * The order policy from the current settings, the paid statuses of WooCommerce and the filter
	 * `cawp_order_sources` (an array of `created_via` values, or null for every source).
	 *
	 * @return OrderPolicy
	 */
	public function order_policy(): OrderPolicy {
		if ( null === $this->order_policy ) {
			$settings = $this->options()->all();
			$paid     = function_exists( 'wc_get_is_paid_statuses' ) ? array_values( (array) wc_get_is_paid_statuses() ) : array( 'processing', 'completed' );
			$sources  = true === $settings['external_orders'] ? null : OrderRules::DEFAULT_SOURCES;
			$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'cawp_order_sources', $sources ) : $sources;
			$sources  = is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : null;

			$this->order_policy = OrderRules::from_settings( $settings, $paid, $sources );
		}
		return $this->order_policy;
	}

	/**
	 * Public names from the last discovery answer, or the defaults.
	 *
	 * @return Names
	 */
	public function names(): Names {
		$contract = $this->options()->contract();
		return null === $contract ? new Names() : $contract->names();
	}

	/**
	 * Whether local engine origins are allowed: only on a site whose environment type is `local`.
	 *
	 * @return bool
	 */
	public static function allow_local(): bool {
		return function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();
	}
}
