<?php
/**
 * Proxy settings of one request.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\Origin;

/**
 * Everything the proxy routes need, read once from the options and the home URL.
 *
 * The forwarding target is fixed here: the stored engine origin (validated again) plus the discovered
 * `collectPath`, and the script path for the script route. Nothing of a visitor's request ever changes it. The
 * proxy is `active` only when:
 *
 * - the settings choose it and Options::effective_tag_source() confirms it (discovery reported `proxy: true`, a
 *   readable proxy secret, a passed proxy check for the current site key);
 * - the site lives at the root of its origin, because the page script always posts to `collectPath` at the origin
 *   root (gap A3; a subdirectory install never receives that path);
 * - the engine origin is not the site's own origin, which would make the proxy post to itself.
 *
 * The secret is only readable through secret() and is hidden from var_dump() and print_r().
 */
final class ProxyConfig {

	/** Why the proxy is not active. */
	public const ACTIVE       = '';
	public const NOT_CHOSEN   = 'not_chosen';
	public const NOT_READY    = 'not_ready';
	public const SUBDIRECTORY = 'subdirectory';
	public const SELF_TARGET  = 'self_target';
	public const NO_SITE      = 'no_site';

	/**
	 * Why the proxy is not active, empty when it is.
	 *
	 * @var string
	 */
	public readonly string $reason;

	/**
	 * Whether the settings choose the proxy (whether or not it is in effect).
	 *
	 * @var bool
	 */
	public readonly bool $chosen;

	/**
	 * Engine origin.
	 *
	 * @var string
	 */
	public readonly string $engine_origin;

	/**
	 * Event path, at the engine origin and at the site's origin root.
	 *
	 * @var string
	 */
	public readonly string $collect_path;

	/**
	 * Script path at the engine origin.
	 *
	 * @var string
	 */
	public readonly string $script_path;

	/**
	 * Client site key.
	 *
	 * @var string
	 */
	public readonly string $site_key;

	/**
	 * The site's own origin as browsers send it in `Origin` (scheme, host, port of the home URL).
	 *
	 * @var string
	 */
	public readonly string $site_origin;

	/**
	 * The fixed `https` origin sent to the engine: the home URL's host (and a port other than 80 or 443).
	 *
	 * @var string
	 */
	public readonly string $forward_origin;

	/**
	 * Path of the home URL, `/` for a root install.
	 *
	 * @var string
	 */
	public readonly string $home_path;

	/**
	 * Trusted address header, lowercase, empty for none.
	 *
	 * @var string
	 */
	public readonly string $ip_header;

	/**
	 * Trusted proxy ranges.
	 *
	 * @var list<string>
	 */
	public readonly array $trusted_ranges;

	/**
	 * Trusted country header, lowercase, empty for none.
	 *
	 * @var string
	 */
	public readonly string $country_header;

	/**
	 * Proxy secret.
	 *
	 * @var string
	 */
	private string $secret;

	/**
	 * Constructor; use from_options().
	 *
	 * @param array<string, mixed> $v Values.
	 */
	private function __construct( array $v ) {
		$this->reason         = (string) $v['reason'];
		$this->chosen         = (bool) $v['chosen'];
		$this->engine_origin  = (string) $v['engine_origin'];
		$this->collect_path   = (string) $v['collect_path'];
		$this->script_path    = (string) $v['script_path'];
		$this->site_key       = (string) $v['site_key'];
		$this->site_origin    = (string) $v['site_origin'];
		$this->forward_origin = (string) $v['forward_origin'];
		$this->home_path      = (string) $v['home_path'];
		$this->ip_header      = (string) $v['ip_header'];
		$this->trusted_ranges = array_values( array_filter( (array) $v['trusted_ranges'], 'is_string' ) );
		$this->country_header = (string) $v['country_header'];
		$this->secret         = (string) $v['secret'];
	}

	/**
	 * Reads the configuration.
	 *
	 * @param Options $options     Settings and secrets.
	 * @param string  $home_url    The site's home URL.
	 * @param bool    $allow_local Whether local engine origins are allowed (environment type `local`).
	 * @return self
	 */
	public static function from_options( Options $options, string $home_url, bool $allow_local ): self {
		$settings = $options->all();
		$contract = $options->contract();
		$home     = self::split_home( $home_url );
		$chosen   = Options::TAG_PROXY === $settings['tag_source'];
		$engine   = (string) $settings['engine_url'];
		$v        = array(
			'reason'         => self::ACTIVE,
			'chosen'         => $chosen,
			'engine_origin'  => $engine,
			'collect_path'   => null === $contract ? '' : $contract->collect_path,
			'script_path'    => null === $contract ? '' : $contract->script_path,
			'site_key'       => (string) $settings['site_key'],
			'site_origin'    => $home['origin'],
			'forward_origin' => $home['forward'],
			'home_path'      => $home['path'],
			'ip_header'      => (string) $settings['proxy_ip_header'],
			'trusted_ranges' => (array) $settings['proxy_trusted_ranges'],
			'country_header' => (string) $settings['proxy_country_header'],
			'secret'         => '',
		);
		if ( ! $chosen ) {
			$v['reason'] = self::NOT_CHOSEN;
		} elseif ( '' === $home['origin'] ) {
			$v['reason'] = self::NO_SITE;
		} elseif ( '/' !== $home['path'] ) {
			$v['reason'] = self::SUBDIRECTORY;
		} elseif ( Options::TAG_PROXY !== $options->effective_tag_source() || null === $contract || ! Origin::is_valid( $engine, $allow_local ) || ! Limits::is_site_key( $v['site_key'] ) ) {
			$v['reason'] = self::NOT_READY;
		} elseif ( self::same_host( $engine, $home['origin'] ) ) {
			$v['reason'] = self::SELF_TARGET;
		} else {
			$v['secret'] = $options->proxy_secret();
			if ( '' === $v['secret'] ) {
				$v['reason'] = self::NOT_READY;
			}
		}
		return new self( $v );
	}

	/**
	 * Whether the proxy forwards posts and serves the script.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return self::ACTIVE === $this->reason;
	}

	/**
	 * The proxy secret for `X-EC-Proxy-Key`; empty while not active. Never print or log it.
	 *
	 * @return string
	 */
	public function secret(): string {
		return $this->active() ? $this->secret : '';
	}

	/**
	 * Hides the secret from var_dump().
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		$out = get_object_vars( $this );
		unset( $out['secret'] );
		return $out;
	}

	/**
	 * Origin, `https` origin and path of the home URL.
	 *
	 * @param string $url Home URL.
	 * @return array{origin: string, forward: string, path: string} Empty strings when the URL has no origin.
	 */
	public static function split_home( string $url ): array {
		$parts = parse_url( trim( $url ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helper, runs without WordPress in unit tests.
		$none  = array(
			'origin'  => '',
			'forward' => '',
			'path'    => '',
		);
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $none;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		if ( ( 'http' !== $scheme && 'https' !== $scheme ) || 1 !== preg_match( '/^(?:[a-z0-9.-]{1,253}|\[[0-9a-f:.]{2,45}\])$/D', $host ) ) {
			return $none;
		}
		$port    = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$default = 0 === $port || ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port );
		$path    = '/' . trim( (string) ( $parts['path'] ?? '' ), '/' );
		return array(
			'origin'  => $scheme . '://' . $host . ( $default ? '' : ':' . $port ),
			'forward' => 'https://' . $host . ( 0 === $port || 443 === $port || 80 === $port ? '' : ':' . $port ),
			'path'    => '/' === $path ? '/' : $path . '/',
		);
	}

	/**
	 * Whether two origins name the same host and port, whatever the scheme.
	 *
	 * @param string $a Origin.
	 * @param string $b Origin.
	 * @return bool
	 */
	private static function same_host( string $a, string $b ): bool {
		$strip = static fn( string $o ): string => (string) preg_replace( '#^https?://#', '', strtolower( $o ) );
		return $strip( $a ) === $strip( $b );
	}
}
