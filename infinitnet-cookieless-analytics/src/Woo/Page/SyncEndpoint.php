<?php
/**
 * The browser to server call of the page events: `POST /?wc-ajax=cawp_sync`.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Frontend\ScriptTag;

/**
 * Plan 4.5. The body is a JSON object sent as `text/plain`, at most 1 KB:
 *
 * - `{"s":"<sid>"}`: the page's session id; the visitor is counted.
 * - `{"o":1}`: the page reported the objection flag (`window.<ns>.off`, or the opt-out `localStorage` key on
 *   engines before 1.4.0); no session id is kept and waiting cart events are dropped.
 * - `{}`: neither is known yet; only the request's privacy signals are recorded.
 * - `{"a":["<id>",...]}`: the page sent these queue entries; they are removed. Up to 20 ids, alone or with one of
 *   the above.
 *
 * The answer is always 200 with a JSON object and `Cache-Control: no-store`: `{"e":[["<id>","<name>",{props}],...]}`
 * with the waiting cart events (not for a call that only acknowledges), or `{}`. An entry stays in the queue
 * until the page acknowledges it, so a page that navigates away while the answer is on its way loses nothing: the
 * next page or the next call hands it out again, and the page skips ids it already sent.
 *
 * Nothing is written and `{}` is the answer when any check fails: an invalid or missing nonce (the endpoint URL
 * the page prints carries it), a method other than POST, a body over 1 KB, neither `Origin` nor `Sec-Fetch-Site`
 * sent, `Origin` present and not the site's own origin, `Sec-Fetch-Site` present and not `same-origin`, an empty
 * or bot user agent, no existing WooCommerce session, a viewer whose visits are not counted, or more than 30
 * calls per minute in this session (counted in the visitor record). The nonce is the same for every logged out
 * visitor, so it only proves that the call comes from a page this site printed; the origin checks stop another
 * site from binding its own session id to a shopper, and nothing the call can do reaches beyond the caller's
 * own session, so it needs no capability.
 */
final class SyncEndpoint {

	/** The `wc-ajax` action. */
	public const ACTION = 'cawp_sync';

	/** Query field that carries the nonce. */
	public const NONCE_FIELD = '_wpnonce';

	/** Record key of the call counter: `[window start, calls]`. */
	public const RATE_KEY = 'cawp_rl';

	/** Most acknowledged ids per call. */
	public const MAX_ACKS = 20;

	/**
	 * User agents that get an empty answer: the engine script's own bot pattern (`src/client/boot.ts`).
	 */
	public const BOT_RE = '/bot|crawl|spider|slurp|headless|lighthouse|phantom|puppeteer|playwright|preview|fetch(er)?\b|python|curl|wget|httpclient/i';

	/**
	 * Decides one call.
	 *
	 * @param SyncRequest       $request     The call.
	 * @param SessionStore|null $session     The visitor's session.
	 * @param SessionQueue|null $queue       The session queue on that session.
	 * @param bool              $allowed     Whether visits of this viewer are counted and the plugin is configured.
	 * @param string            $site_origin The site's own origin.
	 * @param int               $now         Current time.
	 * @param bool              $nonce_ok    Whether the call carries a valid nonce of the action.
	 * @return array{body: array<string, mixed>, write: bool} Answer and whether the session was changed.
	 */
	public static function handle( SyncRequest $request, ?SessionStore $session, ?SessionQueue $queue, bool $allowed, string $site_origin, int $now, bool $nonce_ok = false ): array {
		$none = array(
			'body'  => array(),
			'write' => false,
		);
		if ( ! $nonce_ok || 'POST' !== $request->method || strlen( $request->body ) > Limits::SYNC_BODY_MAX ) {
			return $none;
		}
		// A browser sends `Origin` or `Sec-Fetch-Site` with every post of the page; a call with neither is refused.
		if ( null === $request->origin && null === $request->fetch_site ) {
			return $none;
		}
		if ( null !== $request->origin && ( '' === $site_origin || ScriptTag::origin_of( $request->origin ) !== $site_origin ) ) {
			return $none;
		}
		if ( null !== $request->fetch_site && 'same-origin' !== strtolower( $request->fetch_site ) ) {
			return $none;
		}
		if ( ! self::is_browser( $request->user_agent ) || ! $allowed || null === $session || null === $queue || ! $session->exists() ) {
			return $none;
		}
		if ( ! self::count_call( $session, $now ) ) {
			return $none;
		}

		$data = json_decode( $request->body, true );
		if ( ! is_array( $data ) || ( array() !== $data && array_is_list( $data ) ) ) {
			return array(
				'body'  => array(),
				'write' => true,
			);
		}

		$record = Attribution::from_array( $session->get( Attribution::KEY ) );
		$sid    = $data['s'] ?? null;
		if ( 1 === ( $data['o'] ?? null ) || true === ( $data['o'] ?? null ) ) {
			$record = $record->with_objection( $request->gpc, $request->dnt, $now );
			$queue->clear( $now );
		} elseif ( Limits::is_sid( $sid ) ) {
			$record = $record->with_sid( (string) $sid, $request->gpc, $request->dnt, $now );
		} else {
			$record = $record->with_signals( $request->gpc, $request->dnt, $now );
		}
		$session->set( Attribution::KEY, $record->to_array() );

		$acks = self::acks( $data['a'] ?? null );
		if ( array() !== $acks ) {
			$queue->remove( $acks, $now );
		}
		if ( array_key_exists( 'a', $data ) || true === $record->off ) {
			return array(
				'body'  => array(),
				'write' => true,
			);
		}

		$events = array();
		foreach ( $queue->peek( $now ) as $entry ) {
			$events[] = array( $entry['i'], $entry['n'], $entry['p'] );
		}
		return array(
			'body'  => array() === $events ? array() : array( 'e' => $events ),
			'write' => true,
		);
	}

	/**
	 * Whether a user agent may get an answer: not empty and not a bot.
	 *
	 * @param string $user_agent `User-Agent`.
	 * @return bool
	 */
	public static function is_browser( string $user_agent ): bool {
		return '' !== trim( $user_agent ) && 1 !== preg_match( self::BOT_RE, $user_agent );
	}

	/**
	 * Counts a call against the limit of 30 per minute and session.
	 *
	 * @param SessionStore $session The session.
	 * @param int          $now     Current time.
	 * @return bool False when the limit is reached; the counter is then left as it is.
	 */
	public static function count_call( SessionStore $session, int $now ): bool {
		$raw   = $session->get( self::RATE_KEY );
		$start = is_array( $raw ) && is_int( $raw[0] ?? null ) ? $raw[0] : 0;
		$calls = is_array( $raw ) && is_int( $raw[1] ?? null ) ? $raw[1] : 0;
		if ( $now - $start >= 60 || $start > $now ) {
			$start = $now;
			$calls = 0;
		}
		if ( $calls >= Limits::SYNC_CALLS_PER_MINUTE ) {
			return false;
		}
		$session->set( self::RATE_KEY, array( $start, $calls + 1 ) );
		return true;
	}

	/**
	 * Valid entry ids from the `a` field.
	 *
	 * @param mixed $raw Field value.
	 * @return list<string>
	 */
	private static function acks( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$ids = array();
		foreach ( array_slice( array_values( $raw ), 0, self::MAX_ACKS ) as $id ) {
			if ( is_string( $id ) && 1 === preg_match( SessionQueue::ID_RE, $id ) ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Hook callback of `wc_ajax_cawp_sync`: reads the request, answers with JSON and stores the visitor record when
	 * it changed. The WooCommerce session row is never written. WooCommerce sent its no-cache headers already;
	 * `no-store` is added on top.
	 *
	 * @param \Closure $session Returns the visitor's session (`?SessionStore`).
	 * @param \Closure $queue   Builds the session queue (`SessionQueue`) on a session.
	 * @param \Closure $allowed Returns whether visits of this viewer are counted.
	 * @param int      $now     Current time.
	 */
	public static function serve( \Closure $session, \Closure $queue, \Closure $allowed, int $now ): void {
		$nonce    = isset( $_GET[ self::NONCE_FIELD ] ) && is_string( $_GET[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::NONCE_FIELD ] ) ) : '';
		$nonce_ok = '' !== $nonce && false !== wp_verify_nonce( $nonce, self::ACTION );
		$body     = $nonce_ok ? (string) file_get_contents( 'php://input', false, null, 0, Limits::SYNC_BODY_MAX + 1 ) : '';
		$request  = SyncRequest::from_server( $_SERVER, $body ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is checked against a fixed pattern or compared, never output
		$store    = $nonce_ok ? $session() : null;
		$result   = self::handle( $request, $store, null === $store ? null : $queue( $store ), true === $allowed(), ScriptTag::origin_of( (string) home_url( '/' ) ), $now, $nonce_ok );
		if ( $result['write'] && null !== $store ) {
			$store->commit();
		}
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Content-Type: application/json; charset=utf-8' );
		}
		echo self::json( $result['body'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON answer, encoded with the HTML characters escaped.
	}

	/**
	 * The answer as JSON: an object, the properties of every event an object too.
	 *
	 * @param array<string, mixed> $body Answer.
	 * @return string
	 */
	public static function json( array $body ): string {
		$out = new \stdClass();
		if ( isset( $body['e'] ) && is_array( $body['e'] ) ) {
			$out->e = array();
			foreach ( $body['e'] as $event ) {
				$out->e[] = array( $event[0], $event[1], (object) $event[2] );
			}
		}
		$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
		$json  = function_exists( 'wp_json_encode' ) ? wp_json_encode( $out, $flags ) : json_encode( $out, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback for unit tests without WordPress.
		return is_string( $json ) ? $json : '{}';
	}
}
