<?php
/**
 * Shortcode of the opt-out control.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

/**
 * `[cookieless_analytics_optout label="" label_out="" class=""]`. The tag name is never printed into the page, only
 * the button the renderer builds.
 */
final class OptOutShortcode {

	public const TAG = 'cookieless_analytics_optout';

	/** Attributes and their defaults. */
	public const DEFAULTS = array(
		'label'     => '',
		'label_out' => '',
		'class'     => '',
	);

	/**
	 * The shared renderer.
	 *
	 * @var OptOutRenderer
	 */
	private OptOutRenderer $renderer;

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
	 * @param \Closure|null  $in_feed  Feed check; defaults to is_feed().
	 */
	public function __construct( OptOutRenderer $renderer, ?\Closure $in_feed = null ) {
		$this->renderer = $renderer;
		$this->in_feed  = $in_feed ?? static fn(): bool => is_feed();
	}

	/**
	 * Registers the shortcode.
	 */
	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * Shortcode callback.
	 *
	 * @param mixed $atts Attributes; an empty string when the shortcode has none.
	 * @return string
	 */
	public function render( mixed $atts = array() ): string {
		if ( ( $this->in_feed )() ) {
			return '';
		}
		$atts = self::attributes( $atts );
		return $this->renderer->render( $atts['label'], $atts['label_out'], OptOutRenderer::clean_classes( $atts['class'] ) );
	}

	/**
	 * Merges attributes with the defaults through `shortcode_atts()` when WordPress is loaded, so the filter
	 * `shortcode_atts_cookieless_analytics_optout` applies; unknown attributes are dropped.
	 *
	 * @param mixed $atts Raw attributes.
	 * @return array{label: mixed, label_out: mixed, class: mixed}
	 */
	public static function attributes( mixed $atts ): array {
		$atts = is_array( $atts ) ? $atts : array();
		if ( function_exists( 'shortcode_atts' ) ) {
			$merged = shortcode_atts( self::DEFAULTS, $atts, self::TAG );
		} else {
			$merged = array_merge( self::DEFAULTS, array_intersect_key( $atts, self::DEFAULTS ) );
		}
		return array(
			'label'     => $merged['label'] ?? '',
			'label_out' => $merged['label_out'] ?? '',
			'class'     => $merged['class'] ?? '',
		);
	}
}
