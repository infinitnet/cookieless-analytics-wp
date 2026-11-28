<?php
/**
 * The Status tab: connection, tag, secrets and the order queue.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;

/**
 * Builds the rows of the status panel from the options, the last connection check and the queue figures the order
 * module provides through `Plugin::queue_figures()`. Rows hold plain text; render() escapes it. No row ever holds a
 * secret: the API key is shown as its 8 character public prefix, the proxy secret only as a state.
 */
final class StatusPanel {

	public const LEVEL_OK      = 'ok';
	public const LEVEL_INFO    = 'info';
	public const LEVEL_WARNING = 'warning';
	public const LEVEL_ERROR   = 'error';

	/** Age of the oldest waiting queue row after which the panel and a notice warn. */
	public const STALE_AFTER = 21600;

	/**
	 * Notes of the proxy module that mean the proxy is chosen and confirmed but cannot work on this site, so the tag
	 * loads directly from the engine, with the reason code proxy_fallback_reason() gives for each.
	 */
	public const PROXY_OFF_NOTES = array(
		'proxy_subdirectory' => 'subdirectory',
		'proxy_self_target'  => 'self_target',
	);

	/**
	 * Why the proxy tag source is chosen but not in effect.
	 *
	 * Options::effective_tag_source() only knows the settings and the engine's answers. Whether the proxy can work on
	 * this site (a root install, an engine origin other than the site) is known to the proxy module, which reports it
	 * through its notes (`Proxy\Boot::status_notes()`).
	 *
	 * @param Options               $options     Settings.
	 * @param array<string, string> $proxy_notes Notes of the proxy module, text by code.
	 * @return string Empty when the proxy is not chosen or is in effect; otherwise `no_capability`, `no_secret`,
	 *                `denied`, `not_checked`, `subdirectory` or `self_target`.
	 */
	public static function proxy_fallback_reason( Options $options, array $proxy_notes = array() ): string {
		if ( Options::TAG_PROXY !== $options->get( 'tag_source' ) ) {
			return '';
		}
		if ( Options::TAG_PROXY === $options->effective_tag_source() ) {
			foreach ( self::PROXY_OFF_NOTES as $code => $reason ) {
				if ( isset( $proxy_notes[ $code ] ) ) {
					return $reason;
				}
			}
			return '';
		}
		$contract = $options->contract();
		if ( null === $contract || ! $contract->supports_proxy() ) {
			return 'no_capability';
		}
		if ( '' === $options->proxy_secret() ) {
			return 'no_secret';
		}
		$check = $options->proxy_check();
		if ( Contract::PROXY_CHECK_DENIED === $check['result'] && $check['site_key'] === $options->get( 'site_key' ) ) {
			return 'denied';
		}
		return 'not_checked';
	}

	/**
	 * Text for a reason of proxy_fallback_reason().
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function proxy_fallback_text( string $reason ): string {
		switch ( $reason ) {
			case 'no_capability':
				return __( 'The WordPress proxy is chosen, but the last discovery answer has no proxy capability. The tag loads directly from the engine.', 'cookieless-analytics-for-woocommerce' );
			case 'no_secret':
				return __( 'The WordPress proxy is chosen, but no proxy secret is set. The tag loads directly from the engine.', 'cookieless-analytics-for-woocommerce' );
			case 'denied':
				return __( 'The WordPress proxy is chosen, but the engine refused the proxy secret for this site key. The tag loads directly from the engine.', 'cookieless-analytics-for-woocommerce' );
			case 'subdirectory':
				return __( 'The WordPress proxy is chosen, but this site does not live at the root of its domain, and the page script always posts to the event path at the root. The tag loads directly from the engine.', 'cookieless-analytics-for-woocommerce' );
			case 'self_target':
				return __( 'The WordPress proxy is chosen, but the engine URL is this site\'s own address. The tag loads directly from the engine.', 'cookieless-analytics-for-woocommerce' );
		}
		return __( 'The WordPress proxy is chosen, but Test connection has not confirmed the proxy secret for this site key yet. The tag loads directly from the engine.', 'cookieless-analytics-for-woocommerce' );
	}

	/**
	 * Rows of the panel.
	 *
	 * @param Options         $options    Settings and secrets.
	 * @param QueueStats|null $stats      Queue figures; null while no queue exists.
	 * @param array|null      $last_check Last result of ConnectionCheck::run(), cleaned.
	 * @param int             $now        Current time.
	 * @param array           $proxy_notes Notes of the proxy module (`Proxy\Boot::status_notes()`), text by code.
	 * @return list<array{label: string, value: string, level: string}>
	 */
	public static function rows( Options $options, ?QueueStats $stats, ?array $last_check, int $now, array $proxy_notes = array() ): array {
		$rows     = array();
		$contract = $options->contract();
		$at       = $options->contract_checked_at();

		if ( null === $contract ) {
			$rows[] = self::row( __( 'Engine', 'cookieless-analytics-for-woocommerce' ), __( 'Not connected. Enter the engine URL and the client site key, then run Test connection.', 'cookieless-analytics-for-woocommerce' ), self::LEVEL_WARNING );
		} else {
			$rows[] = self::row(
				__( 'Engine', 'cookieless-analytics-for-woocommerce' ),
				/* translators: 1: engine origin, 2: time since the check, for example "5 minutes". */
				sprintf( __( '%1$s, discovery answer from %2$s ago', 'cookieless-analytics-for-woocommerce' ), (string) $options->get( 'engine_url' ), self::age( max( 0, $now - $at ) ) ),
				self::LEVEL_OK
			);
			$rows[] = self::row(
				__( 'Discovered', 'cookieless-analytics-for-woocommerce' ),
				/* translators: 1: script path, 2: event path, 3: namespace. */
				sprintf( __( 'script %1$s, events %2$s, namespace %3$s', 'cookieless-analytics-for-woocommerce' ), $contract->script_path, $contract->collect_path, $contract->namespace ),
				self::LEVEL_INFO
			);
			$rows[] = self::row(
				__( 'Proxy capability', 'cookieless-analytics-for-woocommerce' ),
				$contract->supports_proxy() ? __( 'Yes', 'cookieless-analytics-for-woocommerce' ) : __( 'No (engine older than 1.4.0)', 'cookieless-analytics-for-woocommerce' ),
				self::LEVEL_INFO
			);
		}

		$rows = array_merge( $rows, self::check_rows( $last_check, $now ) );

		$reason = self::proxy_fallback_reason( $options, $proxy_notes );
		$rows[] = self::tag_row( $options, in_array( $reason, self::PROXY_OFF_NOTES, true ) );

		if ( '' !== $reason ) {
			$code   = (string) array_search( $reason, self::PROXY_OFF_NOTES, true );
			$text   = '' !== $code && is_string( $proxy_notes[ $code ] ?? null ) && '' !== $proxy_notes[ $code ] ? $proxy_notes[ $code ] : self::proxy_fallback_text( $reason );
			$rows[] = self::row( __( 'Proxy', 'cookieless-analytics-for-woocommerce' ), $text, self::LEVEL_WARNING );
		}
		foreach ( $proxy_notes as $code => $text ) {
			if ( ! isset( self::PROXY_OFF_NOTES[ $code ] ) && is_string( $text ) && '' !== $text ) {
				$rows[] = self::row( __( 'Last proxy problem', 'cookieless-analytics-for-woocommerce' ), $text, self::LEVEL_WARNING );
			}
		}

		$rows[] = self::row( __( 'API key', 'cookieless-analytics-for-woocommerce' ), self::secret_text( $options->api_key_state(), $options->api_key_prefix() ), self::secret_level( $options->api_key_state() ) );
		if ( SettingsSchema::proxy_offered( $options ) ) {
			$rows[] = self::row( __( 'Proxy secret', 'cookieless-analytics-for-woocommerce' ), self::secret_text( $options->proxy_secret_state(), '' ), self::secret_level( $options->proxy_secret_state() ) );
		}

		return array_merge( $rows, self::queue_rows( $stats, $now ) );
	}

	/**
	 * Rows of the last connection check.
	 *
	 * @param array|null $last_check Last result of ConnectionCheck::run(), cleaned.
	 * @param int        $now        Current time.
	 * @return list<array{label: string, value: string, level: string}>
	 */
	public static function check_rows( ?array $last_check, int $now ): array {
		if ( null === $last_check ) {
			return array();
		}
		$rows = array();
		foreach ( ConnectionCheck::STEPS as $step ) {
			$result = $last_check[ $step ];
			$levels = array(
				ConnectionCheck::OK      => self::LEVEL_OK,
				ConnectionCheck::ERROR   => self::LEVEL_ERROR,
				ConnectionCheck::PENDING => self::LEVEL_WARNING,
			);
			$level  = $levels[ $result['status'] ] ?? self::LEVEL_INFO;
			$rows[] = self::row( self::step_label( $step ), ConnectionCheck::describe( $step, $result ), $level );
		}
		$rows[] = self::row(
			__( 'Last test', 'cookieless-analytics-for-woocommerce' ),
			/* translators: %s: time since the test, for example "5 minutes". */
			sprintf( __( '%s ago', 'cookieless-analytics-for-woocommerce' ), self::age( max( 0, $now - $last_check['at'] ) ) ),
			self::LEVEL_INFO
		);
		return $rows;
	}

	/**
	 * The row of the last "Send test".
	 *
	 * @param array{code: string, at: int}|null $last_test Result from `QueueControl::last_test()`.
	 * @param int                               $now       Current time.
	 * @return list<array{label: string, value: string, level: string}>
	 */
	public static function send_test_rows( ?array $last_test, int $now ): array {
		$label = __( 'Last send test', 'cookieless-analytics-for-woocommerce' );
		if ( null === $last_test ) {
			return array( self::row( $label, __( 'Not run yet.', 'cookieless-analytics-for-woocommerce' ), self::LEVEL_INFO ) );
		}
		$ago  = self::age( max( 0, $now - (int) $last_test['at'] ) );
		$code = (string) $last_test['code'];
		if ( 'ok' === $code ) {
			/* translators: %s: time since the test, for example "5 minutes". */
			return array( self::row( $label, sprintf( __( 'Passed, %s ago', 'cookieless-analytics-for-woocommerce' ), $ago ), self::LEVEL_OK ) );
		}
		if ( 'test_stored' === $code ) {
			/* translators: %s: time since the test, for example "5 minutes". */
			return array( self::row( $label, sprintf( __( 'Unexpected: the engine stored the test event instead of rejecting its reserved name, %s ago', 'cookieless-analytics-for-woocommerce' ), $ago ), self::LEVEL_WARNING ) );
		}
		/* translators: 1: answer code, for example 401 or timeout, 2: time since the test, for example "5 minutes". */
		return array( self::row( $label, sprintf( __( 'Failed (%1$s), %2$s ago', 'cookieless-analytics-for-woocommerce' ), $code, $ago ), self::LEVEL_ERROR ) );
	}

	/**
	 * Prints the panel.
	 *
	 * @param list<array{label: string, value: string, level: string}> $rows Rows from rows().
	 */
	public static function render( array $rows ): void {
		echo '<table class="widefat striped cawp-status"><tbody>';
		foreach ( $rows as $row ) {
			printf(
				'<tr class="cawp-level-%1$s"><th scope="row">%2$s</th><td><span class="cawp-dot" aria-hidden="true"></span> %3$s</td></tr>',
				esc_attr( $row['level'] ),
				esc_html( $row['label'] ),
				esc_html( $row['value'] )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * A duration in words, rounded down to the largest whole unit.
	 *
	 * @param int $seconds Duration.
	 * @return string
	 */
	public static function age( int $seconds ): string {
		if ( $seconds < 60 ) {
			/* translators: %s: number of seconds. */
			return sprintf( _n( '%s second', '%s seconds', $seconds, 'cookieless-analytics-for-woocommerce' ), (string) $seconds );
		}
		if ( $seconds < 3600 ) {
			$n = intdiv( $seconds, 60 );
			/* translators: %s: number of minutes. */
			return sprintf( _n( '%s minute', '%s minutes', $n, 'cookieless-analytics-for-woocommerce' ), (string) $n );
		}
		if ( $seconds < 86400 ) {
			$n = intdiv( $seconds, 3600 );
			/* translators: %s: number of hours. */
			return sprintf( _n( '%s hour', '%s hours', $n, 'cookieless-analytics-for-woocommerce' ), (string) $n );
		}
		$n = intdiv( $seconds, 86400 );
		/* translators: %s: number of days. */
		return sprintf( _n( '%s day', '%s days', $n, 'cookieless-analytics-for-woocommerce' ), (string) $n );
	}

	/**
	 * The tag row: whether the tag is printed and from where.
	 *
	 * @param Options $options Settings.
	 * @param bool    $direct  Whether the tag loads from the engine although the settings report the proxy in effect
	 *                         (the proxy cannot work on this site).
	 * @return array{label: string, value: string, level: string}
	 */
	private static function tag_row( Options $options, bool $direct = false ): array {
		$label = __( 'Script tag', 'cookieless-analytics-for-woocommerce' );
		if ( ! $options->is_configured() ) {
			return self::row( $label, __( 'Not printed: the connection is not set up.', 'cookieless-analytics-for-woocommerce' ), self::LEVEL_WARNING );
		}
		if ( true !== $options->get( 'print_tag' ) ) {
			return self::row( $label, __( 'Not printed by the plugin: "Print the script tag" is off, so another tool adds it.', 'cookieless-analytics-for-woocommerce' ), self::LEVEL_INFO );
		}
		$sources = SettingsSchema::tag_source_labels();
		$source  = $direct ? Options::TAG_DIRECT : $options->effective_tag_source();
		/* translators: %s: tag source, for example "The engine (default)". */
		return self::row( $label, sprintf( __( 'Printed. Source: %s', 'cookieless-analytics-for-woocommerce' ), $sources[ $source ] ?? $source ), self::LEVEL_OK );
	}

	/**
	 * Rows of the order queue.
	 *
	 * @param QueueStats|null $stats Queue figures.
	 * @param int             $now   Current time.
	 * @return list<array{label: string, value: string, level: string}>
	 */
	private static function queue_rows( ?QueueStats $stats, int $now ): array {
		$label = __( 'Order queue', 'cookieless-analytics-for-woocommerce' );
		if ( null === $stats ) {
			return array( self::row( $label, __( 'No order queue: WooCommerce is not active, or its order reporting has not started.', 'cookieless-analytics-for-woocommerce' ), self::LEVEL_INFO ) );
		}
		$rows   = array();
		$counts = $stats->counts;
		$rows[] = self::row(
			$label,
			/* translators: 1: rows waiting, 2: rows sent, 3: rows failed, 4: rows skipped. */
			sprintf( __( '%1$d waiting, %2$d sent, %3$d failed, %4$d skipped', 'cookieless-analytics-for-woocommerce' ), $stats->waiting(), $counts['sent'], $counts['failed'], $counts['skipped'] ),
			$stats->paused ? self::LEVEL_ERROR : ( $counts['failed'] > 0 ? self::LEVEL_WARNING : self::LEVEL_OK )
		);
		if ( $stats->paused ) {
			$rows[] = self::row( __( 'Queue state', 'cookieless-analytics-for-woocommerce' ), __( 'Paused because the engine refused the API key, the site id or the site, or answered with a redirect. Check the Connection tab. The queue checks the key again on its own one hour after the pause, then at doubling intervals up to once a day, and resumes when the check passes; a new pause within an hour of such a resume continues the doubling; a passing Send test, or a Test connection whose API key step and key check pass, resumes it at once.', 'cookieless-analytics-for-woocommerce' ), self::LEVEL_ERROR );
		}
		$age = $stats->oldest_age( $now );
		if ( null !== $age ) {
			$rows[] = self::row(
				__( 'Oldest waiting entry', 'cookieless-analytics-for-woocommerce' ),
				/* translators: %s: age, for example "5 minutes". */
				sprintf( __( '%s old', 'cookieless-analytics-for-woocommerce' ), self::age( $age ) ),
				$age > self::STALE_AFTER ? self::LEVEL_WARNING : self::LEVEL_INFO
			);
		}
		if ( '' !== $stats->last_error ) {
			$value = null === $stats->last_error_at
				? $stats->last_error
				/* translators: 1: error code, 2: time since the error, for example "5 minutes". */
				: sprintf( __( '%1$s, %2$s ago', 'cookieless-analytics-for-woocommerce' ), $stats->last_error, self::age( max( 0, $now - $stats->last_error_at ) ) );
			$rows[] = self::row( __( 'Last error', 'cookieless-analytics-for-woocommerce' ), $value, self::LEVEL_WARNING );
		}
		if ( $stats->unlisted_currency > 0 ) {
			$rows[] = self::row(
				__( 'Unlisted currency', 'cookieless-analytics-for-woocommerce' ),
				/* translators: %d: number of orders. */
				sprintf( _n( '%d order not reported: the engine does not accept its currency', '%d orders not reported: the engine does not accept their currency', $stats->unlisted_currency, 'cookieless-analytics-for-woocommerce' ), $stats->unlisted_currency ),
				self::LEVEL_WARNING
			);
		}
		$share = $stats->unattributed_share();
		if ( null !== $share ) {
			$rows[] = self::row(
				__( 'Orders without session', 'cookieless-analytics-for-woocommerce' ),
				/* translators: 1: percentage, 2: purchases without session, 3: purchases reported. */
				sprintf( __( '%1$d%% (%2$d of %3$d reported purchases)', 'cookieless-analytics-for-woocommerce' ), (int) round( $share * 100 ), $stats->unattributed, $stats->reported ),
				self::LEVEL_INFO
			);
		}
		return $rows;
	}

	/**
	 * Label of a connection check step.
	 *
	 * @param string $step Step name.
	 * @return string
	 */
	private static function step_label( string $step ): string {
		switch ( $step ) {
			case ConnectionCheck::STEP_DISCOVERY:
				return __( 'Test: discovery', 'cookieless-analytics-for-woocommerce' );
			case ConnectionCheck::STEP_API_KEY:
				return __( 'Test: API key', 'cookieless-analytics-for-woocommerce' );
		}
		return __( 'Test: proxy secret', 'cookieless-analytics-for-woocommerce' );
	}

	/**
	 * Text for a secret state; never contains the secret.
	 *
	 * @param string $state  One of the `Options::SECRET_*` constants.
	 * @param string $prefix Public prefix to show (API key only), or empty.
	 * @return string
	 */
	public static function secret_text( string $state, string $prefix ): string {
		switch ( $state ) {
			case Options::SECRET_CONSTANT:
				return '' === $prefix
					? __( 'Set in wp-config.php', 'cookieless-analytics-for-woocommerce' )
					/* translators: %s: the 8 character public prefix of the API key. */
					: sprintf( __( 'Set in wp-config.php (%s...)', 'cookieless-analytics-for-woocommerce' ), $prefix );
			case Options::SECRET_STORED:
				return '' === $prefix
					? __( 'Stored encrypted', 'cookieless-analytics-for-woocommerce' )
					/* translators: %s: the 8 character public prefix of the API key. */
					: sprintf( __( 'Stored encrypted (%s...)', 'cookieless-analytics-for-woocommerce' ), $prefix );
			case Options::SECRET_UNREADABLE:
				return __( 'Stored, but it can no longer be read (the site salts changed). Enter it again.', 'cookieless-analytics-for-woocommerce' );
			case Options::SECRET_INVALID_CONSTANT:
				return __( 'The constant in wp-config.php does not have the right form.', 'cookieless-analytics-for-woocommerce' );
		}
		return __( 'Not set', 'cookieless-analytics-for-woocommerce' );
	}

	/**
	 * Level for a secret state.
	 *
	 * @param string $state One of the `Options::SECRET_*` constants.
	 * @return string
	 */
	private static function secret_level( string $state ): string {
		switch ( $state ) {
			case Options::SECRET_CONSTANT:
			case Options::SECRET_STORED:
				return self::LEVEL_OK;
			case Options::SECRET_NONE:
				return self::LEVEL_INFO;
		}
		return self::LEVEL_ERROR;
	}

	/**
	 * One row.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $level LEVEL_* constant.
	 * @return array{label: string, value: string, level: string}
	 */
	private static function row( string $label, string $value, string $level ): array {
		return array(
			'label' => $label,
			'value' => $value,
			'level' => $level,
		);
	}
}
