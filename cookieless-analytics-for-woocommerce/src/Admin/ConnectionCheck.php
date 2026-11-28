<?php
/**
 * The "Test connection" button: discovery, API key and proxy secret.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\HttpResponse;
use Infinitnet\CookielessAnalyticsWP\Support\Options;

/**
 * Runs the three checks of the settings page, in this order:
 *
 * 1. Discovery: `GET .../contract`. A valid answer is stored, so the tag uses the discovered script path, event
 *    path and namespace, and the proxy choice appears only when the answer has `proxy: true`.
 * 2. API key: `GET .../agent/v1/openapi.json` with `X-Api-Key`. The engine answers 200 with the OpenAPI document
 *    for any valid key and 404 for an unknown, revoked or expired one. It does not check the scope or the site;
 *    the "Send test" call of the order module does.
 * 3. Proxy secret: `GET .../proxy/check?k=<site key>` with `X-EC-Proxy-Key`, only when the discovery answer has
 *    `proxy: true`. 200 means the secret belongs to the site key; one 403 covers every other case. The result is
 *    stored, because the proxy tag source is only in effect after a passed check.
 *
 * A new, rotated or revoked proxy secret reaches every engine server within 60 seconds, so `proxy/check` may
 * answer 403 right after the secret was created. A 403 or a missing answer therefore leaves the proxy step
 * pending, and recheck_proxy() repeats the call, at most once every PROXY_RETRY_INTERVAL seconds, until
 * PROXY_RETRY_WINDOW seconds after the first try. The settings page drives the repeats from the browser, so no
 * request blocks for a minute; the window and the interval are enforced here, on the server.
 *
 * A secret is only sent after discovery proved that the origin is a Cookieless Analytics install, so a mistyped
 * engine URL never receives the API key or the proxy secret. The result holds status codes only, never a secret
 * or a response body.
 */
final class ConnectionCheck {

	/** Transient that keeps the last result for the settings page. */
	public const TRANSIENT = 'cawp_last_check';

	/** How long the last result is kept. */
	public const TRANSIENT_TTL = 2592000;

	public const STEP_DISCOVERY = 'discovery';
	public const STEP_API_KEY   = 'api_key';
	public const STEP_PROXY     = 'proxy';

	public const STEPS = array( self::STEP_DISCOVERY, self::STEP_API_KEY, self::STEP_PROXY );

	public const OK      = 'ok';
	public const ERROR   = 'error';
	public const SKIPPED = 'skipped';

	/** The proxy check is repeated: the engine may not have applied a new secret yet. */
	public const PENDING = 'pending';

	/** Seconds after the first proxy check during which a refusal is retried (the engine needs up to 60). */
	public const PROXY_RETRY_WINDOW = 75;

	/** Shortest pause between two proxy checks of one test, in seconds. */
	public const PROXY_RETRY_INTERVAL = 5;

	/** A pending result that nobody repeated is final this long after its window closed. */
	public const SETTLE_GRACE = 15;

	/** Codes of a proxy step that are repeated within the window. */
	private const RETRYABLE = array( 'denied', 'timeout', 'network' );

	/**
	 * Every code a step can report, for validation of a stored result.
	 */
	public const CODES = array(
		'',
		'not_configured',
		'discovery_failed',
		'timeout',
		'network',
		'target',
		'redirect',
		'http',
		'not_json',
		'wrong_plugin',
		'wrong_version',
		'bad_collect_path',
		'bad_script_path',
		'bad_namespace',
		'no_key',
		'unreadable',
		'invalid_constant',
		'rejected',
		'rate_limited',
		'unexpected',
		'no_capability',
		'no_site_key',
		'no_secret',
		'denied',
	);

	/**
	 * Settings and secrets.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * HTTP client.
	 *
	 * @var Http
	 */
	private Http $http;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param Options $options Settings and secrets.
	 * @param Http    $http    HTTP client.
	 * @param Clock   $clock   Time source.
	 */
	public function __construct( Options $options, Http $http, Clock $clock ) {
		$this->options = $options;
		$this->http    = $http;
		$this->clock   = $clock;
	}

	/**
	 * Runs every check.
	 *
	 * @return array{at: int, discovery: array{status: string, code: string, http: int}, api_key: array{status: string, code: string, http: int}, proxy: array{status: string, code: string, http: int}, retry: array{until: int, attempts: int, last: int}|null}
	 */
	public function run(): array {
		$origin = (string) $this->options->get( 'engine_url' );
		$now    = $this->clock->now();

		list( $discovery, $contract ) = $this->discovery( $origin, $now );
		$proven                       = self::OK === $discovery['status'];
		$proxy                        = $proven ? $this->proxy( $origin, $contract, $now ) : self::step( self::SKIPPED, 'discovery_failed' );
		$retry                        = null;
		if ( self::retryable( $proxy ) ) {
			$retry = array(
				'until'    => $now + self::PROXY_RETRY_WINDOW,
				'attempts' => 1,
				'last'     => $now,
			);
			$proxy = self::step( self::PENDING, $proxy['code'], $proxy['http'] );
		}

		return array(
			'at'                 => $now,
			self::STEP_DISCOVERY => $discovery,
			self::STEP_API_KEY   => $proven ? $this->api_key( $origin ) : self::step( self::SKIPPED, 'discovery_failed' ),
			self::STEP_PROXY     => $proxy,
			'retry'              => $retry,
		);
	}

	/**
	 * Repeats a pending proxy check once, when the pause since the last try has passed. A pass ends the retry; a
	 * refusal or a missing answer stays pending until the window closes and is then final.
	 *
	 * @param array $result Cleaned result of run() or of an earlier recheck.
	 * @return array The updated result; unchanged when nothing is pending or the pause has not passed.
	 */
	public function recheck_proxy( array $result ): array {
		$retry = $result['retry'] ?? null;
		if ( self::PENDING !== $result[ self::STEP_PROXY ]['status'] || ! is_array( $retry ) ) {
			return $result;
		}
		$now = $this->clock->now();
		if ( $now - $retry['last'] < self::PROXY_RETRY_INTERVAL ) {
			return $result;
		}
		$step = $this->proxy( (string) $this->options->get( 'engine_url' ), $this->options->contract(), $now );
		++$retry['attempts'];
		$retry['last'] = $now;
		if ( self::retryable( $step ) && $now < $retry['until'] ) {
			$result[ self::STEP_PROXY ] = self::step( self::PENDING, $step['code'], $step['http'] );
			$result['retry']            = $retry;
			return $result;
		}
		$result[ self::STEP_PROXY ] = $step;
		$result['retry']            = null;
		return $result;
	}

	/**
	 * Makes a pending result final when its window closed long ago (the browser stopped repeating it).
	 *
	 * @param array $result Cleaned result.
	 * @param int   $now    Current time.
	 * @return array
	 */
	public static function settle( array $result, int $now ): array {
		$retry = $result['retry'] ?? null;
		if ( self::PENDING === $result[ self::STEP_PROXY ]['status'] && is_array( $retry ) && $now > $retry['until'] + self::SETTLE_GRACE ) {
			$result[ self::STEP_PROXY ] = self::step( self::ERROR, $result[ self::STEP_PROXY ]['code'], $result[ self::STEP_PROXY ]['http'] );
			$result['retry']            = null;
		}
		return $result;
	}

	/**
	 * Whether the proxy step is still being repeated.
	 *
	 * @param array $result Cleaned result.
	 * @return bool
	 */
	public static function is_pending( array $result ): bool {
		return self::PENDING === $result[ self::STEP_PROXY ]['status'] && is_array( $result['retry'] ?? null );
	}

	/**
	 * Seconds until the next repeat is allowed.
	 *
	 * @param array $result Cleaned result.
	 * @param int   $now    Current time.
	 * @return int At least 1.
	 */
	public static function next_wait( array $result, int $now ): int {
		$last = is_array( $result['retry'] ?? null ) ? $result['retry']['last'] : $now;
		return max( 1, $last + self::PROXY_RETRY_INTERVAL - $now );
	}

	/**
	 * Progress text of a pending proxy check.
	 *
	 * @param array $result Cleaned result.
	 * @param int   $now    Current time.
	 * @return string Empty when nothing is pending.
	 */
	public static function progress_text( array $result, int $now ): string {
		if ( ! self::is_pending( $result ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number of checks so far, 2: seconds left before the test gives up. */
			_n( 'Waiting for the engine to apply the proxy secret: %1$d check so far, at most %2$d seconds left.', 'Waiting for the engine to apply the proxy secret: %1$d checks so far, at most %2$d seconds left.', $result['retry']['attempts'], 'cookieless-analytics-for-woocommerce' ),
			$result['retry']['attempts'],
			max( 0, $result['retry']['until'] - $now )
		);
	}

	/**
	 * Checks a stored result and returns it in clean form.
	 *
	 * @param mixed $stored Value read from the transient.
	 * @return array{at: int, discovery: array{status: string, code: string, http: int}, api_key: array{status: string, code: string, http: int}, proxy: array{status: string, code: string, http: int}, retry: array{until: int, attempts: int, last: int}|null}|null
	 */
	public static function clean( mixed $stored ): ?array {
		if ( ! is_array( $stored ) || ! is_int( $stored['at'] ?? null ) ) {
			return null;
		}
		$out = array( 'at' => $stored['at'] );
		foreach ( self::STEPS as $name ) {
			$step     = $stored[ $name ] ?? null;
			$statuses = self::STEP_PROXY === $name ? array( self::OK, self::ERROR, self::SKIPPED, self::PENDING ) : array( self::OK, self::ERROR, self::SKIPPED );
			if ( ! is_array( $step )
				|| ! in_array( $step['status'] ?? null, $statuses, true )
				|| ! in_array( $step['code'] ?? null, self::CODES, true )
				|| ! is_int( $step['http'] ?? null ) ) {
				return null;
			}
			$out[ $name ] = self::step( $step['status'], $step['code'], $step['http'] );
		}
		$retry = $stored['retry'] ?? null;
		if ( null !== $retry ) {
			if ( ! is_array( $retry ) || ! is_int( $retry['until'] ?? null ) || ! is_int( $retry['attempts'] ?? null ) || ! is_int( $retry['last'] ?? null ) ) {
				return null;
			}
			$retry = array(
				'until'    => $retry['until'],
				'attempts' => $retry['attempts'],
				'last'     => $retry['last'],
			);
		}
		if ( ( self::PENDING === $out[ self::STEP_PROXY ]['status'] ) !== ( null !== $retry ) ) {
			return null;
		}
		$out['retry'] = $retry;
		return $out;
	}

	/**
	 * Plain text description of one step result for the settings page.
	 *
	 * @param string                                         $name Step name, one of STEPS.
	 * @param array{status: string, code: string, http: int} $step Step result.
	 * @return string
	 */
	public static function describe( string $name, array $step ): string {
		if ( self::PENDING === $step['status'] ) {
			return __( 'The engine has not confirmed the proxy secret yet. A new or rotated secret takes up to a minute to reach every engine server, so the check repeats for about a minute before it reports a failure.', 'cookieless-analytics-for-woocommerce' );
		}
		if ( self::OK === $step['status'] ) {
			switch ( $name ) {
				case self::STEP_DISCOVERY:
					return __( 'The engine answered and its script path, event path and namespace were saved.', 'cookieless-analytics-for-woocommerce' );
				case self::STEP_API_KEY:
					return __( 'The engine accepted the API key. Its scope and site are checked when orders are sent.', 'cookieless-analytics-for-woocommerce' );
				default:
					return __( 'The proxy secret belongs to this site key. The tag can load through WordPress.', 'cookieless-analytics-for-woocommerce' );
			}
		}
		switch ( $step['code'] ) {
			case 'not_configured':
				return __( 'Enter the engine URL first.', 'cookieless-analytics-for-woocommerce' );
			case 'discovery_failed':
				return __( 'Not checked, because the engine URL did not answer as a Cookieless Analytics install. No secret was sent.', 'cookieless-analytics-for-woocommerce' );
			case 'timeout':
				return __( 'The engine did not answer in time.', 'cookieless-analytics-for-woocommerce' );
			case 'network':
				return __( 'The engine could not be reached (DNS, connection or TLS error).', 'cookieless-analytics-for-woocommerce' );
			case 'target':
				return __( 'The engine URL is not allowed as a request target.', 'cookieless-analytics-for-woocommerce' );
			case 'redirect':
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'The engine URL answered with a redirect (HTTP %d). Enter the final https origin; redirects are never followed.', 'cookieless-analytics-for-woocommerce' ), $step['http'] );
			case 'http':
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'The engine answered with HTTP %d.', 'cookieless-analytics-for-woocommerce' ), $step['http'] );
			case 'not_json':
			case 'wrong_plugin':
			case 'wrong_version':
				return __( 'The answer is not the discovery answer of a Cookieless Analytics install. Check the engine URL.', 'cookieless-analytics-for-woocommerce' );
			case 'bad_collect_path':
			case 'bad_script_path':
			case 'bad_namespace':
				return __( 'The discovery answer holds a path or namespace the plugin cannot use. The previous values stay in use.', 'cookieless-analytics-for-woocommerce' );
			case 'no_key':
				return __( 'No API key is set. Orders are not reported until one is.', 'cookieless-analytics-for-woocommerce' );
			case 'unreadable':
				return __( 'The stored secret can no longer be read, usually because the site salts changed. Enter it again.', 'cookieless-analytics-for-woocommerce' );
			case 'invalid_constant':
				return __( 'The constant in wp-config.php does not have the form of this secret.', 'cookieless-analytics-for-woocommerce' );
			case 'rejected':
				return __( 'The engine does not know this API key, or it was revoked or has expired.', 'cookieless-analytics-for-woocommerce' );
			case 'rate_limited':
				return __( 'The engine limits calls with this key right now. Try again in a minute.', 'cookieless-analytics-for-woocommerce' );
			case 'unexpected':
				return __( 'The engine gave an answer the plugin does not expect.', 'cookieless-analytics-for-woocommerce' );
			case 'no_capability':
				return __( 'Not checked: this engine install has no WordPress proxy mode (it needs engine 1.4.0 or newer).', 'cookieless-analytics-for-woocommerce' );
			case 'no_site_key':
				return __( 'Not checked: enter the client site key first.', 'cookieless-analytics-for-woocommerce' );
			case 'no_secret':
				return __( 'Not checked: no proxy secret is set.', 'cookieless-analytics-for-woocommerce' );
			case 'denied':
				return __( 'The engine refused the proxy secret for this site key (unknown site key, no secret set for the site, or a wrong secret).', 'cookieless-analytics-for-woocommerce' );
		}
		return __( 'Unknown result.', 'cookieless-analytics-for-woocommerce' );
	}

	/**
	 * Discovery call; stores a valid answer.
	 *
	 * @param string $origin Engine origin.
	 * @param int    $now    Current time.
	 * @return array{0: array{status: string, code: string, http: int}, 1: Contract|null}
	 */
	private function discovery( string $origin, int $now ): array {
		if ( '' === $origin ) {
			return array( self::step( self::ERROR, 'not_configured' ), null );
		}
		$response = $this->http->get( $origin, Contract::DISCOVERY_PATH );
		$failure  = self::failure( $response );
		if ( null !== $failure ) {
			return array( $failure, null );
		}
		list( $contract, $error ) = Contract::parse( $response->body );
		if ( null === $contract ) {
			return array( self::step( self::ERROR, $error, $response->status ), null );
		}
		$this->options->save_contract( $contract, $now );
		return array( self::step( self::OK, '', $response->status ), $contract );
	}

	/**
	 * API key call.
	 *
	 * @param string $origin Engine origin.
	 * @return array{status: string, code: string, http: int}
	 */
	private function api_key( string $origin ): array {
		$state = $this->options->api_key_state();
		if ( Options::SECRET_NONE === $state ) {
			return self::step( self::SKIPPED, 'no_key' );
		}
		if ( Options::SECRET_UNREADABLE === $state || Options::SECRET_INVALID_CONSTANT === $state ) {
			return self::step( self::ERROR, Options::SECRET_UNREADABLE === $state ? 'unreadable' : 'invalid_constant' );
		}
		$response = $this->http->get( $origin, Contract::AGENT_OPENAPI, array( Contract::HEADER_API_KEY => $this->options->api_key() ) );
		if ( '' !== $response->error ) {
			return self::step( self::ERROR, $response->error );
		}
		if ( 404 === $response->status ) {
			return self::step( self::ERROR, 'rejected', 404 );
		}
		if ( 429 === $response->status ) {
			return self::step( self::ERROR, 'rate_limited', 429 );
		}
		$failure = self::failure( $response );
		if ( null !== $failure ) {
			return $failure;
		}
		$data = $response->json();
		if ( null === $data || ! is_string( $data['openapi'] ?? null ) ) {
			return self::step( self::ERROR, 'unexpected', $response->status );
		}
		return self::step( self::OK, '', $response->status );
	}

	/**
	 * Proxy check call, only for an install with the proxy capability; stores the answer.
	 *
	 * @param string        $origin   Engine origin.
	 * @param Contract|null $contract Discovery answer of this run.
	 * @param int           $now      Current time.
	 * @return array{status: string, code: string, http: int}
	 */
	private function proxy( string $origin, ?Contract $contract, int $now ): array {
		if ( null === $contract || ! $contract->supports_proxy() ) {
			return self::step( self::SKIPPED, 'no_capability' );
		}
		$site_key = (string) $this->options->get( 'site_key' );
		if ( '' === $site_key ) {
			return self::step( self::SKIPPED, 'no_site_key' );
		}
		$state = $this->options->proxy_secret_state();
		if ( Options::SECRET_NONE === $state ) {
			return self::step( self::SKIPPED, 'no_secret' );
		}
		if ( Options::SECRET_UNREADABLE === $state || Options::SECRET_INVALID_CONSTANT === $state ) {
			return self::step( self::ERROR, Options::SECRET_UNREADABLE === $state ? 'unreadable' : 'invalid_constant' );
		}
		$response = $this->http->get( $origin, Contract::proxy_check_path( $site_key ), array( Contract::HEADER_PROXY_KEY => $this->options->proxy_secret() ) );
		if ( '' !== $response->error ) {
			// No answer says nothing about the secret: an earlier result stays as it is.
			return self::step( self::ERROR, $response->error );
		}
		$result = Contract::proxy_check_result( $response->status, $response->body );
		$this->options->save_proxy_check( $result, $site_key, $now );
		if ( Contract::PROXY_CHECK_OK === $result ) {
			return self::step( self::OK, '', $response->status );
		}
		return self::step( self::ERROR, Contract::PROXY_CHECK_DENIED === $result ? 'denied' : 'unexpected', $response->status );
	}

	/**
	 * Whether a proxy step is repeated within the window: a refusal (the secret may not have reached every engine
	 * server yet) or no answer at all.
	 *
	 * @param array{status: string, code: string, http: int} $step Step result.
	 * @return bool
	 */
	private static function retryable( array $step ): bool {
		return self::ERROR === $step['status'] && in_array( $step['code'], self::RETRYABLE, true );
	}

	/**
	 * A failed step for a transport error, a redirect or a status other than 200.
	 *
	 * @param HttpResponse $response Answer.
	 * @return array{status: string, code: string, http: int}|null Null for a 200 answer.
	 */
	private static function failure( HttpResponse $response ): ?array {
		if ( '' !== $response->error ) {
			return self::step( self::ERROR, $response->error );
		}
		if ( $response->status >= 300 && $response->status < 400 ) {
			return self::step( self::ERROR, 'redirect', $response->status );
		}
		if ( 200 !== $response->status ) {
			return self::step( self::ERROR, 'http', $response->status );
		}
		return null;
	}

	/**
	 * One step result.
	 *
	 * @param string $status OK, ERROR or SKIPPED.
	 * @param string $code   Reason code, empty for OK.
	 * @param int    $http   HTTP status, 0 when no answer arrived or no call was made.
	 * @return array{status: string, code: string, http: int}
	 */
	private static function step( string $status, string $code, int $http = 0 ): array {
		return array(
			'status' => $status,
			'code'   => $code,
			'http'   => $http,
		);
	}
}
