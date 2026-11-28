<?php
/**
 * The engine's page script tag.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Options;

/**
 * Registers and enqueues the engine script at `wp_enqueue_scripts`: an external classic script with `defer`, in
 * the head, without a version, the client site key as `?k=` on `src`. Block themes render the template before
 * `wp_head()` and classic themes after it; a script enqueued here is printed by both.
 *
 * Tag source (plan 4.10):
 *
 * - direct: the engine origin.
 * - edge: the site's own origin; the operator routes the script path and the event path to the engine.
 * - proxy: the URL the proxy module returns from the filter `cawp_proxy_script_url`. While no module answers with
 *   a URL of the site's own origin, the tag loads directly.
 *
 * `wp_script_attributes` adds the attributes that keep page optimizers from combining or delaying the tag. A
 * `preconnect` hint to the engine origin is added in direct mode.
 */
final class ScriptTag {

	/** Script handle; the printed tag has the id `cawp-page-js`. Free of the words content blockers match. */
	public const HANDLE = 'cawp-page';

	/** Id WordPress gives the external tag. */
	public const TAG_ID = self::HANDLE . '-js';

	/** Attributes that keep optimizers from combining, minifying or delaying the tag. */
	public const OPTIMIZER_ATTRIBUTES = array(
		'data-no-optimize' => '1',
		'data-no-minify'   => '1',
		'data-cfasync'     => 'false',
	);

	/**
	 * Shared services.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Builds the request context.
	 *
	 * @var \Closure(): TagContext
	 */
	private \Closure $context;

	/**
	 * Returns the value of the filter `cawp_print_tag`.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $filter;

	/**
	 * Returns the site's home URL.
	 *
	 * @var \Closure(): string
	 */
	private \Closure $home_url;

	/**
	 * Returns the script URL of the proxy module for a site key, or an empty string.
	 *
	 * @var \Closure(string): string
	 */
	private \Closure $proxy_url;

	/**
	 * Reason of this request, once decided.
	 *
	 * @var string|null
	 */
	private ?string $reason = null;

	/**
	 * Source and mode of this request, once built.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private ?array $source = null;

	/**
	 * Constructor. The closures replace WordPress calls, for tests.
	 *
	 * @param Plugin        $plugin    Shared services.
	 * @param \Closure|null $context   Request context; defaults to TagContext::from_wordpress().
	 * @param \Closure|null $filter    Value of `cawp_print_tag`; defaults to apply_filters().
	 * @param \Closure|null $home_url  Home URL; defaults to home_url().
	 * @param \Closure|null $proxy_url Proxy script URL for a site key; defaults to the filter `cawp_proxy_script_url`.
	 */
	public function __construct( Plugin $plugin, ?\Closure $context = null, ?\Closure $filter = null, ?\Closure $home_url = null, ?\Closure $proxy_url = null ) {
		$this->plugin    = $plugin;
		$this->context   = $context ?? static fn(): TagContext => TagContext::from_wordpress();
		$this->filter    = $filter ?? static function (): bool {
			/**
			 * Whether the page script tag is printed on this page. Only asked when no built-in exclusion applies.
			 *
			 * @param bool $print True.
			 */
			return true === apply_filters( 'cawp_print_tag', true );
		};
		$this->home_url  = $home_url ?? static fn(): string => (string) home_url( '/' );
		$this->proxy_url = $proxy_url ?? static function ( string $site_key ): string {
			/**
			 * URL of the page script served by the WordPress proxy, without the `k` parameter. Empty while no proxy
			 * route exists; the tag then loads from the engine.
			 *
			 * @param string $url      Empty string.
			 * @param string $site_key Client site key.
			 */
			$url = apply_filters( 'cawp_proxy_script_url', '', $site_key );
			return is_string( $url ) ? $url : '';
		};
	}

	/**
	 * Why the tag is not printed on this request, or an empty string when it is. Decided once per request.
	 *
	 * @return string One of the Exclusions constants.
	 */
	public function reason(): string {
		if ( null === $this->reason ) {
			$options      = $this->plugin->options();
			$this->reason = Exclusions::reason( $options->is_configured(), $options->all(), ( $this->context )(), $this->filter );
		}
		return $this->reason;
	}

	/**
	 * Whether the tag is printed on this request.
	 *
	 * @return bool
	 */
	public function prints_tag(): bool {
		return Exclusions::prints_tag( $this->reason() );
	}

	/**
	 * Whether the footer queue is printed on this request.
	 *
	 * @return bool
	 */
	public function prints_queue(): bool {
		return Exclusions::prints_queue( $this->reason() );
	}

	/**
	 * The `src` of the tag; empty when the plugin is not configured.
	 *
	 * @return string
	 */
	public function src(): string {
		return $this->source()[0];
	}

	/**
	 * The tag source in use, after fallbacks: one of the `Options::TAG_*` constants, empty when not configured.
	 *
	 * @return string
	 */
	public function mode(): string {
		return $this->source()[1];
	}

	/**
	 * Hook callback of `wp_enqueue_scripts`.
	 */
	public function enqueue(): void {
		if ( ! $this->prints_tag() ) {
			return;
		}
		$src = $this->src();
		if ( '' === $src ) {
			return;
		}
		// No version: `?ver=` would change the engine script URL and its cache key; the engine sets its own caching.
		// phpcs:disable WordPress.WP.EnqueuedResourceParameters.MissingVersion -- see above.
		wp_register_script(
			self::HANDLE,
			$src,
			array(),
			null,
			array(
				'strategy'  => 'defer',
				'in_footer' => false,
			)
		);
		// phpcs:enable WordPress.WP.EnqueuedResourceParameters.MissingVersion
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * Hook callback of `wp_script_attributes`: adds the optimizer exclusions to this plugin's tag only.
	 *
	 * @param mixed $attributes Attributes of a script tag.
	 * @return mixed
	 */
	public function script_attributes( mixed $attributes ): mixed {
		return self::with_optimizer_attributes( $attributes, self::TAG_ID );
	}

	/**
	 * Adds the optimizer exclusions when the tag has the given id.
	 *
	 * @param mixed  $attributes Attributes of a script tag.
	 * @param string $id         Tag id to match.
	 * @return mixed The attributes, extended when the id matches.
	 */
	public static function with_optimizer_attributes( mixed $attributes, string $id ): mixed {
		if ( ! is_array( $attributes ) || ( $attributes['id'] ?? null ) !== $id ) {
			return $attributes;
		}
		return array_merge( $attributes, self::OPTIMIZER_ATTRIBUTES );
	}

	/**
	 * Hook callback of `wp_resource_hints`: a `preconnect` to the engine origin when the tag loads from there.
	 *
	 * @param mixed $urls     Hints of this relation.
	 * @param mixed $relation Relation type.
	 * @return mixed
	 */
	public function resource_hints( mixed $urls, mixed $relation = '' ): mixed {
		if ( 'preconnect' !== $relation || ! is_array( $urls ) || ! $this->prints_tag() || Options::TAG_DIRECT !== $this->mode() ) {
			return $urls;
		}
		$urls[] = self::origin_of( $this->src() );
		return $urls;
	}

	/**
	 * Builds the source once per request.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function source(): array {
		if ( null === $this->source ) {
			$options  = $this->plugin->options();
			$contract = $options->contract();
			$settings = $options->all();
			$key      = (string) $settings['site_key'];
			if ( null === $contract || ! $options->is_configured() ) {
				$this->source = array( '', '' );
			} else {
				$mode         = $options->effective_tag_source();
				$proxy        = Options::TAG_PROXY === $mode ? ( $this->proxy_url )( $key ) : '';
				$this->source = self::build_src( $mode, (string) $settings['engine_url'], self::origin_of( ( $this->home_url )() ), $contract->script_path, $key, $proxy );
			}
		}
		return $this->source;
	}

	/**
	 * Builds the tag's `src` for a tag source.
	 *
	 * @param string $mode          Requested tag source, one of the `Options::TAG_*` constants.
	 * @param string $engine_origin Engine origin.
	 * @param string $site_origin   The site's own origin.
	 * @param string $script_path   Script path from discovery.
	 * @param string $site_key      Client site key.
	 * @param string $proxy_url     Script URL of the proxy module, empty when there is none.
	 * @return array{0: string, 1: string} The `src` and the source in use; two empty strings when no `src` can be built.
	 */
	public static function build_src( string $mode, string $engine_origin, string $site_origin, string $script_path, string $site_key, string $proxy_url = '' ): array {
		if ( ! Limits::is_site_key( $site_key ) || ! str_starts_with( $script_path, '/' ) ) {
			return array( '', '' );
		}
		if ( Options::TAG_PROXY === $mode && '' !== $site_origin && self::is_same_origin_url( $proxy_url, $site_origin ) ) {
			return array( $proxy_url . ( str_contains( $proxy_url, '?' ) ? '&' : '?' ) . 'k=' . $site_key, Options::TAG_PROXY );
		}
		if ( Options::TAG_EDGE === $mode && '' !== $site_origin ) {
			return array( $site_origin . $script_path . '?k=' . $site_key, Options::TAG_EDGE );
		}
		if ( '' === $engine_origin ) {
			return array( '', '' );
		}
		return array( $engine_origin . $script_path . '?k=' . $site_key, Options::TAG_DIRECT );
	}

	/**
	 * The origin of a URL: lowercase scheme and host, port only when it is not the default one.
	 *
	 * @param string $url Absolute `http` or `https` URL.
	 * @return string Empty when the URL has no such origin.
	 */
	public static function origin_of( string $url ): string {
		$parts = parse_url( trim( $url ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress in unit tests.
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		if ( ( 'http' !== $scheme && 'https' !== $scheme ) || '' === $host || 1 === preg_match( '/[^a-z0-9.\-\[\]:]/', $host ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( 0 === $port || ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
			return $scheme . '://' . $host;
		}
		return $scheme . '://' . $host . ':' . $port;
	}

	/**
	 * Whether a URL is an absolute URL with a path on the given origin, without a fragment and without characters
	 * that would need escaping in an attribute.
	 *
	 * @param string $url    Candidate.
	 * @param string $origin Origin from origin_of().
	 * @return bool
	 */
	private static function is_same_origin_url( string $url, string $origin ): bool {
		if ( '' === $url || str_contains( $url, '#' ) || 1 === preg_match( '/[\s"\'<>\\\\]/', $url ) ) {
			return false;
		}
		return self::origin_of( $url ) === $origin && str_starts_with( substr( $url, strlen( $origin ) ), '/' ) && str_starts_with( strtolower( $url ), $origin );
	}
}
