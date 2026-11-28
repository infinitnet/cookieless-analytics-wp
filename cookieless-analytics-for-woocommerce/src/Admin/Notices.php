<?php
/**
 * Admin notices about setup problems.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;

/**
 * Decides which notices a user who can manage options sees. Errors (a paused queue, a secret that no longer
 * decrypts, an invalid constant) show on every admin screen; warnings and hints only on the dashboard, the plugins
 * screen and the plugin's own page. Messages never contain a secret.
 */
final class Notices {

	public const TYPE_ERROR   = 'error';
	public const TYPE_WARNING = 'warning';
	public const TYPE_INFO    = 'info';

	/** Screens that show every notice; other screens only show errors. */
	public const SCREENS = array( 'dashboard', 'plugins', 'settings_page_' . SettingsSchema::PAGE );

	/**
	 * Notices for the current state.
	 *
	 * @param Options         $options          Settings and secrets.
	 * @param QueueStats|null $stats            Queue figures; null while no queue exists.
	 * @param int             $now              Current time.
	 * @param bool            $site_https       Whether the site's home URL uses https.
	 * @param bool            $woo              Whether the WooCommerce module is active.
	 * @param bool            $crypto_available Whether secrets can be encrypted.
	 * @return list<array{type: string, code: string}>
	 */
	public static function collect( Options $options, ?QueueStats $stats, int $now, bool $site_https, bool $woo, bool $crypto_available ): array {
		$out = array();

		if ( null !== $stats && $stats->paused ) {
			$out[] = self::notice( self::TYPE_ERROR, 'queue_paused' );
		}
		$states = array( $options->api_key_state(), $options->proxy_secret_state() );
		if ( in_array( Options::SECRET_UNREADABLE, $states, true ) ) {
			$out[] = self::notice( self::TYPE_ERROR, 'secret_unreadable' );
		}
		if ( in_array( Options::SECRET_INVALID_CONSTANT, $states, true ) ) {
			$out[] = self::notice( self::TYPE_ERROR, 'invalid_constant' );
		}

		if ( ! $options->is_configured() ) {
			$out[] = self::notice( self::TYPE_INFO, 'not_configured' );
		}
		if ( ! $site_https ) {
			$out[] = self::notice( self::TYPE_WARNING, 'not_https' );
		}
		if ( '' !== StatusPanel::proxy_fallback_reason( $options ) ) {
			$out[] = self::notice( self::TYPE_WARNING, 'proxy_fallback' );
		}
		if ( null !== $stats && ! $stats->paused ) {
			$age = $stats->oldest_age( $now );
			if ( null !== $age && $age > StatusPanel::STALE_AFTER ) {
				$out[] = self::notice( self::TYPE_WARNING, 'queue_stale' );
			}
		}
		if ( null !== $stats && $stats->unlisted_currency > 0 ) {
			$out[] = self::notice( self::TYPE_WARNING, 'unlisted_currency' );
		}
		if ( $woo && true === $options->get( 'send_orders' ) && Options::SECRET_NONE === $options->api_key_state() && $options->is_configured() ) {
			$out[] = self::notice( self::TYPE_WARNING, 'no_api_key' );
		}
		if ( ! $crypto_available && Options::SECRET_CONSTANT !== $options->api_key_state() ) {
			$out[] = self::notice( self::TYPE_WARNING, 'no_crypto' );
		}
		return $out;
	}

	/**
	 * Keeps the notices a screen shows.
	 *
	 * @param list<array{type: string, code: string}> $notices   From collect().
	 * @param string                                  $screen_id Current screen id.
	 * @return list<array{type: string, code: string}>
	 */
	public static function for_screen( array $notices, string $screen_id ): array {
		if ( in_array( $screen_id, self::SCREENS, true ) ) {
			return $notices;
		}
		return array_values( array_filter( $notices, static fn( array $n ): bool => self::TYPE_ERROR === $n['type'] ) );
	}

	/**
	 * Message of a notice.
	 *
	 * @param string $code Notice code.
	 * @return string
	 */
	public static function message( string $code ): string {
		switch ( $code ) {
			case 'queue_paused':
				return __( 'Order reporting is paused: the engine refused the API key, the site id or the site. The orders wait in the queue.', 'cookieless-analytics-for-woocommerce' );
			case 'secret_unreadable':
				return __( 'A stored secret can no longer be read, usually because the site salts changed. Enter the API key or the proxy secret again.', 'cookieless-analytics-for-woocommerce' );
			case 'invalid_constant':
				return __( 'CAWP_API_KEY or CAWP_PROXY_KEY in wp-config.php does not have the right form, so it is not used.', 'cookieless-analytics-for-woocommerce' );
			case 'not_configured':
				return __( 'Enter the engine URL and the client site key, then run Test connection. Until then no script tag is printed.', 'cookieless-analytics-for-woocommerce' );
			case 'not_https':
				return __( 'This site does not use https. The engine drops events from a site that is not served over https.', 'cookieless-analytics-for-woocommerce' );
			case 'proxy_fallback':
				return __( 'The WordPress proxy is chosen but not in effect, so the tag loads directly from the engine. See the Status tab for the reason.', 'cookieless-analytics-for-woocommerce' );
			case 'queue_stale':
				return __( 'Order reports have been waiting for more than six hours. Check that WP-Cron and Action Scheduler run; a session id older than one day can no longer be attached.', 'cookieless-analytics-for-woocommerce' );
			case 'no_api_key':
				return __( 'No API key is set, so orders are not reported. Create a key with the scope write:events for this site.', 'cookieless-analytics-for-woocommerce' );
			case 'unlisted_currency':
				return __( 'Some orders were not reported because the engine does not accept their currency. The Status tab shows how many.', 'cookieless-analytics-for-woocommerce' );
			case 'no_crypto':
				return __( 'This site cannot encrypt secrets. Define CAWP_API_KEY (and CAWP_PROXY_KEY for the proxy) in wp-config.php.', 'cookieless-analytics-for-woocommerce' );
		}
		return '';
	}

	/**
	 * Prints notices.
	 *
	 * @param list<array{type: string, code: string}> $notices      Notices to show.
	 * @param string                                  $settings_url URL of the settings page.
	 */
	public static function render( array $notices, string $settings_url ): void {
		foreach ( $notices as $notice ) {
			$message = self::message( $notice['code'] );
			if ( '' === $message ) {
				continue;
			}
			printf(
				'<div class="notice notice-%1$s" data-cawp-notice="%2$s"><p><strong>%3$s</strong> %4$s <a href="%5$s">%6$s</a></p></div>',
				esc_attr( $notice['type'] ),
				esc_attr( $notice['code'] ),
				esc_html__( 'Cookieless Analytics:', 'cookieless-analytics-for-woocommerce' ),
				esc_html( $message ),
				esc_url( $settings_url ),
				esc_html__( 'Settings', 'cookieless-analytics-for-woocommerce' )
			);
		}
	}

	/**
	 * One notice.
	 *
	 * @param string $type TYPE_* constant.
	 * @param string $code Code.
	 * @return array{type: string, code: string}
	 */
	private static function notice( string $type, string $code ): array {
		return array(
			'type' => $type,
			'code' => $code,
		);
	}
}
