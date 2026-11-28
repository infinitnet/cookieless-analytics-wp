<?php
/**
 * Markup of the opt-out control, shared by the shortcode and the block.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Limits;
use Infinitnet\CookielessAnalyticsWP\Engine\Names;

/**
 * Renders `<button type="button" class="wp-element-button cawp-optout" data-<prefix>optout
 * data-<prefix>optout-off="..." data-<prefix>optout-on="...">`. The engine script toggles the opt-out flag on a
 * click and paints `aria-pressed`, the state attribute and the label itself; the prefix comes from the discovered
 * namespace. Label order: the control's own attribute, then the setting, then the translated default.
 *
 * When the script is not loaded for the current viewer, a user who can manage options gets a short note under the
 * control (the note closure decides and returns its text); visitors get nothing extra.
 */
final class OptOutRenderer {

	/** Class of the control; free of the words content blockers match. */
	public const CSS_CLASS = 'cawp-optout';

	/** Class of the note under the control. */
	public const NOTE_CLASS = 'cawp-optout-note';

	/** Longest label, in UTF-16 code units, like the setting. */
	public const LABEL_MAX = 64;

	/**
	 * Returns the public names.
	 *
	 * @var \Closure(): Names
	 */
	private \Closure $names;

	/**
	 * Returns the settings (`optout_label_off`, `optout_label_on`).
	 *
	 * @var \Closure(): array<string, mixed>
	 */
	private \Closure $settings;

	/**
	 * Returns the translated default labels, `array{off: string, on: string}`.
	 *
	 * @var \Closure(): array{off: string, on: string}
	 */
	private \Closure $defaults;

	/**
	 * Returns the note for the current viewer, or an empty string.
	 *
	 * @var \Closure(): string
	 */
	private \Closure $note;

	/**
	 * Constructor.
	 *
	 * @param \Closure $names    Returns the public names.
	 * @param \Closure $settings Returns the settings.
	 * @param \Closure $defaults Returns the default labels.
	 * @param \Closure $note     Returns the note for the current viewer.
	 */
	public function __construct( \Closure $names, \Closure $settings, \Closure $defaults, \Closure $note ) {
		$this->names    = $names;
		$this->settings = $settings;
		$this->defaults = $defaults;
		$this->note     = $note;
	}

	/**
	 * Renders the control and, for a manager who is not counted, the note.
	 *
	 * @param mixed    $label     Label while counted; empty for the setting or the default.
	 * @param mixed    $label_out Label while opted out; empty for the setting or the default.
	 * @param string[] $classes   Extra classes of the button (already cleaned).
	 * @param string   $style     Inline style of the button (already cleaned).
	 * @return string
	 */
	public function render( mixed $label, mixed $label_out, array $classes = array(), string $style = '' ): string {
		$settings = ( $this->settings )();
		$defaults = ( $this->defaults )();
		$off      = self::first_label( $label, $settings['optout_label_off'] ?? '', $defaults['off'] );
		$on       = self::first_label( $label_out, $settings['optout_label_on'] ?? '', $defaults['on'] );
		$html     = self::button( ( $this->names )(), $off, $on, $classes, $style );
		$note     = ( $this->note )();
		return '' === $note ? $html : $html . self::note( $note );
	}

	/**
	 * The labels a control without its own labels shows: the settings, then the defaults.
	 *
	 * @return array{off: string, on: string}
	 */
	public function labels(): array {
		$settings = ( $this->settings )();
		$defaults = ( $this->defaults )();
		return array(
			'off' => self::first_label( '', $settings['optout_label_off'] ?? '', $defaults['off'] ),
			'on'  => self::first_label( '', $settings['optout_label_on'] ?? '', $defaults['on'] ),
		);
	}

	/**
	 * The button markup.
	 *
	 * @param Names    $names   Public names.
	 * @param string   $off     Label while counted.
	 * @param string   $on      Label while opted out.
	 * @param string[] $classes Extra classes.
	 * @param string   $style   Inline style.
	 * @return string
	 */
	public static function button( Names $names, string $off, string $on, array $classes = array(), string $style = '' ): string {
		$class = implode( ' ', array_values( array_unique( array_merge( array( 'wp-element-button', self::CSS_CLASS ), self::clean_classes( $classes ) ) ) ) );
		$attrs = 'type="button" class="' . self::attr( $class ) . '"';
		if ( '' !== $style ) {
			$attrs .= ' style="' . self::attr( $style ) . '"';
		}
		$attrs .= ' ' . $names->attr_optout
			. ' ' . $names->attr_optout_off . '="' . self::attr( $off ) . '"'
			. ' ' . $names->attr_optout_on . '="' . self::attr( $on ) . '"';
		return '<button ' . $attrs . '>' . self::attr( $off ) . '</button>';
	}

	/**
	 * The note markup.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function note( string $text ): string {
		return '<small class="' . self::NOTE_CLASS . '" style="display:block">' . self::attr( $text ) . '</small>';
	}

	/**
	 * The first usable label of the given candidates.
	 *
	 * @param mixed  $own      The control's attribute.
	 * @param mixed  $setting  The setting.
	 * @param string $fallback The default.
	 * @return string
	 */
	public static function first_label( mixed $own, mixed $setting, string $fallback ): string {
		foreach ( array( $own, $setting ) as $candidate ) {
			$clean = self::clean_label( $candidate );
			if ( '' !== $clean ) {
				return $clean;
			}
		}
		return self::clean_label( $fallback );
	}

	/**
	 * A label as plain text: tags removed, white space collapsed, cut to LABEL_MAX.
	 *
	 * @param mixed $value Raw value.
	 * @return string Empty for anything that is not a non-empty string.
	 */
	public static function clean_label( mixed $value ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return '';
		}
		$text = strip_tags( (string) $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure helper, runs without WordPress in unit tests; the result is escaped on output.
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return Limits::cut( (string) preg_replace( '/\s+/u', ' ', $text ), self::LABEL_MAX );
	}

	/**
	 * Class names from a space separated string or a list; anything outside `[A-Za-z0-9_-]` is dropped like
	 * `sanitize_html_class()` does, at most 10 classes.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	public static function clean_classes( mixed $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$item = (string) preg_replace( '/%[a-fA-F0-9][a-fA-F0-9]|[^A-Za-z0-9_-]/', '', $item );
			if ( '' !== $item && ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
			if ( count( $out ) >= 10 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Escapes text for an attribute value or element content.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function attr( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}
}
