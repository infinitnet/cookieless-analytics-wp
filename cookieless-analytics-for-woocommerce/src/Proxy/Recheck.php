<?php
/**
 * Daily check of the proxy setup.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Proxy;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\Options;

/**
 * A wrong or revoked proxy secret is answered with 204 on the event route like a good one, and an engine may drop
 * the proxy capability, so while the proxy is chosen the plugin repeats both checks once a day (WP-Cron hook
 * HOOK):
 *
 * 1. Discovery. A valid answer is stored; one without `proxy: true` turns the proxy off (the tag falls back to the
 *    engine and the status panel says why). A failed request keeps the stored answer.
 * 2. `proxy/check` for the configured site key with the stored secret. 200 and 403 are stored; a refusal makes
 *    the tag load directly again. A network failure or another answer keeps the last result, so one bad minute
 *    does not switch the site's tag source.
 *
 * Neither step sends the API key. The secret goes only to the engine origin, never follows a redirect and is
 * never stored in the result.
 */
final class Recheck {

	/** WP-Cron hook. */
	public const HOOK = 'cawp_proxy_daily_check';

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
	 * Constructor.
	 *
	 * @param Options $options Settings and secrets.
	 * @param Http    $http    HTTP client.
	 */
	public function __construct( Options $options, Http $http ) {
		$this->options = $options;
		$this->http    = $http;
	}

	/**
	 * Runs both checks.
	 *
	 * @param int $now Current time.
	 * @return array{discovery: string, proxy: string} What happened: `stored`, `kept`, `skipped`, or the proxy check
	 *                                                 result (`ok`, `denied`) or `kept`.
	 */
	public function run( int $now ): array {
		$out = array(
			'discovery' => 'skipped',
			'proxy'     => 'skipped',
		);
		if ( Options::TAG_PROXY !== $this->options->get( 'tag_source' ) ) {
			return $out;
		}
		$origin = (string) $this->options->get( 'engine_url' );
		$key    = (string) $this->options->get( 'site_key' );
		if ( '' === $origin || '' === $key ) {
			return $out;
		}
		$response         = $this->http->get( $origin, Contract::DISCOVERY_PATH );
		$out['discovery'] = 'kept';
		if ( $response->ok() ) {
			list( $contract ) = Contract::parse( $response->body );
			if ( null !== $contract ) {
				$this->options->save_contract( $contract, $now );
				$out['discovery'] = 'stored';
			}
		}
		$contract = $this->options->contract();
		$secret   = $this->options->proxy_secret();
		$path     = Contract::proxy_check_path( $key );
		if ( null === $contract || ! $contract->supports_proxy() || '' === $secret || '' === $path ) {
			return $out;
		}
		$check        = $this->http->get( $origin, $path, array( Contract::HEADER_PROXY_KEY => $secret ) );
		$result       = '' === $check->error ? Contract::proxy_check_result( $check->status, $check->body ) : Contract::PROXY_CHECK_UNEXPECTED;
		$out['proxy'] = 'kept';
		if ( Contract::PROXY_CHECK_OK === $result || Contract::PROXY_CHECK_DENIED === $result ) {
			$this->options->save_proxy_check( $result, $key, $now );
			$out['proxy'] = $result;
		}
		return $out;
	}
}
