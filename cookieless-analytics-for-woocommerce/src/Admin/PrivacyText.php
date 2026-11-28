<?php
/**
 * Suggested text for the site's privacy policy.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

/**
 * Registers a suggested privacy policy section with `wp_add_privacy_policy_content()`. It names the engine host,
 * says that no cookie is set and that nothing is stored on the device unless the visitor uses the opt-out control,
 * points to that control, lists what is sent for an order and says how long a session id waits with an order
 * report. It states facts of this plugin and of the engine's documented privacy model only; whether a site needs
 * consent is a separate, country dependent question the text does not answer.
 */
final class PrivacyText {

	/**
	 * Registers the text. Call on `admin_init`.
	 *
	 * @param string $engine_origin Engine origin from the settings, or empty.
	 * @param bool   $woo           Whether WooCommerce is active, which adds the order paragraph.
	 * @param bool   $skip_objected Setting "Do not report orders of visitors who objected".
	 * @param string $optout_label  Label of the opt-out control from the settings, or empty for the default.
	 * @param bool   $proxy         Whether page events go through the WordPress proxy.
	 */
	public static function register( string $engine_origin, bool $woo, bool $skip_objected = false, string $optout_label = '', bool $proxy = false ): void {
		wp_add_privacy_policy_content(
			__( 'Cookieless Analytics for WooCommerce', 'cookieless-analytics-for-woocommerce' ),
			self::content( $engine_origin, $woo, $skip_objected, $optout_label, $proxy )
		);
	}

	/**
	 * The policy text as HTML.
	 *
	 * @param string $engine_origin Engine origin, or empty.
	 * @param bool   $woo           Whether to include the order paragraph.
	 * @param bool   $skip_objected Whether orders of visitors who objected are left out.
	 * @param string $optout_label  Label of the opt-out control, or empty for the default.
	 * @param bool   $proxy         Whether page events go through the WordPress proxy.
	 * @return string
	 */
	public static function content( string $engine_origin, bool $woo, bool $skip_objected = false, string $optout_label = '', bool $proxy = false ): string {
		$label = '' === trim( $optout_label ) ? __( 'Stop counting my visits', 'cookieless-analytics-for-woocommerce' ) : trim( $optout_label );
		$host  = self::host( $engine_origin );
		$html  = '<p class="privacy-policy-tutorial">' . esc_html__( 'This text describes what the plugin and the analytics engine it connects to do. Check it against your engine and store settings, add the legal basis that applies to your site, and put the opt-out control on this page with the shortcode [cookieless_analytics_optout] or the opt-out block.', 'cookieless-analytics-for-woocommerce' ) . '</p>';

		$html .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'cookieless-analytics-for-woocommerce' ) . ' </strong>';
		$html .= '' === $host
			? esc_html__( 'We measure visits to this site with Cookieless Analytics, which runs on a server we control.', 'cookieless-analytics-for-woocommerce' )
			/* translators: %s: host name of the analytics engine, for example www.example.com. */
			: esc_html( sprintf( __( 'We measure visits to this site with Cookieless Analytics, which runs on a server we control at %s.', 'cookieless-analytics-for-woocommerce' ), $host ) );
		$html .= ' ' . esc_html__( 'It sets no cookies and stores nothing on your device, unless you use the opt-out control described below. To count visits it receives the address of the page, the referring page, your browser, operating system and device class, your language, your country and how long and how far you view the page. Your IP address is shortened and, together with your browser family, turned into a key that changes every day; neither your IP address nor your full user agent is stored.', 'cookieless-analytics-for-woocommerce' ) . '</p>';

		if ( $proxy ) {
			$html .= '<p>' . esc_html__( 'Your browser sends these data to our WordPress server, which forwards them with your IP address to the analytics engine. WordPress does not store your IP address; to limit the request rate it keeps a keyed hash of it, under a key that changes every day, for about 100 seconds after your last page event.', 'cookieless-analytics-for-woocommerce' ) . '</p>';
		}

		/* translators: %s: label of the opt-out control, for example "Stop counting my visits". */
		$html .= '<p>' . esc_html( sprintf( __( 'You can stop the counting of your visits with the "%s" control on this page. It keeps one flag in your browser\'s local storage on this site; while the flag is set, your browser sends nothing. Use the control again to remove the flag. Depending on our settings, a browser that sends Global Privacy Control is not counted either.', 'cookieless-analytics-for-woocommerce' ), $label ) ) . '</p>';

		if ( $woo ) {
			$html .= '<p>' . esc_html__( 'When you place an order, our server reports it to the analytics engine: the order amount and currency, the order time, an order reference made of the order\'s internal id in our shop and a keyed hash, tax, shipping and discount totals, coupon codes, payment and shipping method, and the products with quantity and price. Your name, email address, postal address and payment details are never sent. To link the order to your visit, the session id of your visit waits with the order report and is used for at most 24 hours; a scheduled job then deletes it.', 'cookieless-analytics-for-woocommerce' ) . ' ';
			$html .= ( $skip_objected
				? esc_html__( 'If you used the opt-out control, or we honor your browser\'s Global Privacy Control signal, your order is not reported, and neither are the renewals of a subscription you bought that way.', 'cookieless-analytics-for-woocommerce' )
				: esc_html__( 'If you used the opt-out control, or we honor your browser\'s Global Privacy Control signal, only the order amount and currency, the order time and the order reference are reported, with no link to your visit, and the same holds for the renewals of a subscription you bought that way. Later refunds of such an order are still reported with their amount, currency and time, and a cancellation with the order reference only.', 'cookieless-analytics-for-woocommerce' ) ) . ' ';
			$html .= esc_html__( 'We can take an objection into account only for an order placed during a visit to this site while your opt-out was set or your browser sent the signal. Orders placed in other ways, for example by our staff, or before we set up this measurement, are reported as described above when they count, and so are the renewals of subscriptions bought that way.', 'cookieless-analytics-for-woocommerce' ) . '</p>';
			$html .= '<p>' . esc_html__( 'While you shop, the cart events of your visit wait on our server next to your cart session for at most 30 minutes, and the session id of your visit is used there for at most 24 hours.', 'cookieless-analytics-for-woocommerce' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Host name of an origin.
	 *
	 * @param string $origin Origin such as `https://www.example.com`.
	 * @return string Empty when there is none.
	 */
	private static function host( string $origin ): string {
		if ( '' === $origin ) {
			return '';
		}
		$host = wp_parse_url( $origin, PHP_URL_HOST );
		return is_string( $host ) ? $host : '';
	}
}
