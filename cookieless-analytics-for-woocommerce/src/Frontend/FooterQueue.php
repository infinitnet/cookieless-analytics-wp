<?php
/**
 * Prints the page queue as one inline block in the footer.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Support\PageQueue;

/**
 * The footer side of the shared `Support\PageQueue`: at `wp_footer`, priority 15, it drains the queue and prints
 * one inline script through `wp_add_inline_script()` on a handle without `src`, so a nonce based content security
 * policy can decorate it. The script only pushes `["event", name, props]` to `window.<ns>q`, which the engine
 * script replays after its first page view, so the order of the deferred tag and this block does not matter.
 * Entries marked `first_navigation` are skipped when the page was reloaded or reached by back or forward
 * navigation.
 *
 * Other parts push to the queue before priority 15 (for example at `wp_footer` priority 10) and may add their own
 * inline code with add_code(); both end up in the same block. Nothing is printed when the queue is empty and no
 * code was added, or when the page gets no queue (Exclusions::prints_queue()).
 */
final class FooterQueue {

	/** Handle of the inline block; free of the words content blockers match. */
	public const HANDLE = 'cawp-q';

	/** Id WordPress gives the inline block. */
	public const TAG_ID = self::HANDLE . '-js-after';

	/** Priority of the `wp_footer` callback; WordPress prints footer scripts at 20. */
	public const PRIORITY = 15;

	/**
	 * The page queue.
	 *
	 * @var PageQueue
	 */
	private PageQueue $queue;

	/**
	 * Returns the public names of the engine install.
	 *
	 * @var \Closure(): Names
	 */
	private \Closure $names;

	/**
	 * Returns whether this page gets the queue.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $allowed;

	/**
	 * Extra inline code by id, in insertion order.
	 *
	 * @var array<string, string>
	 */
	private array $code = array();

	/**
	 * Whether flush() ran.
	 *
	 * @var bool
	 */
	private bool $flushed = false;

	/**
	 * Constructor.
	 *
	 * @param PageQueue $queue   The page queue.
	 * @param \Closure  $names   Returns the public names (`Names`).
	 * @param \Closure  $allowed Returns whether this page gets the queue.
	 */
	public function __construct( PageQueue $queue, \Closure $names, \Closure $allowed ) {
		$this->queue   = $queue;
		$this->names   = $names;
		$this->allowed = $allowed;
	}

	/**
	 * Adds plugin code to the block, after the pushes. A second call with the same id replaces the first.
	 *
	 * @param string $id Short id of the code, `[a-z0-9_-]`.
	 * @param string $js JavaScript; must not contain a closing script tag.
	 * @return bool False when the id or the code is rejected, or the block was already printed.
	 */
	public function add_code( string $id, string $js ): bool {
		if ( $this->flushed || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $id ) || '' === trim( $js ) || 1 === preg_match( '/<\/script|<!--/i', $js ) ) {
			return false;
		}
		$this->code[ $id ] = $js;
		return true;
	}

	/**
	 * Hook callback of `wp_footer`: drains the queue and hands the block to WordPress, once.
	 */
	public function flush(): void {
		if ( $this->flushed ) {
			return;
		}
		$this->flushed = true;
		$entries       = $this->queue->drain();
		if ( true !== ( $this->allowed )() ) {
			return;
		}
		$js = self::script( ( $this->names )(), $entries, array_values( $this->code ) );
		if ( '' === $js ) {
			return;
		}
		// No version: a handle without `src` has no URL.
		wp_register_script( self::HANDLE, false, array(), null, array( 'in_footer' => true ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- see above.
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script( self::HANDLE, $js );
	}

	/**
	 * Hook callback of `wp_inline_script_attributes`: the same optimizer exclusions as the page script, so the block
	 * is neither combined nor delayed until an interaction.
	 *
	 * @param mixed $attributes Attributes of an inline script tag.
	 * @return mixed
	 */
	public function inline_attributes( mixed $attributes ): mixed {
		return ScriptTag::with_optimizer_attributes( $attributes, self::TAG_ID );
	}

	/**
	 * Builds the inline code.
	 *
	 * @param Names                                                                                          $names   Public names.
	 * @param list<array{name: string, props: array<string, string|int|float|bool>, first_navigation: bool}> $entries Queue entries.
	 * @param string[]                                                                                       $code    Extra code.
	 * @return string Empty when there is nothing to print.
	 */
	public static function script( Names $names, array $entries, array $code = array() ): string {
		$out = array();
		if ( array() !== $entries ) {
			$list = array();
			foreach ( $entries as $entry ) {
				$list[] = array( $entry['name'], (object) $entry['props'], $entry['first_navigation'] ? 1 : 0 );
			}
			$out[] = '(function(w,q,e){var t="";try{t=w.performance.getEntriesByType("navigation")[0].type}catch(x){}'
				. 'var r=t==="reload"||t==="back_forward",a=w[q]=w[q]||[],i;'
				. 'for(i=0;i<e.length;i++){if(!(e[i][2]&&r)){a.push(["event",e[i][0],e[i][1]])}}'
				. '})(window,' . self::json( $names->queue ) . ',' . self::json( $list ) . ');';
		}
		foreach ( $code as $js ) {
			$out[] = $js;
		}
		return implode( "\n", $out );
	}

	/**
	 * JSON that is safe inside an inline script: `<`, `>`, `&` and quotes are escaped as Unicode sequences.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function json( mixed $value ): string {
		$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
		$json  = function_exists( 'wp_json_encode' ) ? wp_json_encode( $value, $flags ) : json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback for unit tests without WordPress.
		return is_string( $json ) ? $json : 'null';
	}
}
