<?php
/**
 * Markup of the opt-out control.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Frontend\OptOutRenderer;
use Infinitnet\CookielessAnalyticsWP\Frontend\OptOutShortcode;
use PHPUnit\Framework\TestCase;

final class OptOutRendererTest extends TestCase {

	private const DEFAULTS = array(
		'off' => 'Stop counting my visits',
		'on'  => 'Count my visits again',
	);

	private function renderer( array $settings = array(), string $note = '', string $name_space = '__ec' ): OptOutRenderer {
		return new OptOutRenderer(
			static fn(): Names => new Names( $name_space ),
			static fn(): array => $settings,
			static fn(): array => self::DEFAULTS,
			static fn(): string => $note
		);
	}

	public function test_default_markup(): void {
		self::assertSame(
			'<button type="button" class="wp-element-button cawp-optout" data-ec-optout data-ec-optout-off="Stop counting my visits" data-ec-optout-on="Count my visits again">Stop counting my visits</button>',
			$this->renderer()->render( '', '' )
		);
	}

	public function test_prefix_follows_the_namespace(): void {
		$html = $this->renderer( array(), '', '__shop' )->render( '', '' );
		self::assertStringContainsString( ' data-shop-optout data-shop-optout-off="', $html );
		self::assertStringContainsString( ' data-shop-optout-on="', $html );
		self::assertStringNotContainsString( 'data-ec-', $html );
	}

	public function test_label_order_attribute_then_setting_then_default(): void {
		$settings = array(
			'optout_label_off' => 'Do not count me',
			'optout_label_on'  => '',
		);
		$html     = $this->renderer( $settings )->render( '', '' );
		self::assertStringContainsString( 'data-ec-optout-off="Do not count me"', $html );
		self::assertStringContainsString( 'data-ec-optout-on="Count my visits again"', $html );
		self::assertStringEndsWith( '>Do not count me</button>', $html );

		$html = $this->renderer( $settings )->render( 'Leave me out', 'Count me' );
		self::assertStringContainsString( 'data-ec-optout-off="Leave me out"', $html );
		self::assertStringContainsString( 'data-ec-optout-on="Count me"', $html );

		self::assertSame(
			array(
				'off' => 'Do not count me',
				'on'  => 'Count my visits again',
			),
			$this->renderer( $settings )->labels()
		);
	}

	public function test_labels_are_plain_text_and_escaped(): void {
		$html = $this->renderer()->render( '<b>Stop</b> "now" & <script>x</script>', "It's   back" );
		self::assertStringContainsString( 'data-ec-optout-off="Stop &quot;now&quot; &amp; x"', $html );
		self::assertStringContainsString( 'data-ec-optout-on="It&apos;s back"', $html );
		self::assertStringNotContainsString( '<b>', $html );
		self::assertStringNotContainsString( '<script', $html );
	}

	public function test_entities_are_not_double_encoded(): void {
		$html = $this->renderer()->render( 'Tom &amp; Jerry', '' );
		self::assertStringContainsString( 'data-ec-optout-off="Tom &amp; Jerry"', $html );
	}

	public function test_labels_are_cut_to_64(): void {
		$label = OptOutRenderer::clean_label( str_repeat( 'a', 70 ) );
		self::assertSame( 64, strlen( $label ) );
		self::assertSame( '', OptOutRenderer::clean_label( array( 'x' ) ) );
		self::assertSame( '', OptOutRenderer::clean_label( null ) );
		self::assertSame( '5', OptOutRenderer::clean_label( 5 ) );
		self::assertSame( 'Default', OptOutRenderer::first_label( '   ', '<i></i>', 'Default' ) );
	}

	public function test_classes_and_style(): void {
		$html = $this->renderer()->render( '', '', array( 'has-background', 'is-x' ), 'padding-top:4px' );
		self::assertStringStartsWith( '<button type="button" class="wp-element-button cawp-optout has-background is-x" style="padding-top:4px" data-ec-optout ', $html );
		$html = OptOutRenderer::button( new Names(), 'a', 'b', array( 'x"onclick="y', 'cawp-optout' ) );
		self::assertStringContainsString( 'class="wp-element-button cawp-optout xonclicky"', $html );
	}

	public function test_clean_classes(): void {
		self::assertSame( array( 'a', 'b-c', 'd_e' ), OptOutRenderer::clean_classes( ' a  b-c d_e a ' ) );
		self::assertSame( array( 'xy' ), OptOutRenderer::clean_classes( array( 'x<>y', '', 3 ) ) );
		self::assertSame( array( 'ab' ), OptOutRenderer::clean_classes( 'a%20b' ) );
		self::assertSame( array(), OptOutRenderer::clean_classes( null ) );
		self::assertCount( 10, OptOutRenderer::clean_classes( implode( ' ', range( 'a', 'z' ) ) ) );
	}

	public function test_note_follows_the_button(): void {
		$html = $this->renderer( array(), 'Only you see this <note> & more' )->render( '', '' );
		self::assertStringEndsWith( '</button><small class="cawp-optout-note" style="display:block">Only you see this &lt;note&gt; &amp; more</small>', $html );
	}

	public function test_public_names_avoid_blocked_words(): void {
		self::assertTrue( Names::is_neutral( OptOutRenderer::CSS_CLASS ) );
		self::assertTrue( Names::is_neutral( OptOutRenderer::NOTE_CLASS ) );
		self::assertTrue( Names::is_neutral( $this->renderer()->render( '', '' ) ) );
	}

	public function test_shortcode_attributes(): void {
		self::assertSame(
			array(
				'label'     => '',
				'label_out' => '',
				'class'     => '',
			),
			OptOutShortcode::attributes( '' )
		);
		self::assertSame(
			array(
				'label'     => 'A',
				'label_out' => 'B',
				'class'     => 'c',
			),
			OptOutShortcode::attributes(
				array(
					'label'     => 'A',
					'label_out' => 'B',
					'class'     => 'c',
					'onclick'   => 'x',
				)
			)
		);
	}

	public function test_shortcode_renders_through_the_renderer(): void {
		$shortcode = new OptOutShortcode( $this->renderer(), static fn(): bool => false );
		self::assertSame(
			'<button type="button" class="wp-element-button cawp-optout my-btn" data-ec-optout data-ec-optout-off="Opt out" data-ec-optout-on="Opt in">Opt out</button>',
			$shortcode->render(
				array(
					'label'     => 'Opt out',
					'label_out' => 'Opt in',
					'class'     => 'my-btn',
				)
			)
		);
		self::assertStringContainsString( '>Stop counting my visits<', $shortcode->render( '' ) );
		self::assertSame( 'cookieless_analytics_optout', OptOutShortcode::TAG );
	}

	public function test_shortcode_is_empty_in_feeds(): void {
		$shortcode = new OptOutShortcode( $this->renderer(), static fn(): bool => true );
		self::assertSame( '', $shortcode->render( array() ) );
	}
}
