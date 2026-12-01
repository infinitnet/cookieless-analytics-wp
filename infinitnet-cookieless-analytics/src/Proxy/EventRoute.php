<?php
/**
 * The proxied event path.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Support\Transport;

/**
 * Answers `POST collectPath` at the site's origin root and forwards the browser's post to the engine (engine 1.4.0,
 * `docs/client-sites.md` section 4a).
 *
 * Accepted: `POST` with a body of at most 8,192 bytes (the engine's limit) that is a JSON object with `v: 1`, `t`
 * one of `pv`, `en`, `ev` and `k` equal to the configured client site key, a visitor user agent, an `Origin` (when
 * sent) equal to the site's own origin and a `Sec-Fetch-Site` (when sent) of `same-origin`. Anything else gets
 * 204 and is not forwarded, so the answer tells a caller nothing.
 *
 * Forwarded, to the fixed target (engine origin plus `collectPath`, no redirects): the body rebuilt from its checked
 * fields (EventBody) and exactly these headers, built from scratch:
 *
 * - `Content-Type: text/plain`, `Origin` set to the site's `https` origin,
 * - `X-EC-Proxy-Key` (the site's proxy secret), `X-EC-Client-IP` (ClientAddress::derive()), and `X-EC-Country`
 *   only from the configured edge header of a trusted proxy,
 * - `User-Agent`, and `Accept-Language`, `Sec-GPC`, `DNT`, `Sec-CH-UA-Mobile`, `Sec-CH-UA-Platform` in the form the
 *   engine reads (header_value()).
 *
 * Never forwarded: cookies, `Authorization`, `Referer`, `X-Forwarded-*`, `X-Api-Key`, or any `X-EC-*` header a
 * browser sent. A post that arrives with `X-EC-Proxy-Key` or `X-EC-Client-IP` is another proxy (or this one, in a
 * loop) and is dropped.
 *
 * Limits: a token bucket per visitor (keyed by an HMAC of the address under a daily key, the address itself is
 * never stored) whose refusal is a silent 204, and one per site whose refusal is 503 with `Retry-After`. A circuit
 * breaker stops forwarding while the engine keeps failing; while it is open the browser gets 204, so the page
 * script neither retries nor waits.
 *
 * Answers of the engine: 2xx gives 204; 503 passes through with its `Retry-After` (or without, which tells the
 * page script not to send again); 403 (a foreign origin, the site's host is not registered) and any other answer
 * give 204; a timeout, a network failure or a 5xx give 503 with `Retry-After: 5`. Every failure counts toward the
 * breaker. Page views and events are forwarded before the answer; engagement updates are answered first and
 * forwarded after the response was flushed.
 */
final class EventRoute {

	/** Event types of the page script. */
	public const TYPES = array( 'pv', 'en', 'ev' );

	/** Visitor headers forwarded when they have the form the engine reads, with their spelling toward the engine. */
	public const PASS_HEADERS = array(
		'accept-language'    => 'Accept-Language',
		'sec-gpc'            => 'Sec-GPC',
		'dnt'                => 'DNT',
		'sec-ch-ua-mobile'   => 'Sec-CH-UA-Mobile',
		'sec-ch-ua-platform' => 'Sec-CH-UA-Platform',
	);

	/** Longest visitor header value forwarded. */
	public const MAX_HEADER = 1024;

	/** Timeout of a forward in seconds. */
	public const TIMEOUT = 3;

	/** `Retry-After` sent when the engine did not answer. */
	public const RETRY_AFTER = 5;

	/** Default limits; the filter `cawp_proxy_limits` may change them within bounds. */
	public const LIMITS = array(
		'visitor_burst' => 20,
		'visitor_rate'  => 0.5,
		'site_burst'    => 300,
		'site_rate'     => 20.0,
	);

	/** Outcome codes. */
	public const FORWARDED      = 'forwarded';
	public const DEFERRED       = 'deferred';
	public const PREFLIGHT      = 'preflight';
	public const NOT_ACTIVE     = 'not_active';
	public const BAD_METHOD     = 'bad_method';
	public const LOOP           = 'loop';
	public const FOREIGN_ORIGIN = 'foreign_origin';
	public const CROSS_SITE     = 'cross_site';
	public const TOO_LARGE      = 'too_large';
	public const INVALID_BODY   = 'invalid_body';
	public const WRONG_KEY      = 'wrong_key';
	public const NO_AGENT       = 'no_agent';
	public const NO_ADDRESS     = 'no_address';
	public const VISITOR_RATE   = 'visitor_rate';
	public const SITE_RATE      = 'site_rate';
	public const BREAKER_OPEN   = 'breaker_open';
	public const ENGINE_BUSY    = 'engine_busy';
	public const ENGINE_REFUSED = 'engine_refused';
	public const ENGINE_ERROR   = 'engine_error';
	public const ENGINE_DOWN    = 'engine_down';

	/** Outcomes kept for the admin note (the last one, at most once per NOTE_EVERY seconds). */
	public const NOTED = array( self::NO_ADDRESS, self::ENGINE_REFUSED, self::ENGINE_DOWN, self::ENGINE_ERROR, self::BREAKER_OPEN );

	/** Seconds between two writes of the same note. */
	public const NOTE_EVERY = 300;

	/** Storage key of the note. */
	public const NOTE_KEY = 'note';

	/** Storage key of the breaker. */
	public const BREAKER_KEY = 'brk';

	/** Storage key of the site bucket. */
	public const SITE_KEY = 'site';

	/**
	 * Settings of this request.
	 *
	 * @var ProxyConfig
	 */
	private ProxyConfig $config;

	/**
	 * Network boundary.
	 *
	 * @var Transport
	 */
	private Transport $transport;

	/**
	 * Rate limit, breaker and note storage.
	 *
	 * @var StateStore
	 */
	private StateStore $store;

	/**
	 * Current time in seconds, with fractions.
	 *
	 * @var \Closure(): float
	 */
	private \Closure $now;

	/**
	 * Key of the visitor HMAC for a day number.
	 *
	 * @var \Closure(int): string
	 */
	private \Closure $day_key;

	/**
	 * Limits.
	 *
	 * @var array{visitor_burst: float, visitor_rate: float, site_burst: float, site_rate: float}
	 */
	private array $limits;

	/**
	 * Breaker logic.
	 *
	 * @var Breaker
	 */
	private Breaker $breaker;

	/**
	 * Constructor.
	 *
	 * @param ProxyConfig          $config    Settings of this request.
	 * @param Transport            $transport Network boundary.
	 * @param StateStore           $store     State storage.
	 * @param \Closure             $now       Current time in seconds (float).
	 * @param \Closure             $day_key   Secret for the visitor HMAC of a day number: `fn( int $day ): string`.
	 * @param array<string, mixed> $limits    Limits, merged over LIMITS.
	 */
	public function __construct( ProxyConfig $config, Transport $transport, StateStore $store, \Closure $now, \Closure $day_key, array $limits = array() ) {
		$this->config    = $config;
		$this->transport = $transport;
		$this->store     = $store;
		$this->now       = $now;
		$this->day_key   = $day_key;
		$this->limits    = self::clean_limits( $limits );
		$this->breaker   = new Breaker();
	}

	/**
	 * Bounds the limits: a filter can loosen or tighten them but never switch them off.
	 *
	 * @param array<string, mixed> $limits Requested limits.
	 * @return array{visitor_burst: float, visitor_rate: float, site_burst: float, site_rate: float}
	 */
	public static function clean_limits( array $limits ): array {
		$pick = static function ( string $key, float $min, float $max ) use ( $limits ): float {
			$value = $limits[ $key ] ?? self::LIMITS[ $key ];
			return is_numeric( $value ) ? max( $min, min( $max, (float) $value ) ) : (float) self::LIMITS[ $key ];
		};
		return array(
			'visitor_burst' => $pick( 'visitor_burst', 1, 200 ),
			'visitor_rate'  => $pick( 'visitor_rate', 0.01, 10 ),
			'site_burst'    => $pick( 'site_burst', 1, 5000 ),
			'site_rate'     => $pick( 'site_rate', 0.1, 200 ),
		);
	}

	/**
	 * Handles one request to the event path.
	 *
	 * @param ProxyRequest $request Browser request.
	 * @return array{0: ProxyResponse, 1: \Closure|null} The answer, and work to run after it was sent.
	 */
	public function handle( ProxyRequest $request ): array {
		if ( 'OPTIONS' === $request->method ) {
			return array( $this->preflight(), null );
		}
		if ( 'POST' !== $request->method ) {
			return $this->drop( self::BAD_METHOD );
		}
		if ( $request->has( Contract::HEADER_PROXY_KEY ) || $request->has( Contract::HEADER_CLIENT_IP ) ) {
			return $this->drop( self::LOOP );
		}
		if ( ! $this->config->active() ) {
			return $this->drop( self::NOT_ACTIVE );
		}
		if ( $request->has( 'origin' ) && $request->header( 'origin' ) !== $this->config->site_origin ) {
			return $this->drop( self::FOREIGN_ORIGIN );
		}
		if ( $request->has( 'sec-fetch-site' ) && 'same-origin' !== $request->header( 'sec-fetch-site' ) ) {
			return $this->drop( self::CROSS_SITE );
		}
		$length = $request->header( 'content-length' );
		if ( '' !== $length && ( 1 !== preg_match( '/^\d{1,10}$/D', $length ) || (int) $length > Limits::PROXY_BODY_MAX ) ) {
			return $this->drop( self::TOO_LARGE );
		}
		$body = $request->body( Limits::PROXY_BODY_MAX + 1 );
		if ( strlen( $body ) > Limits::PROXY_BODY_MAX ) {
			return $this->drop( self::TOO_LARGE );
		}
		$type = self::event_type( $body, $this->config->site_key );
		if ( '' === $type ) {
			return $this->drop( self::INVALID_BODY );
		}
		if ( 'wrong_key' === $type ) {
			return $this->drop( self::WRONG_KEY );
		}
		$body = EventBody::clean( $body, $this->config->site_key );
		if ( null === $body ) {
			return $this->drop( self::INVALID_BODY );
		}
		$agent = $request->header( 'user-agent' );
		if ( '' === trim( $agent ) || ! self::header_ok( $agent ) ) {
			return $this->drop( self::NO_AGENT );
		}
		$address = ClientAddress::derive( $request->remote, $request->headers, $this->config->ip_header, $this->config->trusted_ranges );
		if ( '' === $address['ip'] ) {
			return $this->drop( self::NO_ADDRESS );
		}

		$now                     = ( $this->now )();
		list( $allowed, $state ) = $this->breaker->allow( $this->store->get( self::BREAKER_KEY ), $now );
		if ( ! $allowed ) {
			return $this->drop( self::BREAKER_OPEN );
		}
		if ( ! $this->take_visitor( $address['ip'], $now ) ) {
			return $this->drop( self::VISITOR_RATE );
		}
		$wait = $this->take_site( $now );
		if ( $wait > 0 ) {
			return array( $this->answer( 503, self::SITE_RATE, $wait ), null );
		}
		if ( $this->breaker->is_open( $state ) ) {
			// This post is the probe of a half open circuit: hold the others.
			$this->store->set( self::BREAKER_KEY, $state, Breaker::MAX_OPEN * 2 );
		}

		$headers = $this->forward_headers( $request, $address['ip'], $address['trusted'] );
		if ( 'en' === $type ) {
			$work = function () use ( $body, $headers, $agent ): void {
				$this->forward( $body, $headers, $agent );
			};
			return array( $this->answer( 204, self::DEFERRED ), $work );
		}
		return array( $this->forward( $body, $headers, $agent ), null );
	}

	/**
	 * The event type of a body, `wrong_key` for a valid body of another site key, or empty when invalid.
	 *
	 * @param string $body     Raw body.
	 * @param string $site_key Configured client site key.
	 * @return string
	 */
	public static function event_type( string $body, string $site_key ): string {
		if ( '' === $body ) {
			return '';
		}
		$data = json_decode( $body, true, 16 );
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			return '';
		}
		if ( 1 !== ( $data['v'] ?? null ) || ! in_array( $data['t'] ?? null, self::TYPES, true ) ) {
			return '';
		}
		$key = $data['k'] ?? null;
		if ( ! is_string( $key ) || ! Limits::is_site_key( $key ) ) {
			return '';
		}
		return $key === $site_key && Limits::is_site_key( $site_key ) ? (string) $data['t'] : 'wrong_key';
	}

	/**
	 * Headers sent to the engine, built from scratch.
	 *
	 * @param ProxyRequest $request Browser request.
	 * @param string       $ip      Visitor address.
	 * @param bool         $trusted Whether REMOTE_ADDR is a trusted proxy (only then is the country header read).
	 * @return array<string, string>
	 */
	public function forward_headers( ProxyRequest $request, string $ip, bool $trusted ): array {
		$out = array(
			'Content-Type'             => 'text/plain',
			'Origin'                   => $this->config->forward_origin,
			Contract::HEADER_PROXY_KEY => $this->config->secret(),
			Contract::HEADER_CLIENT_IP => $ip,
		);
		if ( $trusted && '' !== $this->config->country_header ) {
			$country = ClientAddress::country( $request->header( $this->config->country_header ) );
			if ( '' !== $country ) {
				$out[ Contract::HEADER_COUNTRY ] = $country;
			}
		}
		foreach ( self::PASS_HEADERS as $name => $spelling ) {
			if ( $request->has( $name ) && self::header_ok( $request->header( $name ) ) ) {
				$value = self::header_value( $name, $request->header( $name ) );
				if ( '' !== $value ) {
					$out[ $spelling ] = $value;
				}
			}
		}
		return $out;
	}

	/**
	 * Sends the post and maps the engine's answer.
	 *
	 * @param string                $body    Body rebuilt by EventBody::clean().
	 * @param array<string, string> $headers Headers from forward_headers().
	 * @param string                $agent   Visitor user agent.
	 * @return ProxyResponse
	 */
	private function forward( string $body, array $headers, string $agent ): ProxyResponse {
		$url      = $this->config->engine_origin . $this->config->collect_path;
		$response = $this->transport->send(
			$url,
			array(
				'method'              => 'POST',
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'sslverify'           => true,
				'httpversion'         => '1.1',
				'user-agent'          => $agent,
				'limit_response_size' => 4096,
				'reject_unsafe_urls'  => false,
				'cookies'             => array(),
				'headers'             => $headers,
				'body'                => $body,
			)
		);
		$now      = ( $this->now )();
		if ( '' === $response->error && $response->status >= 200 && $response->status < 300 ) {
			$this->record( true, $now );
			return $this->answer( 204, self::FORWARDED );
		}
		if ( '' === $response->error && 503 === $response->status ) {
			$wait = $response->retry_after( (int) $now, 3600 );
			if ( null !== $wait && $wait > 0 ) {
				// The engine stated when to come back (a refused write or its per site ceiling): it is up.
				return $this->answer( 503, self::ENGINE_BUSY, $wait );
			}
			$this->record( false, $now );
			return $this->answer( 503, self::ENGINE_ERROR );
		}
		$this->record( false, $now );
		if ( '' !== $response->error || $response->status >= 500 ) {
			$this->note( self::ENGINE_DOWN, $now );
			return $this->answer( 503, self::ENGINE_DOWN, self::RETRY_AFTER );
		}
		$this->note( 403 === $response->status ? self::ENGINE_REFUSED : self::ENGINE_ERROR, $now );
		return $this->answer( 204, 403 === $response->status ? self::ENGINE_REFUSED : self::ENGINE_ERROR );
	}

	/**
	 * Takes a token from the visitor's bucket.
	 *
	 * @param string $ip  Visitor address.
	 * @param float  $now Current time.
	 * @return bool
	 */
	private function take_visitor( string $ip, float $now ): bool {
		$bucket             = new TokenBucket( $this->limits['visitor_burst'], $this->limits['visitor_rate'] );
		$key                = 'v_' . substr( hash_hmac( 'sha256', $ip, ( $this->day_key )( (int) floor( $now / 86400 ) ) ), 0, 24 );
		list( $ok, $state ) = $bucket->take( $this->store->get( $key ), $now );
		$this->store->set( $key, $state, $bucket->full_after() + 60 );
		return $ok;
	}

	/**
	 * Takes a token from the site's bucket.
	 *
	 * @param float $now Current time.
	 * @return int 0 when allowed, else seconds to wait.
	 */
	private function take_site( float $now ): int {
		$bucket                    = new TokenBucket( $this->limits['site_burst'], $this->limits['site_rate'] );
		list( $ok, $state, $wait ) = $bucket->take( $this->store->get( self::SITE_KEY ), $now );
		$this->store->set( self::SITE_KEY, $state, $bucket->full_after() + 60 );
		return $ok ? 0 : max( 1, min( 60, (int) ceil( $wait ) ) );
	}

	/**
	 * Updates the breaker after a forward. A success writes only when the circuit was not already clean.
	 *
	 * @param bool  $ok  Whether the engine accepted the post.
	 * @param float $now Current time.
	 */
	private function record( bool $ok, float $now ): void {
		$state = $this->store->get( self::BREAKER_KEY );
		if ( $ok ) {
			if ( null !== $state ) {
				$this->store->delete( self::BREAKER_KEY );
			}
			return;
		}
		$next = $this->breaker->failure( $state, $now );
		$this->store->set( self::BREAKER_KEY, $next, Breaker::MAX_OPEN * 2 );
		if ( $this->breaker->is_open( $next ) && ! $this->breaker->is_open( $state ) ) {
			$this->note( self::BREAKER_OPEN, $now );
		}
	}

	/**
	 * Keeps the last notable problem for the admin note, at most once per NOTE_EVERY seconds per code.
	 *
	 * @param string $outcome Outcome code.
	 * @param float  $now     Current time.
	 */
	private function note( string $outcome, float $now ): void {
		$last = $this->store->get( self::NOTE_KEY );
		if ( is_array( $last ) && ( $last['code'] ?? '' ) === $outcome && is_numeric( $last['at'] ?? null ) && $now - (float) $last['at'] < self::NOTE_EVERY ) {
			return;
		}
		$this->store->set(
			self::NOTE_KEY,
			array(
				'code' => $outcome,
				'at'   => (int) $now,
			),
			86400
		);
	}

	/**
	 * A dropped post: 204, not forwarded.
	 *
	 * @param string $outcome Outcome code.
	 * @return array{0: ProxyResponse, 1: null}
	 */
	private function drop( string $outcome ): array {
		if ( in_array( $outcome, self::NOTED, true ) ) {
			$this->note( $outcome, ( $this->now )() );
		}
		return array( $this->answer( 204, $outcome ), null );
	}

	/**
	 * An answer for the browser.
	 *
	 * @param int    $status      204 or 503.
	 * @param string $outcome     Outcome code.
	 * @param int    $retry_after Seconds for `Retry-After`, 0 for none.
	 * @return ProxyResponse
	 */
	private function answer( int $status, string $outcome, int $retry_after = 0 ): ProxyResponse {
		$headers = $this->base_headers();
		if ( 503 === $status && $retry_after > 0 ) {
			$headers['Retry-After']                   = (string) $retry_after;
			$headers['Access-Control-Expose-Headers'] = 'retry-after';
		}
		return new ProxyResponse( $status, $headers, '', $outcome );
	}

	/**
	 * Answer of the CORS preflight: as the engine's event path, only `content-type` may be sent, so a browser can
	 * never send a proxy header.
	 *
	 * @return ProxyResponse
	 */
	private function preflight(): ProxyResponse {
		return new ProxyResponse(
			204,
			$this->base_headers()
			+ array(
				'Access-Control-Allow-Methods' => 'POST',
				'Access-Control-Allow-Headers' => 'content-type',
				'Access-Control-Max-Age'       => '86400',
			),
			'',
			self::PREFLIGHT
		);
	}

	/**
	 * Headers of every answer. The site's own origin, not `*`: only the site's pages may read the answer.
	 *
	 * @return array<string, string>
	 */
	private function base_headers(): array {
		$headers = array(
			'Cache-Control'          => 'no-store',
			'X-Content-Type-Options' => 'nosniff',
		);
		if ( '' !== $this->config->site_origin ) {
			$headers['Access-Control-Allow-Origin'] = $this->config->site_origin;
			$headers['Vary']                        = 'Origin';
		}
		return $headers;
	}

	/**
	 * A forwarded visitor header checked against the form the engine reads: a value of another form is not sent.
	 *
	 * @param string $name  Lowercase header name.
	 * @param string $value Header value that passed header_ok().
	 * @return string The value, or empty when it does not have the form.
	 */
	public static function header_value( string $name, string $value ): string {
		$forms = array(
			'accept-language'    => '/^[A-Za-z0-9,;=.*\- ]{1,256}$/D',
			'sec-gpc'            => '/^1$/D',
			'dnt'                => '/^[01]$/D',
			'sec-ch-ua-mobile'   => '/^\?[01]$/D',
			'sec-ch-ua-platform' => '/^"[A-Za-z0-9 ._\-]{1,64}"$/D',
		);
		return isset( $forms[ $name ] ) && 1 === preg_match( $forms[ $name ], $value ) ? $value : '';
	}

	/**
	 * Whether a header value may be forwarded verbatim: at most MAX_HEADER bytes, no line breaks or other control
	 * characters except tab.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function header_ok( string $value ): bool {
		return strlen( $value ) <= self::MAX_HEADER && 1 !== preg_match( '/[\x00-\x08\x0A-\x1F\x7F]/', $value );
	}

	/**
	 * The fixed forwarding target: the engine origin plus `collectPath`.
	 *
	 * @return string
	 */
	public function target(): string {
		return $this->config->engine_origin . $this->config->collect_path;
	}
}
