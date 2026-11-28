<?php
/**
 * Wiring of the front end module.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend;

use Infinitnet\CookielessAnalyticsWP\Frontend\Boot;
use Infinitnet\CookielessAnalyticsWP\Frontend\Exclusions;
use Infinitnet\CookielessAnalyticsWP\Frontend\FooterQueue;
use Infinitnet\CookielessAnalyticsWP\Frontend\ScriptTag;
use Infinitnet\CookielessAnalyticsWP\Frontend\TagContext;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Module;
use PHPUnit\Framework\TestCase;

final class BootTest extends TestCase {

	private function hooks( Boot $boot, Plugin $plugin, ?TagContext $context = null ): array {
		$tag = new ScriptTag(
			$plugin,
			static fn(): TagContext => $context ?? new TagContext(),
			static fn(): bool => true,
			static fn(): string => FrontendFixture::SITE,
			static fn(): string => ''
		);
		return $boot->hooks( $plugin, $tag, CAWP_TESTS_PLUGIN_DIR . '/assets/blocks/opt-out' );
	}

	public function test_is_the_listed_module(): void {
		self::assertContains( Boot::class, Plugin::MODULES );
		self::assertInstanceOf( Module::class, new Boot() );
	}

	public function test_hook_table(): void {
		$boot  = new Boot();
		$hooks = $this->hooks( $boot, FrontendFixture::configured() );
		$table = array();
		foreach ( $hooks as $hook ) {
			self::assertIsCallable( $hook[2] );
			$table[] = array( $hook[0], $hook[1], $hook[3], $hook[4] );
		}
		self::assertSame(
			array(
				array( 'action', 'wp_enqueue_scripts', 10, 0 ),
				array( 'filter', 'wp_script_attributes', 10, 1 ),
				array( 'filter', 'wp_inline_script_attributes', 10, 1 ),
				array( 'filter', 'wp_resource_hints', 10, 2 ),
				array( 'action', 'wp_footer', FooterQueue::PRIORITY, 0 ),
				array( 'action', 'init', 10, 0 ),
			),
			$table
		);
		self::assertNotContains( 'script_loader_tag', array_column( $hooks, 1 ), 'wp_script_attributes is enough' );
		self::assertSame( array( $boot->script_tag(), 'enqueue' ), $hooks[0][2] );
		self::assertSame( array( $boot->footer_queue(), 'flush' ), $hooks[4][2] );
		self::assertSame( array( $boot, 'register_opt_out' ), $hooks[5][2] );
	}

	public function test_parts_are_reachable_for_other_modules(): void {
		$boot = new Boot();
		self::assertNull( $boot->shortcode() );
		self::assertNull( $boot->block() );
		$this->hooks( $boot, FrontendFixture::configured() );
		self::assertNotNull( $boot->shortcode() );
		self::assertNotNull( $boot->block() );
		self::assertTrue( $boot->footer_queue()->add_code( 'shop', 'var a=1;' ) );
		self::assertStringContainsString( 'data-ec-optout', $boot->renderer()->render( '', '' ) );
	}

	public function test_accessors_before_registration_fail_loudly(): void {
		$this->expectException( \LogicException::class );
		( new Boot() )->script_tag();
	}

	public function test_footer_queue_follows_the_decision(): void {
		// Excluded viewer: the queue is drained and nothing reaches WordPress (no WordPress function exists here).
		$plugin = FrontendFixture::configured();
		$boot   = new Boot();
		$this->hooks( $boot, $plugin, new TagContext( array(), false, array( 'administrator' ) ) );
		$plugin->page_queue()->push( 'view_item' );
		$boot->footer_queue()->flush();
		self::assertSame( array(), $plugin->page_queue()->entries() );
		self::assertSame( Exclusions::ROLE, $boot->script_tag()->reason() );
	}

	public function test_renderer_uses_names_and_settings_of_the_plugin(): void {
		$plugin = FrontendFixture::configured( array( 'optout_label_off' => 'No thanks' ), '__shop' );
		$boot   = new Boot();
		$this->hooks( $boot, $plugin );
		$html = $boot->renderer()->render( '', '' );
		self::assertStringContainsString( 'data-shop-optout-off="No thanks"', $html );
		self::assertStringContainsString( 'data-shop-optout-on="Count my visits again"', $html );
		self::assertStringNotContainsString( 'cawp-optout-note', $html, 'no note without WordPress users' );
	}

	public function test_note_per_reason(): void {
		$messages = array(
			Exclusions::NOT_CONFIGURED => 'setup',
			Exclusions::PRINT_OFF      => 'other tool',
			Exclusions::ROLE           => 'role',
		);
		self::assertSame( '', Boot::note_for( Exclusions::PRINT, $messages, 'fallback' ) );
		self::assertSame( '', Boot::note_for( Exclusions::CONTEXT, $messages, 'fallback' ), 'no note in admin, feed or REST output' );
		self::assertSame( 'setup', Boot::note_for( Exclusions::NOT_CONFIGURED, $messages, 'fallback' ) );
		self::assertSame( 'other tool', Boot::note_for( Exclusions::PRINT_OFF, $messages, 'fallback' ) );
		self::assertSame( 'role', Boot::note_for( Exclusions::ROLE, $messages, 'fallback' ) );
		self::assertSame( 'fallback', Boot::note_for( Exclusions::ORDER_PAGE, $messages, 'fallback' ) );
		self::assertSame( 'fallback', Boot::note_for( Exclusions::FILTER, $messages, 'fallback' ) );
	}

	public function test_default_labels_without_translations(): void {
		self::assertSame(
			array(
				'off' => 'Stop counting my visits',
				'on'  => 'Count my visits again',
			),
			Boot::default_labels()
		);
	}

	public function test_front_end_requests_nothing_from_the_plugin_directory(): void {
		// The plugin directory name contains a word content blockers match; no front end URL may point into it.
		$files = glob( CAWP_TESTS_PLUGIN_DIR . '/src/Frontend/*.php' );
		self::assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file );
			foreach ( array( 'plugins_url', 'plugin_dir_url', 'wp_enqueue_style', 'file:./' ) as $needle ) {
				self::assertStringNotContainsString( $needle, $code, basename( $file ) . ' uses ' . $needle );
			}
		}
	}
}
