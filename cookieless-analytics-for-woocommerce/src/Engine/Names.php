<?php
/**
 * Public names derived from the engine namespace.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Engine;

/**
 * PHP port of the engine's `publicNames()` (`src/names.ts`): the namespace `__ec` gives `window.__ec`, the queue
 * `window.__ecq`, the ready event `__ec:ready` and the attribute prefix `data-ec-`. The opt-out attributes follow
 * the page script (`src/client/boot.ts`): `data-ec-optout`, its `-off`, `-on` and `-state` attributes, and the
 * `localStorage` key of the same name as the opt-out attribute.
 */
final class Names {

	public const DEFAULT_NAMESPACE = '__ec';

	/**
	 * Words that content blockers match; nothing served to a visitor contains them (`FORBIDDEN_PUBLIC_WORDS`).
	 */
	public const FORBIDDEN_PUBLIC_WORDS = array( 'analytics', 'track', 'tracker', 'tracking', 'pixel', 'telemetry', 'collect', 'stats', 'beacon' );

	private const NAMESPACE_RE = '/^[A-Za-z_][A-Za-z0-9_]{1,15}$/D';

	/**
	 * Normalized namespace.
	 *
	 * @var string
	 */
	public readonly string $namespace;

	/**
	 * Pre-load queue, `window.<namespace>q`.
	 *
	 * @var string
	 */
	public readonly string $queue;

	/**
	 * Event fired on `window` when the window API is ready.
	 *
	 * @var string
	 */
	public readonly string $ready_event;

	/**
	 * Attribute prefix, `data-ec-` for the default namespace.
	 *
	 * @var string
	 */
	public readonly string $attr_prefix;

	/**
	 * Attribute that names the event of a clicked element.
	 *
	 * @var string
	 */
	public readonly string $attr_event;

	/**
	 * Prefix of event property attributes.
	 *
	 * @var string
	 */
	public readonly string $attr_prop_prefix;

	/**
	 * Attribute that keeps an element out of automatic events.
	 *
	 * @var string
	 */
	public readonly string $attr_ignore;

	/**
	 * Attribute of the script tag that may carry the client site key.
	 *
	 * @var string
	 */
	public readonly string $attr_key;

	/**
	 * Opt-out attribute; also the `localStorage` key of the opt-out flag.
	 *
	 * @var string
	 */
	public readonly string $attr_optout;

	/**
	 * Label shown while the visitor is counted.
	 *
	 * @var string
	 */
	public readonly string $attr_optout_off;

	/**
	 * Label shown while the visitor has opted out.
	 *
	 * @var string
	 */
	public readonly string $attr_optout_on;

	/**
	 * State attribute the script paints, `in` or `out`.
	 *
	 * @var string
	 */
	public readonly string $attr_optout_state;

	/**
	 * Derives every name from a namespace; an invalid one falls back to the default like in the engine.
	 *
	 * @param string $name_space Namespace from discovery.
	 */
	public function __construct( string $name_space = self::DEFAULT_NAMESPACE ) {
		$ns   = self::normalize_namespace( $name_space );
		$slug = str_replace( '_', '-', strtolower( ltrim( $ns, '_' ) ) );
		if ( '' === $slug ) {
			$slug = 'ec';
		}
		$prefix = 'data-' . $slug . '-';

		$this->namespace         = $ns;
		$this->queue             = $ns . 'q';
		$this->ready_event       = $ns . ':ready';
		$this->attr_prefix       = $prefix;
		$this->attr_event        = $prefix . 'event';
		$this->attr_prop_prefix  = $prefix . 'prop-';
		$this->attr_ignore       = $prefix . 'ignore';
		$this->attr_key          = $prefix . 'key';
		$this->attr_optout       = $prefix . 'optout';
		$this->attr_optout_off   = $prefix . 'optout-off';
		$this->attr_optout_on    = $prefix . 'optout-on';
		$this->attr_optout_state = $prefix . 'optout-state';
	}

	/**
	 * The engine's `normalizeNamespace()`: a valid, neutral namespace or the default.
	 *
	 * @param string $name_space Candidate.
	 * @return string
	 */
	public static function normalize_namespace( string $name_space ): string {
		$v = trim( $name_space );
		return self::is_namespace( $v ) ? $v : self::DEFAULT_NAMESPACE;
	}

	/**
	 * Whether a value is a namespace the engine would keep.
	 *
	 * @param string $name_space Candidate.
	 * @return bool
	 */
	public static function is_namespace( string $name_space ): bool {
		return 1 === preg_match( self::NAMESPACE_RE, $name_space ) && self::is_neutral( $name_space );
	}

	/**
	 * Whether a value contains none of the words content blockers match, case-insensitively.
	 *
	 * @param string $value Candidate, for example a script handle or a CSS class.
	 * @return bool
	 */
	public static function is_neutral( string $value ): bool {
		$lower = strtolower( $value );
		foreach ( self::FORBIDDEN_PUBLIC_WORDS as $word ) {
			if ( str_contains( $lower, $word ) ) {
				return false;
			}
		}
		return true;
	}
}
