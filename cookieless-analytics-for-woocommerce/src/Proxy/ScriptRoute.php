<?php
/**
 * The page script, served from the site's own origin.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;

/**
 * Serves the engine's page script from a REST route of the site, so the script's origin is the site and it posts
 * its events to the site's origin root (EventRoute). A REST path is used because many web servers answer unknown
 * `.js` paths without reaching PHP.
 *
 * - The body is the engine's own answer to `GET scriptPath`, byte for byte: only a 200 with a JavaScript content
 *   type and at most MAX_BYTES is taken. It is stored with its SHA-256 and the URL it came from; a stored copy
 *   whose hash or source does not match is never served (a damaged cache or a changed engine URL).
 * - Fresh for one hour, then refreshed with `If-None-Match`; a 304 keeps the copy. While the engine cannot be
 *   reached, the last good copy is served for up to a day with a shorter cache lifetime. At most one refresh per
 *   LOCK_TTL seconds is attempted while a copy exists.
 * - Answered with the engine's `ETag` (or one derived from the hash), `Cache-Control: public, max-age=3600` and
 *   a 304 on a matching `If-None-Match`. Nothing in it depends on the visitor, so page caches and CDNs may keep it.
 */
final class ScriptRoute {

	/** REST namespace and route; free of the words content blockers match. */
	public const REST_NAMESPACE = 'cawp/v1';
	public const REST_ROUTE     = '/s';

	/** State keys. */
	public const CACHE_KEY = 'script';
	public const LOCK_KEY  = 'script_lock';

	/** Seconds a copy is fresh. */
	public const FRESH = 3600;

	/** Seconds a copy is kept for stale serving. */
	public const KEEP = 86400;

	/** Browser cache lifetime of a stale copy. */
	public const STALE_MAX_AGE = 300;

	/** Seconds between refresh attempts while a copy exists. */
	public const LOCK_TTL = 30;

	/** Largest script body taken. */
	public const MAX_BYTES = 131072;

	/** Timeout of the fetch in seconds. */
	public const TIMEOUT = 5;

	/**
	 * Settings.
	 *
	 * @var ProxyConfig
	 */
	private ProxyConfig $config;

	/**
	 * HTTP client for the engine origin.
	 *
	 * @var Http
	 */
	private Http $http;

	/**
	 * Cache storage.
	 *
	 * @var StateStore
	 */
	private StateStore $store;

	/**
	 * Current time in seconds.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $now;

	/**
	 * Constructor.
	 *
	 * @param ProxyConfig $config Settings.
	 * @param Http        $http   HTTP client.
	 * @param StateStore  $store  Cache storage.
	 * @param \Closure    $now    Current time `fn(): int`.
	 */
	public function __construct( ProxyConfig $config, Http $http, StateStore $store, \Closure $now ) {
		$this->config = $config;
		$this->http   = $http;
		$this->store  = $store;
		$this->now    = $now;
	}

	/**
	 * Answers a script request.
	 *
	 * @param string $if_none_match The request's `If-None-Match`.
	 * @return ProxyResponse
	 */
	public function serve( string $if_none_match ): ProxyResponse {
		if ( ! $this->config->active() ) {
			return new ProxyResponse( 404, array( 'Cache-Control' => 'no-store' ), '', 'not_active' );
		}
		$now   = ( $this->now )();
		$entry = $this->cached();
		$stale = false;
		if ( null === $entry || $now - $entry['at'] >= self::FRESH ) {
			$fresh = null;
			if ( null === $entry || null === $this->store->get( self::LOCK_KEY ) ) {
				$this->store->set( self::LOCK_KEY, $now, self::LOCK_TTL );
				$fresh = $this->refresh( $entry, $now );
			}
			if ( null !== $fresh ) {
				$entry = $fresh;
			} elseif ( null !== $entry ) {
				$stale = true;
			} else {
				return new ProxyResponse(
					503,
					array(
						'Cache-Control' => 'no-store',
						'Retry-After'   => '60',
					),
					'',
					'unavailable'
				);
			}
		}
		$etag    = self::etag_for( $entry );
		$max_age = $stale ? self::STALE_MAX_AGE : max( 60, self::FRESH - ( $now - $entry['at'] ) );
		$headers = array(
			'Content-Type'           => 'text/javascript; charset=utf-8',
			'Cache-Control'          => 'public, max-age=' . $max_age,
			'Expires'                => gmdate( 'D, d M Y H:i:s', $now + $max_age ) . ' GMT',
			'ETag'                   => $etag,
			'X-Content-Type-Options' => 'nosniff',
		);
		if ( self::etag_matches( $if_none_match, $etag ) ) {
			return new ProxyResponse( 304, $headers, '', $stale ? 'stale_not_modified' : 'not_modified' );
		}
		return new ProxyResponse( 200, $headers, $entry['b'], $stale ? 'stale' : 'served' );
	}

	/**
	 * The stored copy, when its hash and source still match.
	 *
	 * @return array{b: string, e: string, h: string, at: int, src: string}|null
	 */
	public function cached(): ?array {
		$entry = $this->store->get( self::CACHE_KEY );
		if ( ! is_array( $entry ) || ! is_string( $entry['b'] ?? null ) || ! is_string( $entry['h'] ?? null ) || ! is_int( $entry['at'] ?? null ) ) {
			return null;
		}
		if ( ( $entry['src'] ?? null ) !== $this->source() || '' === $entry['b'] || strlen( $entry['b'] ) > self::MAX_BYTES ) {
			return null;
		}
		if ( ! hash_equals( $entry['h'], hash( 'sha256', $entry['b'] ) ) ) {
			return null;
		}
		return array(
			'b'   => $entry['b'],
			'e'   => is_string( $entry['e'] ?? null ) ? $entry['e'] : '',
			'h'   => $entry['h'],
			'at'  => $entry['at'],
			'src' => $entry['src'],
		);
	}

	/**
	 * Fetches the script from the engine and stores it.
	 *
	 * @param array{b: string, e: string, h: string, at: int, src: string}|null $entry Current copy.
	 * @param int                                                               $now   Current time.
	 * @return array{b: string, e: string, h: string, at: int, src: string}|null The new copy, null on failure.
	 */
	private function refresh( ?array $entry, int $now ): ?array {
		$headers = array( 'Accept' => 'text/javascript, application/javascript;q=0.9, */*;q=0.1' );
		if ( null !== $entry && '' !== $entry['e'] ) {
			$headers['If-None-Match'] = $entry['e'];
		}
		$response = $this->http->get( $this->config->engine_origin, $this->config->script_path, $headers, self::TIMEOUT );
		if ( null !== $entry && '' === $response->error && 304 === $response->status ) {
			$entry['at'] = $now;
			$this->store->set( self::CACHE_KEY, $entry, self::KEEP );
			return $entry;
		}
		if ( ! self::acceptable( $response ) ) {
			return null;
		}
		$etag  = trim( $response->header( 'etag' ) );
		$fresh = array(
			'b'   => $response->body,
			'e'   => self::valid_etag( $etag ) ? $etag : '',
			'h'   => hash( 'sha256', $response->body ),
			'at'  => $now,
			'src' => $this->source(),
		);
		$this->store->set( self::CACHE_KEY, $fresh, self::KEEP );
		return $fresh;
	}

	/**
	 * Whether an answer is a script the route may serve.
	 *
	 * @param HttpResponse $response Engine answer.
	 * @return bool
	 */
	public static function acceptable( HttpResponse $response ): bool {
		if ( '' !== $response->error || 200 !== $response->status ) {
			return false;
		}
		$type = strtolower( $response->header( 'content-type' ) );
		if ( 1 !== preg_match( '#^(text|application)/(javascript|ecmascript|x-javascript)\s*(;|$)#', $type ) ) {
			return false;
		}
		return '' !== $response->body && strlen( $response->body ) <= self::MAX_BYTES;
	}

	/**
	 * The ETag of a copy: the engine's, or one derived from the hash.
	 *
	 * @param array{e: string, h: string} $entry Copy.
	 * @return string
	 */
	public static function etag_for( array $entry ): string {
		return self::valid_etag( $entry['e'] ) ? $entry['e'] : '"' . substr( $entry['h'], 0, 27 ) . '"';
	}

	/**
	 * Whether `If-None-Match` names an ETag.
	 *
	 * @param string $header Request header.
	 * @param string $etag   Current ETag.
	 * @return bool
	 */
	public static function etag_matches( string $header, string $etag ): bool {
		if ( '' === trim( $header ) ) {
			return false;
		}
		$weak = static fn( string $tag ): string => str_starts_with( $tag, 'W/' ) ? substr( $tag, 2 ) : $tag;
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( '*' === $candidate || $weak( $candidate ) === $weak( $etag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a value is a well formed entity tag.
	 *
	 * @param string $etag Candidate.
	 * @return bool
	 */
	private static function valid_etag( string $etag ): bool {
		return 1 === preg_match( '/^(W\/)?"[\x21\x23-\x7E]{1,128}"$/D', $etag );
	}

	/**
	 * Where the copy comes from.
	 *
	 * @return string
	 */
	private function source(): string {
		return $this->config->engine_origin . $this->config->script_path;
	}
}
