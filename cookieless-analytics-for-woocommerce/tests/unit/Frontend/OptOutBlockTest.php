<?php
/**
 * The dynamic opt-out block.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Frontend\OptOutBlock;
use Infinitnet\CookielessAnalyticsWP\Frontend\OptOutRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OptOutBlockTest extends TestCase {

	private static function dir(): string {
		return CAWP_TESTS_PLUGIN_DIR . '/assets/blocks/opt-out';
	}

	private static function metadata(): array {
		$data = json_decode( (string) file_get_contents( self::dir() . '/block.json' ), true );
		self::assertIsArray( $data );
		return $data;
	}

	private function block( bool $feed = false, string $note = '' ): OptOutBlock {
		$renderer = new OptOutRenderer(
			static fn(): Names => new Names(),
			static fn(): array => array(),
			static fn(): array => array(
				'off' => 'Stop counting my visits',
				'on'  => 'Count my visits again',
			),
			static fn(): string => $note
		);
		return new OptOutBlock( $renderer, self::dir(), static fn(): bool => $feed );
	}

	public function test_block_json_matches_the_code(): void {
		$meta = self::metadata();
		self::assertSame( 3, $meta['apiVersion'] );
		self::assertSame( OptOutBlock::NAME, $meta['name'] );
		self::assertSame( OptOutBlock::EDITOR_HANDLE, $meta['editorScript'], 'a handle, not a file: nothing is requested from the plugin directory' );
		self::assertSame( 'cookieless-analytics-for-woocommerce', $meta['textdomain'] );
		self::assertArrayNotHasKey( 'render', $meta, 'rendered by render_callback' );
		self::assertArrayNotHasKey( 'script', $meta );
		self::assertArrayNotHasKey( 'viewScript', $meta );
		self::assertArrayNotHasKey( 'style', $meta );
		self::assertSame( array( 'label', 'labelOut' ), array_keys( $meta['attributes'] ) );
		self::assertSame( array( 'left', 'center', 'right' ), $meta['supports']['align'] );
		self::assertTrue( $meta['supports']['color']['__experimentalSkipSerialization'] );
		self::assertTrue( $meta['supports']['typography']['__experimentalSkipSerialization'] );
		self::assertSame( array( 'padding' ), $meta['supports']['spacing']['__experimentalSkipSerialization'] );
		self::assertTrue( $meta['supports']['spacing']['margin'] );
	}

	public function test_public_names_avoid_blocked_words(): void {
		$meta = self::metadata();
		foreach ( array( $meta['name'], OptOutBlock::WRAPPER_CLASS, OptOutBlock::EDITOR_HANDLE, OptOutBlock::EDITOR_DATA ) as $name ) {
			self::assertTrue( Names::is_neutral( $name ), $name );
		}
		self::assertSame( 'wp-block-' . str_replace( '/', '-', OptOutBlock::NAME ), OptOutBlock::WRAPPER_CLASS );
	}

	public function test_editor_script_is_plain_and_inline_safe(): void {
		$code = (string) file_get_contents( self::dir() . '/editor.js' );
		self::assertStringContainsString( 'wp.blocks.registerBlockType( data.name', $code );
		self::assertStringContainsString( 'window.cawpOptOutEditor', $code );
		self::assertStringContainsString( 'return null;', $code, 'dynamic block: nothing saved' );
		self::assertDoesNotMatchRegularExpression( '/<\/script|<!--|\bimport\b|\brequire\(/i', $code );
	}

	public function test_render_wraps_the_button(): void {
		self::assertSame(
			'<div class="wp-block-cawp-opt-out"><button type="button" class="wp-element-button cawp-optout" data-ec-optout data-ec-optout-off="Stop counting my visits" data-ec-optout-on="Count my visits again">Stop counting my visits</button></div>',
			$this->block()->render( array() )
		);
	}

	public function test_render_uses_the_block_labels(): void {
		$html = $this->block()->render(
			array(
				'label'    => 'Leave me out',
				'labelOut' => 'Count me',
			)
		);
		self::assertStringContainsString( 'data-ec-optout-off="Leave me out" data-ec-optout-on="Count me">Leave me out</button>', $html );
	}

	public function test_render_centered_and_with_note(): void {
		$html = $this->block( false, 'Note' )->render( array( 'align' => 'center' ) );
		self::assertStringStartsWith( '<div class="wp-block-cawp-opt-out" style="text-align:center"><button ', $html );
		self::assertStringEndsWith( '<small class="cawp-optout-note" style="display:block">Note</small></div>', $html );
	}

	public function test_render_is_empty_in_feeds_and_tolerates_bad_input(): void {
		self::assertSame( '', $this->block( true )->render( array() ) );
		self::assertStringContainsString( '<button ', $this->block()->render( 'not an array' ) );
	}

	public function test_preset_colors_and_font_size_become_classes(): void {
		$p = OptOutBlock::button_presentation(
			array(
				'textColor'       => 'base',
				'backgroundColor' => 'contrast',
				'fontSize'        => 'large',
			)
		);
		self::assertSame( array( 'has-text-color', 'has-base-color', 'has-background', 'has-contrast-background-color', 'has-large-font-size' ), $p['classes'] );
		self::assertSame( '', $p['style'] );
	}

	public function test_custom_values_become_styles(): void {
		$p = OptOutBlock::button_presentation(
			array(
				'style' => array(
					'color'      => array(
						'text'       => '#ffffff',
						'background' => 'rgb(10, 20, 30)',
					),
					'typography' => array(
						'fontSize'   => 'clamp(1rem, 2vw, 2rem)',
						'lineHeight' => '1.4',
					),
					'spacing'    => array(
						'padding' => array(
							'top'    => '8px',
							'bottom' => 'var:preset|spacing|30',
						),
					),
				),
			)
		);
		self::assertSame( array( 'has-text-color', 'has-background' ), $p['classes'] );
		self::assertSame( 'color:#ffffff;background-color:rgb(10, 20, 30);font-size:clamp(1rem, 2vw, 2rem);line-height:1.4;padding-top:8px;padding-bottom:var(--wp--preset--spacing--30)', $p['style'] );
	}

	public function test_preset_references_in_style_become_classes(): void {
		$p = OptOutBlock::button_presentation(
			array(
				'style' => array(
					'color'      => array( 'text' => 'var:preset|color|accent-1' ),
					'typography' => array( 'fontSize' => 'var:preset|font-size|small' ),
					'spacing'    => array( 'padding' => '1em' ),
				),
			)
		);
		self::assertSame( array( 'has-accent-1-color', 'has-text-color', 'has-small-font-size' ), $p['classes'] );
		self::assertSame( 'padding:1em', $p['style'] );
	}

	public function test_attribute_slug_wins_over_style(): void {
		$p = OptOutBlock::button_presentation(
			array(
				'textColor' => 'base',
				'style'     => array( 'color' => array( 'text' => '#000' ) ),
			)
		);
		self::assertSame( array( 'has-text-color', 'has-base-color' ), $p['classes'] );
		self::assertSame( '', $p['style'] );
	}

	public static function hostile(): array {
		return array(
			'declaration break' => array( 'red;position:fixed' ),
			'rule break'        => array( 'red}body{display:none' ),
			'tag'               => array( '</style><script>' ),
			'quote'             => array( '"onmouseover="x' ),
			'url'               => array( 'url(https://evil.example/x.png)' ),
			'expression'        => array( 'expression(alert(1))' ),
			'comment'           => array( 'red/*x*/' ),
			'import'            => array( '@import x' ),
			'backslash'         => array( '\\72 ed' ),
			'too long'          => array( str_repeat( '1', 65 ) ),
		);
	}

	#[DataProvider( 'hostile' )]
	public function test_hostile_values_are_dropped( string $value ): void {
		self::assertSame( '', OptOutBlock::css_value( $value ) );
		$p = OptOutBlock::button_presentation(
			array(
				'textColor' => $value,
				'style'     => array(
					'color'   => array( 'background' => $value ),
					'spacing' => array( 'padding' => array( 'top' => $value ) ),
				),
			)
		);
		self::assertSame( array(), $p['classes'] );
		self::assertSame( '', $p['style'] );
	}

	public function test_css_value_and_slug_helpers(): void {
		self::assertSame( '1.5', OptOutBlock::css_value( 1.5 ) );
		self::assertSame( '2', OptOutBlock::css_value( 2 ) );
		self::assertSame( '', OptOutBlock::css_value( INF ) );
		self::assertSame( '', OptOutBlock::css_value( array() ) );
		self::assertSame( 'var(--wp--preset--spacing--40)', OptOutBlock::css_value( 'var:preset|spacing|40' ) );
		self::assertSame( '', OptOutBlock::css_value( 'var:preset|spacing|4 0' ) );
		self::assertSame( 'accent-2', OptOutBlock::slug( ' Accent-2 ' ) );
		self::assertSame( '', OptOutBlock::slug( '-x' ) );
		self::assertSame( '', OptOutBlock::slug( "x\ny" ) );
		self::assertSame( '', OptOutBlock::slug( 7 ) );
	}

	public function test_wrapper_extra(): void {
		self::assertSame( array( 'style' => 'text-align:center' ), OptOutBlock::wrapper_extra( array( 'align' => 'center' ) ) );
		self::assertSame( array(), OptOutBlock::wrapper_extra( array( 'align' => 'left' ) ) );
		self::assertSame( array(), OptOutBlock::wrapper_extra( array() ) );
	}
}
