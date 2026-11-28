<?php
/**
 * WordPress proxy module.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

use Infinitnet\CookielessAnalyticsWP\Admin\Notices;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\WpTransport;

/**
 * Registers the proxy (plan 4.10, "This site through WordPress"; engine 1.4.0):
 *
 * - `init` priority 0: Router answers `POST|OPTIONS collectPath` at the site's origin root (EventRoute).
 * - REST route `cawp/v1/s`: the page script from the site's own origin (ScriptRoute), sent raw through
 *   `rest_pre_serve_request`.
 * - Filter `cawp_proxy_script_url`: answered with that route's URL while the proxy is in effect, so the front end's
 *   tag loads the script from the site. Otherwise the filter value is left alone and the tag loads from the engine.
 * - WP-Cron hook `cawp_proxy_daily_check`, daily while the proxy is chosen (Recheck).
 * - Admin notes for a proxy that cannot work here (subdirectory install, the engine origin is the site) and for
 *   the last problem the event route saw (no visitor address, the engine refusing or failing).
 *
 * Filter `cawp_proxy_limits` (array, keys of EventRoute::LIMITS) adjusts the rate limits within bounds.
 */
final class Boot implements Module {

	/**
	 * Shared services.
	 *
	 * @var Plugin|null
	 */
	private ?Plugin $plugin = null;

	/**
	 * Settings of this request, once read.
	 *
	 * @var ProxyConfig|null
	 */
	private ?ProxyConfig $config = null;

	/**
	 * State storage.
	 *
	 * @var StateStore|null
	 */
	private ?StateStore $store = null;

	/**
	 * Answer of the script route waiting to be sent raw.
	 *
	 * @var ProxyResponse|null
	 */
	private ?ProxyResponse $script_answer = null;

	/**
	 * Registers hooks. Called once, on `plugins_loaded`.
	 *
	 * @param Plugin $plugin Shared services.
	 */
	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		$router       = new Router( fn(): ?array => $this->route_for_request() );
		add_action( 'init', array( $router, 'maybe_handle' ), 0 );
		add_filter( 'cawp_proxy_script_url', array( $this, 'script_url' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'register_rest' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_raw' ), 10, 3 );
		add_action( Recheck::HOOK, array( $this, 'run_recheck' ) );
		add_action( 'admin_init', array( $this, 'schedule' ) );
		add_action( 'admin_notices', array( $this, 'render_notes' ) );
	}

	/**
	 * Proxy settings of this request.
	 *
	 * @return ProxyConfig
	 */
	public function config(): ProxyConfig {
		if ( null === $this->config ) {
			$this->config = ProxyConfig::from_options( $this->plugin()->options(), (string) home_url( '/' ), Plugin::allow_local() );
		}
		return $this->config;
	}

	/**
	 * Forgets the settings read so far (tests change options inside one request).
	 */
	public function reset(): void {
		$this->config = null;
	}

	/**
	 * State storage.
	 *
	 * @return StateStore
	 */
	public function store(): StateStore {
		if ( null === $this->store ) {
			$this->store = new WpStateStore();
		}
		return $this->store;
	}

	/**
	 * The event route for this request.
	 *
	 * @param StateStore|null $store Storage, for tests.
	 * @return EventRoute
	 */
	public function event_route( ?StateStore $store = null ): EventRoute {
		/**
		 * Rate limits of the WordPress proxy. Values outside the bounds of EventRoute::clean_limits() are clamped.
		 *
		 * @param array<string, float|int> $limits `visitor_burst`, `visitor_rate` (tokens per second), `site_burst`,
		 *                                         `site_rate`.
		 */
		$limits = apply_filters( 'cawp_proxy_limits', EventRoute::LIMITS );
		return new EventRoute(
			$this->config(),
			new WpTransport(),
			$store ?? $this->store(),
			static fn(): float => microtime( true ),
			static fn( int $day ): string => hash_hmac( 'sha256', 'cawp-proxy-visitor|' . $day, wp_salt( 'nonce' ) ),
			is_array( $limits ) ? $limits : array()
		);
	}

	/**
	 * The script route for this request.
	 *
	 * @param StateStore|null $store Storage, for tests.
	 * @return ScriptRoute
	 */
	public function script_route( ?StateStore $store = null ): ScriptRoute {
		$clock = $this->plugin()->clock();
		return new ScriptRoute( $this->config(), $this->plugin()->http(), $store ?? $this->store(), static fn(): int => $clock->now() );
	}

	/**
	 * Router input: a factory of the event route and the collect path, or null while the proxy is not chosen. Reads
	 * only autoloaded options, so a request that is not for the event path costs nearly nothing.
	 *
	 * @return array{0: \Closure, 1: string}|null
	 */
	public function route_for_request(): ?array {
		$options = $this->plugin()->options();
		if ( Options::TAG_PROXY !== $options->get( 'tag_source' ) ) {
			return null;
		}
		$contract = $options->contract();
		if ( null === $contract ) {
			return null;
		}
		return array( fn(): EventRoute => $this->event_route(), $contract->collect_path );
	}

	/**
	 * Filter `cawp_proxy_script_url`: the script route's URL while the proxy is in effect.
	 *
	 * @param mixed $url      Current value.
	 * @param mixed $site_key Client site key of the tag.
	 * @return mixed
	 */
	public function script_url( mixed $url, mixed $site_key = '' ): mixed {
		$config = $this->config();
		if ( ! $config->active() || $site_key !== $config->site_key ) {
			return $url;
		}
		return rest_url( ScriptRoute::REST_NAMESPACE . ScriptRoute::REST_ROUTE );
	}

	/**
	 * Registers the script route while the proxy is chosen. Hook: `rest_api_init`.
	 */
	public function register_rest(): void {
		if ( ! $this->config()->chosen ) {
			return;
		}
		register_rest_route(
			ScriptRoute::REST_NAMESPACE,
			ScriptRoute::REST_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_script' ),
				'permission_callback' => '__return_true',
				'args'                => array(),
			)
		);
	}

	/**
	 * Callback of the script route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function rest_script( \WP_REST_Request $request ): \WP_REST_Response {
		$answer              = $this->script_route()->serve( (string) $request->get_header( 'if-none-match' ) );
		$this->script_answer = $answer;
		$response            = new \WP_REST_Response( null, $answer->status );
		foreach ( $answer->headers as $name => $value ) {
			$response->header( $name, $value );
		}
		return $response;
	}

	/**
	 * Sends the script route's answer raw instead of as JSON. Hook: `rest_pre_serve_request`.
	 *
	 * @param mixed $served  Whether the request was already served.
	 * @param mixed $result  Response.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function serve_raw( mixed $served, mixed $result, mixed $request ): mixed {
		if ( $served || null === $this->script_answer || ! $request instanceof \WP_REST_Request || '/' . ScriptRoute::REST_NAMESPACE . ScriptRoute::REST_ROUTE !== $request->get_route() ) {
			return $served;
		}
		if ( 'HEAD' !== $request->get_method() && '' !== $this->script_answer->body ) {
			echo $this->script_answer->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the engine's page script, byte for byte, served as JavaScript.
		}
		$this->script_answer = null;
		return true;
	}

	/**
	 * Schedules the daily recheck while the proxy is chosen and removes it otherwise. Hook: `admin_init`.
	 */
	public function schedule(): void {
		$chosen = $this->config()->chosen;
		$next   = wp_next_scheduled( Recheck::HOOK );
		if ( $chosen && false === $next ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Recheck::HOOK );
		} elseif ( ! $chosen && false !== $next ) {
			wp_clear_scheduled_hook( Recheck::HOOK );
		}
	}

	/**
	 * Runs the daily recheck. Hook: `cawp_proxy_daily_check`.
	 *
	 * @return array{discovery: string, proxy: string}
	 */
	public function run_recheck(): array {
		$out = ( new Recheck( $this->plugin()->options(), $this->plugin()->http() ) )->run( $this->plugin()->clock()->now() );
		$this->reset();
		return $out;
	}

	/**
	 * Notes the admin sees about the proxy, as codes.
	 *
	 * @param int $now Current time.
	 * @return list<string>
	 */
	public function notes( int $now ): array {
		$config = $this->config();
		if ( ! $config->chosen ) {
			return array();
		}
		$out = array();
		if ( ProxyConfig::SUBDIRECTORY === $config->reason ) {
			$out[] = 'proxy_subdirectory';
		} elseif ( ProxyConfig::SELF_TARGET === $config->reason ) {
			$out[] = 'proxy_self_target';
		}
		$note = $this->store()->get( EventRoute::NOTE_KEY );
		if ( $config->active() && is_array( $note ) && is_int( $note['at'] ?? null ) && $now - $note['at'] < DAY_IN_SECONDS && in_array( $note['code'] ?? '', EventRoute::NOTED, true ) ) {
			$out[] = 'proxy_' . $note['code'];
		}
		return $out;
	}

	/**
	 * Notes for the Status tab: text by code, the same notes the admin sees as notices.
	 *
	 * @param int $now Current time.
	 * @return array<string, string>
	 */
	public function status_notes( int $now ): array {
		$out = array();
		foreach ( $this->notes( $now ) as $code ) {
			$text = self::note_text( $code, $this->config() );
			if ( '' !== $text ) {
				$out[ $code ] = $text;
			}
		}
		return $out;
	}

	/**
	 * Text of a note.
	 *
	 * @param string      $code   Note code.
	 * @param ProxyConfig $config Settings.
	 * @return string
	 */
	public static function note_text( string $code, ProxyConfig $config ): string {
		switch ( $code ) {
			case 'proxy_subdirectory':
				return sprintf(
					/* translators: 1: event path such as /_/e, 2: the site's origin, 3: path of the site such as /blog/. */
					__( 'The WordPress proxy only works for a site at the root of its domain. The page script always posts to %1$s at the root of %2$s, and this site lives under %3$s, so WordPress never receives those posts. The tag loads directly from the engine. Choose the engine or an edge rule as the tag source.', 'cookieless-analytics-for-woocommerce' ),
					'' === $config->collect_path ? '/_/e' : $config->collect_path,
					$config->site_origin,
					$config->home_path
				);
			case 'proxy_self_target':
				return __( 'The engine URL is this site\'s own address, so the WordPress proxy would post to itself. It is off; enter the address of the engine install.', 'cookieless-analytics-for-woocommerce' );
			case 'proxy_no_address':
				return __( 'The WordPress proxy dropped page views because the visitor\'s address could not be determined (the connection comes from a loopback address, or the trusted address header was missing or unreadable). Behind a reverse proxy or CDN, name its address header and list its address ranges on the Script tab.', 'cookieless-analytics-for-woocommerce' );
			case 'proxy_engine_refused':
				return __( 'The engine refused proxied page views (403). Register this site\'s host name for the site in the engine admin (Definitions, Sites).', 'cookieless-analytics-for-woocommerce' );
			case 'proxy_engine_down':
			case 'proxy_breaker_open':
				return __( 'The engine did not answer proxied page views in time, so the proxy paused forwarding for a while. Page views of that time were not counted. The proxy tries again on its own.', 'cookieless-analytics-for-woocommerce' );
			case 'proxy_engine_error':
				return __( 'The engine answered proxied page views with an unexpected status. Run Test connection on the Connection tab.', 'cookieless-analytics-for-woocommerce' );
		}
		return '';
	}

	/**
	 * Prints the notes for users who can manage options, on the dashboard, the plugins screen and the plugin's own
	 * page. Hook: `admin_notices`.
	 */
	public function render_notes(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( (string) $screen->id, Notices::SCREENS, true ) ) {
			return;
		}
		foreach ( $this->notes( time() ) as $code ) {
			$text = self::note_text( $code, $this->config() );
			if ( '' === $text ) {
				continue;
			}
			printf(
				'<div class="notice notice-warning" data-cawp-notice="%1$s"><p><strong>%2$s</strong> %3$s</p></div>',
				esc_attr( $code ),
				esc_html__( 'Cookieless Analytics:', 'cookieless-analytics-for-woocommerce' ),
				esc_html( $text )
			);
		}
	}

	/**
	 * Shared services.
	 *
	 * @return Plugin
	 */
	private function plugin(): Plugin {
		return $this->plugin ?? Plugin::instance();
	}
}
