<?php
/**
 * Suggested privacy policy text.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Admin\PrivacyText;

final class PrivacyTextTest extends AdminTestCase {

	public function test_text_names_the_engine_host_and_the_facts(): void {
		$html = PrivacyText::content( 'https://engine.example.com', false );

		self::assertStringContainsString( 'at engine.example.com.', $html );
		self::assertStringContainsString( 'sets no cookies', $html );
		self::assertStringContainsString( 'unless you use the opt-out control', $html );
		self::assertStringContainsString( 'Stop counting my visits', $html );
		self::assertStringContainsString( '[cookieless_analytics_optout]', $html );
		self::assertStringNotContainsString( 'order', strtolower( strip_tags( substr( $html, (int) strpos( $html, 'Suggested text' ) ) ) ) );
	}

	public function test_store_paragraph_lists_what_an_order_sends(): void {
		$html = PrivacyText::content( 'https://engine.example.com', true );

		self::assertStringContainsString( 'order amount and currency', $html );
		self::assertStringContainsString( 'an order reference made of the order\'s internal id in our shop and a keyed hash', html_entity_decode( $html, ENT_QUOTES ) );
		self::assertStringNotContainsString( 'order number', $html, 'the reference holds the internal id, which a numbering plugin can show differently' );
		self::assertStringNotContainsString( 'one-way', $html, 'the reference starts with the plain order id' );
		self::assertStringNotContainsString( 'cannot be traced back', $html );
		self::assertStringContainsString( 'used for at most 24 hours; a scheduled job then deletes it', $html );
		self::assertStringContainsString( 'next to your cart session for at most 30 minutes, and the session id of your visit is used there for at most 24 hours', $html );
		self::assertStringContainsString( 'never sent', $html );
	}

	public function test_store_paragraph_says_what_an_objection_means_for_an_order(): void {
		$default = html_entity_decode( PrivacyText::content( 'https://engine.example.com', true ), ENT_QUOTES );
		self::assertStringContainsString( 'only the order amount and currency, the order time and the order reference are reported, with no link to your visit, and the same holds for the renewals of a subscription you bought that way', $default );
		self::assertStringNotContainsString( 'your order is not reported', $default );
		// Refunds and cancellations of such an order are still sent.
		self::assertStringContainsString( 'Later refunds of such an order are still reported with their amount, currency and time, and a cancellation with the order reference only.', $default );

		$skip = html_entity_decode( PrivacyText::content( 'https://engine.example.com', true, true ), ENT_QUOTES );
		self::assertStringContainsString( 'your order is not reported, and neither are the renewals of a subscription you bought that way', $skip );
		self::assertStringNotContainsString( 'only the order amount', $skip );
		self::assertStringNotContainsString( 'Later refunds', $skip, 'an order that was never reported sends no refund either' );

		self::assertStringNotContainsString( 'opt-out control, or we honor', PrivacyText::content( 'https://engine.example.com', false, true ), 'no order sentence without WooCommerce' );
	}

	public function test_store_paragraph_says_where_an_objection_cannot_be_known(): void {
		foreach ( array( false, true ) as $skip ) {
			$html = html_entity_decode( PrivacyText::content( 'https://engine.example.com', true, $skip ), ENT_QUOTES );
			self::assertStringContainsString( 'We can take an objection into account only for an order placed during a visit to this site while your opt-out was set or your browser sent the signal. Orders placed in other ways, for example by our staff, or before we set up this measurement, are reported as described above when they count, and so are the renewals of subscriptions bought that way.', $html );
		}
	}

	public function test_proxy_paragraph_only_in_proxy_mode(): void {
		self::assertStringNotContainsString( 'keyed hash of it', PrivacyText::content( 'https://engine.example.com', true ) );
		$html = PrivacyText::content( 'https://engine.example.com', true, false, '', true );
		self::assertStringContainsString( 'forwards them with your IP address to the analytics engine', $html );
		self::assertStringContainsString( 'for about 100 seconds after your last page event', $html );
	}

	public function test_text_names_the_configured_control_label(): void {
		$html = PrivacyText::content( 'https://engine.example.com', false, false, 'Do not count me' );
		self::assertStringContainsString( 'with the &quot;Do not count me&quot; control', $html );
		self::assertStringNotContainsString( 'Stop counting my visits', $html );
		self::assertStringContainsString( '&quot;Stop counting my visits&quot; control', PrivacyText::content( '', false, false, '  ' ) );
		self::assertStringContainsString( '&lt;b&gt;', PrivacyText::content( '', false, false, '<b>' ), 'the label is escaped' );
	}

	public function test_text_makes_no_blanket_claims(): void {
		$text = strtolower( strip_tags( PrivacyText::content( 'https://engine.example.com', true ) ) );

		foreach ( array( 'no personal data', 'no consent', 'without consent', 'reads nothing', 'gdpr compliant', 'no banner' ) as $claim ) {
			self::assertStringNotContainsString( $claim, $text );
		}
		self::assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', $text );
	}

	public function test_text_without_engine(): void {
		$html = PrivacyText::content( '', false );

		self::assertStringContainsString( 'runs on a server we control.', $html );
		self::assertStringNotContainsString( ' at .', $html );
	}

	public function test_register_adds_the_policy_text(): void {
		PrivacyText::register( 'https://engine.example.com', true );

		self::assertCount( 1, WpStub::$privacy );
		self::assertSame( 'Infinitnet Cookieless Analytics for WooCommerce', WpStub::$privacy[0][0] );
		self::assertStringContainsString( 'engine.example.com', WpStub::$privacy[0][1] );
	}
}
