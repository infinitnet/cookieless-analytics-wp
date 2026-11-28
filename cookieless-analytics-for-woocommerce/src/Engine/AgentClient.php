<?php
/**
 * Client of the engine's keyed endpoint.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Engine;

use Infinitnet\CookielessAnalyticsWP\Support\Clock;
use Infinitnet\CookielessAnalyticsWP\Support\Http;
use Infinitnet\CookielessAnalyticsWP\Support\Options;

/**
 * Sends 1 to 20 events to `POST /_emdash/api/plugins/cookieless-analytics/agent/v1/events` with the API key
 * (scope `write:events`) in `X-Api-Key`, and the configured site id as top level `site` (left out for a linked
 * host). The target is the stored engine origin plus a constant path; `Support\Http` refuses any other target,
 * never follows a redirect and verifies TLS. The key travels only in its header: it is not part of the result,
 * of an error code or of anything this class logs (it logs nothing).
 *
 * Retry-After: a 429 comes back as AgentResult::KIND_RATE_LIMITED with the wait in seconds; the queue runner
 * waits that long before its next call and does not count it as an attempt.
 */
final class AgentClient {

	/** Timeout of one call in seconds. */
	public const TIMEOUT = 10;

	/**
	 * Name of the "Send test" item. A leading underscore is reserved, so the engine rejects the item as
	 * `reserved_name` and writes no row, after it checked key, scope, site and the body.
	 */
	public const TEST_EVENT = '_cawp_test';

	/**
	 * HTTP client for the engine origin.
	 *
	 * @var Http
	 */
	private Http $http;

	/**
	 * Settings and secrets.
	 *
	 * @var Options
	 */
	private Options $options;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param Http    $http    HTTP client.
	 * @param Options $options Settings and secrets.
	 * @param Clock   $clock   Time source.
	 */
	public function __construct( Http $http, Options $options, Clock $clock ) {
		$this->http    = $http;
		$this->options = $options;
		$this->clock   = $clock;
	}

	/**
	 * Whether an engine origin and a usable API key are set.
	 *
	 * @return bool
	 */
	public function configured(): bool {
		return '' !== (string) $this->options->get( 'engine_url' ) && '' !== $this->options->api_key();
	}

	/**
	 * Sends events.
	 *
	 * @param list<array<string, mixed>> $events 1 to 20 event items in the engine's item shape.
	 * @return AgentResult
	 * @throws \InvalidArgumentException When the number of events is outside 1 to 20 or an item is not an object.
	 */
	public function send( array $events ): AgentResult {
		$count = count( $events );
		if ( $count < 1 || $count > Limits::MAX_EVENTS_PER_CALL || ! array_is_list( $events ) ) {
			throw new \InvalidArgumentException( 'Send 1 to 20 events.' );
		}
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || ! is_string( $event['name'] ?? null ) ) {
				throw new \InvalidArgumentException( 'Every event needs a name.' );
			}
		}
		$origin = (string) $this->options->get( 'engine_url' );
		$key    = $this->options->api_key();
		if ( '' === $origin || '' === $key ) {
			return AgentResult::not_configured();
		}
		$body = array();
		$site = (string) $this->options->get( 'site_id' );
		if ( '' !== $site ) {
			$body['site'] = $site;
		}
		$body['events'] = $events;
		$response       = $this->http->post_json( $origin, Contract::AGENT_EVENTS_PATH, $body, array( Contract::HEADER_API_KEY => $key ), self::TIMEOUT );
		return AgentResult::from_response( $response, $count, $this->clock->now() );
	}

	/**
	 * The "Send test" call: one item with a reserved name. AgentResult::test_passed() tells whether key, scope
	 * and site were accepted. The engine stores nothing for it.
	 *
	 * @return AgentResult
	 */
	public function send_test(): AgentResult {
		return $this->send( array( array( 'name' => self::TEST_EVENT ) ) );
	}
}
