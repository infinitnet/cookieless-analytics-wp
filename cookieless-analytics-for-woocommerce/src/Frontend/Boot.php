<?php
/**
 * Front end module.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module;

use const Infinitnet\CookielessAnalyticsWP\PLUGIN_FILE;

/**
 * Wires the script tag, the footer queue, the opt-out shortcode and the opt-out block. Other parts reach the
 * pieces through `Plugin::module( Boot::class )`: script_tag() tells whether this page gets the tag, and
 * footer_queue() takes extra inline code for the footer block.
 */
final class Boot implements Module {

	/**
	 * The script tag.
	 *
	 * @var ScriptTag|null
	 */
	private ?ScriptTag $script_tag = null;

	/**
	 * The footer block.
	 *
	 * @var FooterQueue|null
	 */
	private ?FooterQueue $footer_queue = null;

	/**
	 * The opt-out renderer.
	 *
	 * @var OptOutRenderer|null
	 */
	private ?OptOutRenderer $renderer = null;

	/**
	 * The opt-out shortcode.
	 *
	 * @var OptOutShortcode|null
	 */
	private ?OptOutShortcode $shortcode = null;

	/**
	 * The opt-out block.
	 *
	 * @var OptOutBlock|null
	 */
	private ?OptOutBlock $block = null;

	/**
	 * Registers the hooks.
	 *
	 * @param Plugin $plugin Shared services.
	 */
	public function register( Plugin $plugin ): void {
		foreach ( $this->hooks( $plugin ) as $hook ) {
			list( $kind, $name, $callback, $priority, $args ) = $hook;
			if ( 'filter' === $kind ) {
				add_filter( $name, $callback, $priority, $args );
			} else {
				add_action( $name, $callback, $priority, $args );
			}
		}
	}

	/**
	 * Builds the parts and lists the hooks they need, without registering them.
	 *
	 * @param Plugin         $plugin  Shared services.
	 * @param ScriptTag|null $tag    Script tag to use instead of a new one, for tests.
	 * @param string|null    $dir     Directory of the block, for tests.
	 * @return list<array{0: string, 1: string, 2: callable, 3: int, 4: int}> Kind (`action` or `filter`), hook, callback, priority, accepted arguments.
	 */
	public function hooks( Plugin $plugin, ?ScriptTag $tag = null, ?string $dir = null ): array {
		$this->script_tag   = $tag ?? new ScriptTag( $plugin );
		$this->footer_queue = new FooterQueue(
			$plugin->page_queue(),
			static fn() => $plugin->names(),
			fn(): bool => $this->script_tag()->prints_queue()
		);
		$this->renderer     = new OptOutRenderer(
			static fn() => $plugin->names(),
			static fn(): array => $plugin->options()->all(),
			static fn(): array => self::default_labels(),
			fn(): string => $this->note()
		);
		$this->shortcode    = new OptOutShortcode( $this->renderer );
		$this->block        = new OptOutBlock( $this->renderer, $dir ?? dirname( PLUGIN_FILE ) . '/assets/blocks/opt-out' );

		return array(
			array( 'action', 'wp_enqueue_scripts', array( $this->script_tag, 'enqueue' ), 10, 0 ),
			array( 'filter', 'wp_script_attributes', array( $this->script_tag, 'script_attributes' ), 10, 1 ),
			array( 'filter', 'wp_inline_script_attributes', array( $this->footer_queue, 'inline_attributes' ), 10, 1 ),
			array( 'filter', 'wp_resource_hints', array( $this->script_tag, 'resource_hints' ), 10, 2 ),
			array( 'action', 'wp_footer', array( $this->footer_queue, 'flush' ), FooterQueue::PRIORITY, 0 ),
			array( 'action', 'init', array( $this, 'register_opt_out' ), 10, 0 ),
		);
	}

	/**
	 * Hook callback of `init`: the shortcode and the block.
	 */
	public function register_opt_out(): void {
		if ( null === $this->shortcode || null === $this->block || null === $this->renderer ) {
			return;
		}
		$this->shortcode->register();
		$labels = $this->renderer->labels();
		$this->block->register(
			array(
				'name'         => OptOutBlock::NAME,
				'labelOff'     => $labels['off'],
				'labelOn'      => $labels['on'],
				'panel'        => __( 'Labels', 'cookieless-analytics-for-woocommerce' ),
				'fieldOff'     => __( 'Label while visits are counted', 'cookieless-analytics-for-woocommerce' ),
				'fieldOn'      => __( 'Label after the visitor opted out', 'cookieless-analytics-for-woocommerce' ),
				'help'         => __( 'Leave empty to use the label from the plugin settings.', 'cookieless-analytics-for-woocommerce' ),
				'editorNotice' => __( 'The engine script switches this button between both labels on the site.', 'cookieless-analytics-for-woocommerce' ),
			)
		);
	}

	/**
	 * The script tag.
	 *
	 * @return ScriptTag
	 * @throws \LogicException Before register().
	 */
	public function script_tag(): ScriptTag {
		if ( null === $this->script_tag ) {
			throw new \LogicException( 'The front end module is not registered.' );
		}
		return $this->script_tag;
	}

	/**
	 * The footer block.
	 *
	 * @return FooterQueue
	 * @throws \LogicException Before register().
	 */
	public function footer_queue(): FooterQueue {
		if ( null === $this->footer_queue ) {
			throw new \LogicException( 'The front end module is not registered.' );
		}
		return $this->footer_queue;
	}

	/**
	 * The opt-out renderer.
	 *
	 * @return OptOutRenderer
	 * @throws \LogicException Before register().
	 */
	public function renderer(): OptOutRenderer {
		if ( null === $this->renderer ) {
			throw new \LogicException( 'The front end module is not registered.' );
		}
		return $this->renderer;
	}

	/**
	 * The opt-out shortcode.
	 *
	 * @return OptOutShortcode|null Null before register().
	 */
	public function shortcode(): ?OptOutShortcode {
		return $this->shortcode;
	}

	/**
	 * The opt-out block.
	 *
	 * @return OptOutBlock|null Null before register().
	 */
	public function block(): ?OptOutBlock {
		return $this->block;
	}

	/**
	 * The note under the opt-out control: only for a user who can manage options, and only when the script is not
	 * loaded for that user on this page.
	 *
	 * @return string
	 */
	private function note(): string {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		$reason = $this->script_tag()->reason();
		if ( Exclusions::prints_tag( $reason ) ) {
			return '';
		}
		$messages = array(
			Exclusions::NOT_CONFIGURED => __( 'Only you see this note: the plugin is not connected to an engine yet, so this control has no effect.', 'cookieless-analytics-for-woocommerce' ),
			Exclusions::PRINT_OFF      => __( 'Only you see this note: the plugin does not print the script tag, so this control works only where another tool loads the script.', 'cookieless-analytics-for-woocommerce' ),
			Exclusions::ROLE           => __( 'Only you see this note: visits of your role are not counted, so this control has no effect for you. Visitors who are counted get a working control.', 'cookieless-analytics-for-woocommerce' ),
		);
		return self::note_for( $reason, $messages, __( 'Only you see this note: the script is not loaded on this page, so this control has no effect here.', 'cookieless-analytics-for-woocommerce' ) );
	}

	/**
	 * Picks the note for a reason.
	 *
	 * @param string                $reason   One of the Exclusions constants.
	 * @param array<string, string> $messages Messages by reason.
	 * @param string                $fallback Message for any other reason.
	 * @return string Empty when the tag is printed or the request is not a page view (admin, feed, REST).
	 */
	public static function note_for( string $reason, array $messages, string $fallback ): string {
		if ( Exclusions::prints_tag( $reason ) || Exclusions::CONTEXT === $reason ) {
			return '';
		}
		return $messages[ $reason ] ?? $fallback;
	}

	/**
	 * The translated default labels.
	 *
	 * @return array{off: string, on: string}
	 */
	public static function default_labels(): array {
		if ( ! function_exists( '__' ) ) {
			return array(
				'off' => 'Stop counting my visits',
				'on'  => 'Count my visits again',
			);
		}
		return array(
			'off' => __( 'Stop counting my visits', 'cookieless-analytics-for-woocommerce' ),
			'on'  => __( 'Count my visits again', 'cookieless-analytics-for-woocommerce' ),
		);
	}
}
