<?php
/**
 * The engine's public integration contract: routes, headers and the discovery answer.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Engine;

/**
 * Constants of the engine contract (`src/contract.ts`) and a validated discovery answer
 * (`GET /_emdash/api/plugins/cookieless-analytics/contract`).
 *
 * The answer holds `v`, `pluginId`, `collectPath`, `scriptPath`, `namespace` and, from engine 1.4.0, `proxy: true`.
 * A missing or non-true `proxy` means the install has no proxy mode. A value the engine itself would never answer
 * (a foreign plugin id, an unsafe path, an invalid namespace) makes the whole answer invalid instead of falling
 * back to a default, because a wrong path would send every page view to the wrong place.
 */
final class Contract {

	public const PLUGIN_ID        = 'cookieless-analytics';
	public const CONTRACT_VERSION = 1;

	/** Base path of every engine route. */
	public const API_BASE = '/_emdash/api/plugins/cookieless-analytics/';

	public const DISCOVERY_PATH    = self::API_BASE . 'contract';
	public const PROXY_CHECK_PATH  = self::API_BASE . 'proxy/check';
	public const AGENT_EVENTS_PATH = self::API_BASE . 'agent/v1/events';
	public const AGENT_OPENAPI     = self::API_BASE . 'agent/v1/openapi.json';

	/** Header of the keyed endpoint (scope `write:events`). */
	public const HEADER_API_KEY = 'X-Api-Key';

	/** Header that carries a site's proxy secret on proxied posts and on the proxy check. */
	public const HEADER_PROXY_KEY = 'X-EC-Proxy-Key';

	/** The visitor's address on a proxied post; required, the engine never falls back. */
	public const HEADER_CLIENT_IP = 'X-EC-Client-IP';

	/** The visitor's country on a proxied post; optional. */
	public const HEADER_COUNTRY = 'X-EC-Country';

	public const DEFAULT_SCRIPT_PATH  = '/_/e.js';
	public const DEFAULT_COLLECT_PATH = '/_/e';

	/** Result of the proxy check: the secret belongs to the site key. */
	public const PROXY_CHECK_OK = 'ok';

	/** Result of the proxy check: unknown site key, no secret set or a wrong secret; the engine does not say which. */
	public const PROXY_CHECK_DENIED = 'denied';

	/** Result of the proxy check: an answer that is not one of the two documented ones (old engine, error page). */
	public const PROXY_CHECK_UNEXPECTED = 'unexpected';

	private const PATH_RE           = '/^\/[A-Za-z0-9._~\-\/]{1,63}$/D';
	private const RESERVED_PREFIXES = array( '/_emdash', '/_astro', '/_image' );

	/**
	 * Path of the event route at the engine origin (and at the site's origin root in proxy mode).
	 *
	 * @var string
	 */
	public readonly string $collect_path;

	/**
	 * Path of the page script.
	 *
	 * @var string
	 */
	public readonly string $script_path;

	/**
	 * Namespace of the window API.
	 *
	 * @var string
	 */
	public readonly string $namespace;

	/**
	 * Whether the install has the proxy mode (`proxy: true` in discovery).
	 *
	 * @var bool
	 */
	public readonly bool $proxy;

	/**
	 * Constructor; use parse() or from_array() for untrusted input.
	 *
	 * @param string $collect_path Event path.
	 * @param string $script_path  Script path.
	 * @param string $name_space   Namespace.
	 * @param bool   $proxy        Proxy capability.
	 */
	private function __construct( string $collect_path, string $script_path, string $name_space, bool $proxy ) {
		$this->collect_path = $collect_path;
		$this->script_path  = $script_path;
		$this->namespace    = $name_space;
		$this->proxy        = $proxy;
	}

	/**
	 * Parses the body of a discovery answer.
	 *
	 * @param string $body Response body.
	 * @return array{0: self|null, 1: string} The contract and an empty error, or null and an error code:
	 *                                        `not_json`, `wrong_plugin`, `wrong_version`, `bad_collect_path`,
	 *                                        `bad_script_path`, `bad_namespace`.
	 */
	public static function parse( string $body ): array {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			return array( null, 'not_json' );
		}
		if ( ( $data['pluginId'] ?? null ) !== self::PLUGIN_ID ) {
			return array( null, 'wrong_plugin' );
		}
		if ( ( $data['v'] ?? null ) !== self::CONTRACT_VERSION ) {
			return array( null, 'wrong_version' );
		}
		return self::validate( $data['collectPath'] ?? null, $data['scriptPath'] ?? null, $data['namespace'] ?? null, $data['proxy'] ?? null );
	}

	/**
	 * Rebuilds a contract from the array to_array() stored, validating it again.
	 *
	 * @param array<string, mixed> $data Stored array.
	 * @return self|null Null when the stored data is not a valid contract.
	 */
	public static function from_array( array $data ): ?self {
		$result = self::validate( $data['collect_path'] ?? null, $data['script_path'] ?? null, $data['namespace'] ?? null, $data['proxy'] ?? null );
		return $result[0];
	}

	/**
	 * Array form for storage.
	 *
	 * @return array{collect_path: string, script_path: string, namespace: string, proxy: bool}
	 */
	public function to_array(): array {
		return array(
			'collect_path' => $this->collect_path,
			'script_path'  => $this->script_path,
			'namespace'    => $this->namespace,
			'proxy'        => $this->proxy,
		);
	}

	/**
	 * Names derived from the namespace.
	 *
	 * @return Names
	 */
	public function names(): Names {
		return new Names( $this->namespace );
	}

	/**
	 * Whether the install has the proxy mode. Older engines lack the field, which means no.
	 *
	 * @return bool
	 */
	public function supports_proxy(): bool {
		return $this->proxy;
	}

	/**
	 * Whether a path is one the engine would keep for `collectPath` or `scriptPath` (`normalizePublicPath`).
	 *
	 * @param mixed $path Candidate.
	 * @return bool
	 */
	public static function is_public_path( mixed $path ): bool {
		if ( ! is_string( $path ) || 1 !== preg_match( self::PATH_RE, $path ) ) {
			return false;
		}
		if ( str_contains( $path, '//' ) || str_contains( $path, '/../' ) || str_ends_with( $path, '/..' ) ) {
			return false;
		}
		$lower = strtolower( $path );
		foreach ( self::RESERVED_PREFIXES as $prefix ) {
			if ( str_starts_with( $lower, $prefix ) ) {
				return false;
			}
		}
		return Names::is_neutral( $path );
	}

	/**
	 * Reads the answer of `GET .../proxy/check?k=<site key>` sent with `X-EC-Proxy-Key`.
	 *
	 * @param int    $status HTTP status, 0 for a transport error.
	 * @param string $body   Response body.
	 * @return string One of the PROXY_CHECK_* constants.
	 */
	public static function proxy_check_result( int $status, string $body ): string {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ( $data['v'] ?? null ) !== self::CONTRACT_VERSION || ! is_bool( $data['ok'] ?? null ) ) {
			return self::PROXY_CHECK_UNEXPECTED;
		}
		if ( 200 === $status && true === $data['ok'] ) {
			return self::PROXY_CHECK_OK;
		}
		if ( 403 === $status && false === $data['ok'] ) {
			return self::PROXY_CHECK_DENIED;
		}
		return self::PROXY_CHECK_UNEXPECTED;
	}

	/**
	 * Path and query of the proxy check for a client site key.
	 *
	 * @param string $site_key Client site key.
	 * @return string Empty when the key is not a site key.
	 */
	public static function proxy_check_path( string $site_key ): string {
		return Limits::is_site_key( $site_key ) ? self::PROXY_CHECK_PATH . '?k=' . $site_key : '';
	}

	/**
	 * Validates the four fields.
	 *
	 * @param mixed $collect_path Event path.
	 * @param mixed $script_path  Script path.
	 * @param mixed $name_space   Namespace.
	 * @param mixed $proxy        Proxy capability; only `true` counts.
	 * @return array{0: self|null, 1: string}
	 */
	private static function validate( mixed $collect_path, mixed $script_path, mixed $name_space, mixed $proxy ): array {
		if ( ! self::is_public_path( $collect_path ) ) {
			return array( null, 'bad_collect_path' );
		}
		if ( ! self::is_public_path( $script_path ) ) {
			return array( null, 'bad_script_path' );
		}
		if ( ! is_string( $name_space ) || ! Names::is_namespace( $name_space ) ) {
			return array( null, 'bad_namespace' );
		}
		return array( new self( $collect_path, $script_path, $name_space, true === $proxy ), '' );
	}
}
