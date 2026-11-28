<?php
/**
 * Dynamic block of the opt-out control.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

/**
 * `cawp/opt-out`, API version 3, registered from `assets/blocks/opt-out/block.json` and rendered on the server by
 * render(), so it works in block themes and classic themes alike and stores no markup in the post.
 *
 * Markup: a wrapper `div` with the block wrapper attributes (alignment, margin, extra classes) around the button
 * of OptOutRenderer. Color, font size, line height and padding are set on the button, not on the wrapper: the
 * block skips their serialization (`__experimentalSkipSerialization`) and button_presentation() turns them into
 * the same preset classes and inline styles WordPress would use.
 *
 * The editor script is plain JavaScript on `wp.blocks`, `wp.blockEditor`, `wp.element` and `wp.components`. It is
 * read from `editor.js` and printed inline on a handle without `src`, so nothing is requested from the plugin
 * directory, whose name contains a word content blockers match.
 */
final class OptOutBlock {

	/** Block name; free of the words content blockers match. Its wrapper class is `wp-block-cawp-opt-out`. */
	public const NAME = 'cawp/opt-out';

	/** Class WordPress derives from the block name. */
	public const WRAPPER_CLASS = 'wp-block-cawp-opt-out';

	/** Handle of the inline editor script, named in block.json. */
	public const EDITOR_HANDLE = 'cawp-optout-editor';

	/** Global the editor script reads its strings from. */
	public const EDITOR_DATA = 'cawpOptOutEditor';

	/** Longest custom CSS value taken from the block attributes. */
	private const CSS_VALUE_MAX = 64;

	/**
	 * The shared renderer.
	 *
	 * @var OptOutRenderer
	 */
	private OptOutRenderer $renderer;

	/**
	 * Directory that holds block.json and editor.js.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Returns whether the current request is a feed, where the control is left out.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $in_feed;

	/**
	 * Constructor.
	 *
	 * @param OptOutRenderer $renderer Renderer.
	 * @param string         $dir      Directory of block.json.
	 * @param \Closure|null  $in_feed  Feed check; defaults to is_feed().
	 */
	public function __construct( OptOutRenderer $renderer, string $dir, ?\Closure $in_feed = null ) {
		$this->renderer = $renderer;
		$this->dir      = rtrim( $dir, '/' );
		$this->in_feed  = $in_feed ?? static fn(): bool => is_feed();
	}

	/**
	 * Registers the editor script and the block type. Runs on `init`.
	 *
	 * @param array<string, mixed> $editor_data Strings and labels for the editor script.
	 */
	public function register( array $editor_data ): void {
		$code = is_readable( $this->dir . '/editor.js' ) ? (string) file_get_contents( $this->dir . '/editor.js' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file of the plugin, printed inline.
		// No version: a handle without `src` has no URL.
		wp_register_script( self::EDITOR_HANDLE, false, array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-components' ), null, array( 'in_footer' => true ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- see above.
		wp_add_inline_script( self::EDITOR_HANDLE, 'window.' . self::EDITOR_DATA . '=' . FooterQueue::json( $editor_data ) . ';', 'before' );
		if ( '' !== $code ) {
			wp_add_inline_script( self::EDITOR_HANDLE, $code );
		}
		register_block_type( $this->dir, array( 'render_callback' => array( $this, 'render' ) ) );
	}

	/**
	 * Render callback.
	 *
	 * @param mixed $attributes Block attributes.
	 * @param mixed $content    Saved content; always empty for this block.
	 * @param mixed $block      Block instance.
	 * @return string
	 */
	public function render( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		unset( $content, $block );
		if ( ( $this->in_feed )() ) {
			return '';
		}
		$attributes   = is_array( $attributes ) ? $attributes : array();
		$presentation = self::button_presentation( $attributes );
		$style        = $presentation['style'];
		if ( '' !== $style && function_exists( 'safecss_filter_attr' ) ) {
			$style = safecss_filter_attr( $style );
		}
		$button  = $this->renderer->render( $attributes['label'] ?? '', $attributes['labelOut'] ?? '', $presentation['classes'], $style );
		$extra   = self::wrapper_extra( $attributes );
		$wrapper = function_exists( 'get_block_wrapper_attributes' )
			? get_block_wrapper_attributes( $extra )
			: 'class="' . self::WRAPPER_CLASS . '"' . ( isset( $extra['style'] ) ? ' style="' . $extra['style'] . '"' : '' );
		return '<div ' . $wrapper . '>' . $button . '</div>';
	}

	/**
	 * Extra wrapper attributes: centered alignment also centers the button inside the wrapper.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return array<string, string>
	 */
	public static function wrapper_extra( array $attributes ): array {
		return 'center' === ( $attributes['align'] ?? null ) ? array( 'style' => 'text-align:center' ) : array();
	}

	/**
	 * Classes and inline style of the button from the color, typography and padding attributes.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return array{classes: list<string>, style: string}
	 */
	public static function button_presentation( array $attributes ): array {
		$classes = array();
		$css     = array();
		$style   = is_array( $attributes['style'] ?? null ) ? $attributes['style'] : array();
		$color   = is_array( $style['color'] ?? null ) ? $style['color'] : array();
		$type    = is_array( $style['typography'] ?? null ) ? $style['typography'] : array();
		$spacing = is_array( $style['spacing'] ?? null ) ? $style['spacing'] : array();

		$text = self::slug( $attributes['textColor'] ?? null );
		if ( '' !== $text ) {
			array_push( $classes, 'has-text-color', 'has-' . $text . '-color' );
		} else {
			self::apply( $color['text'] ?? null, 'color', 'color', 'has-%s-color', $classes, $css, 'has-text-color' );
		}

		$background = self::slug( $attributes['backgroundColor'] ?? null );
		if ( '' !== $background ) {
			array_push( $classes, 'has-background', 'has-' . $background . '-background-color' );
		} else {
			self::apply( $color['background'] ?? null, 'color', 'background-color', 'has-%s-background-color', $classes, $css, 'has-background' );
		}

		$font_size = self::slug( $attributes['fontSize'] ?? null );
		if ( '' !== $font_size ) {
			$classes[] = 'has-' . $font_size . '-font-size';
		} else {
			self::apply( $type['fontSize'] ?? null, 'font-size', 'font-size', 'has-%s-font-size', $classes, $css, '' );
		}

		$line_height = self::css_value( $type['lineHeight'] ?? null );
		if ( '' !== $line_height ) {
			$css[] = 'line-height:' . $line_height;
		}

		$padding = $spacing['padding'] ?? null;
		if ( is_array( $padding ) ) {
			foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
				$value = self::css_value( $padding[ $side ] ?? null );
				if ( '' !== $value ) {
					$css[] = 'padding-' . $side . ':' . $value;
				}
			}
		} else {
			$value = self::css_value( $padding );
			if ( '' !== $value ) {
				$css[] = 'padding:' . $value;
			}
		}

		return array(
			'classes' => array_values( array_unique( $classes ) ),
			'style'   => implode( ';', $css ),
		);
	}

	/**
	 * Applies one style value: a preset reference of the expected kind becomes a class, anything else a declaration.
	 *
	 * @param mixed    $value       Raw value.
	 * @param string   $preset      Preset kind, `color` or `font-size`.
	 * @param string   $property    CSS property.
	 * @param string   $class_form  Class for a preset slug, `%s` is the slug.
	 * @param string[] $classes     Classes, extended.
	 * @param string[] $css         Declarations, extended.
	 * @param string   $flag_class  Class added for any value, or empty.
	 */
	private static function apply( mixed $value, string $preset, string $property, string $class_form, array &$classes, array &$css, string $flag_class ): void {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return;
		}
		$prefix = 'var:preset|' . $preset . '|';
		if ( str_starts_with( $value, $prefix ) ) {
			$slug = self::slug( substr( $value, strlen( $prefix ) ) );
			if ( '' === $slug ) {
				return;
			}
			$classes[] = sprintf( $class_form, $slug );
		} else {
			$clean = self::css_value( $value );
			if ( '' === $clean ) {
				return;
			}
			$css[] = $property . ':' . $clean;
		}
		if ( '' !== $flag_class ) {
			$classes[] = $flag_class;
		}
	}

	/**
	 * A preset slug: lowercase letters, digits and hyphens.
	 *
	 * @param mixed $value Raw value.
	 * @return string Empty when invalid.
	 */
	public static function slug( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = strtolower( trim( $value ) );
		return 1 === preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/D', $value ) ? $value : '';
	}

	/**
	 * A CSS value from a block attribute: a preset reference (`var:preset|spacing|40`) becomes its custom property;
	 * a plain value is kept when it cannot leave its declaration. Numbers are taken as they are (line height).
	 *
	 * @param mixed $value Raw value.
	 * @return string Empty when invalid.
	 */
	public static function css_value( mixed $value ): string {
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( (float) $value ) ? (string) $value : '';
		}
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( 1 === preg_match( '/^var:([a-z0-9-]+(?:\|[a-z0-9-]+)+)$/Di', $value, $m ) ) {
			return 'var(--wp--' . str_replace( '|', '--', strtolower( $m[1] ) ) . ')';
		}
		if ( '' === $value || strlen( $value ) > self::CSS_VALUE_MAX || str_starts_with( strtolower( $value ), 'var:' ) || 1 === preg_match( '/[;{}<>"\'\\\\@]|\/\*|url\s*\(|expression\s*\(/i', $value ) ) {
			return '';
		}
		return $value;
	}
}
