<?php
/**
 * The page script tag: source modes, attributes, hints and the per request decision.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Frontend\Exclusions;
use Infinitnet\CookielessAnalyticsWP\Frontend\ScriptTag;
use Infinitnet\CookielessAnalyticsWP\Frontend\TagContext;
use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScriptTagTest extends TestCase {

	private const KEY = FrontendFixture::SITE_KEY;

	private int $context_calls = 0;

	private function tag( Plugin $plugin, ?TagContext $context = null, bool $filter = true, string $home = FrontendFixture::SITE, string $proxy_url = '' ): ScriptTag {
		$this->context_calls = 0;
		return new ScriptTag(
			$plugin,
			function () use ( $context ): TagContext {
				++$this->context_calls;
				return $context ?? new TagContext();
			},
			static fn(): bool => $filter,
			static fn(): string => $home,
			static fn( string $key ): string => $proxy_url
		);
	}

	public function test_direct_mode_loads_from_the_engine_with_the_key_in_the_url(): void {
		$tag = $this->tag( FrontendFixture::configured() );
		self::assertTrue( $tag->prints_tag() );
		self::assertSame( 'https://engine.example.com/_/e.js?k=' . self::KEY, $tag->src() );
		self::assertSame( Options::TAG_DIRECT, $tag->mode() );
	}

	public function test_script_path_comes_from_discovery(): void {
		$tag = $this->tag( FrontendFixture::configured( array(), '__ec', false, '/assets/m.js' ) );
		self::assertSame( 'https://engine.example.com/assets/m.js?k=' . self::KEY, $tag->src() );
	}

	public function test_edge_mode_loads_from_the_site_origin_root(): void {
		$tag = $this->tag( FrontendFixture::configured( array( 'tag_source' => Options::TAG_EDGE ) ), null, true, 'https://www.example.com/blog/' );
		self::assertSame( 'https://www.example.com/_/e.js?k=' . self::KEY, $tag->src() );
		self::assertSame( Options::TAG_EDGE, $tag->mode() );
	}

	public function test_proxy_setting_without_a_passed_check_loads_directly(): void {
		$tag = $this->tag( FrontendFixture::configured( array( 'tag_source' => Options::TAG_PROXY ), '__ec', true ), null, true, FrontendFixture::SITE, 'https://shop.example.com/wp-json/cawp/v1/s' );
		self::assertSame( Options::TAG_DIRECT, $tag->mode() );
		self::assertStringStartsWith( FrontendFixture::ENGINE . '/', $tag->src() );
	}

	private function proxy_ready_plugin(): Plugin {
		$plugin = FrontendFixture::configured( array( 'tag_source' => Options::TAG_PROXY ), '__ec', true );
		self::assertSame( '', $plugin->options()->set_proxy_secret( FrontendFixture::PROXY_SECRET ) );
		$plugin->options()->save_proxy_check( Contract::PROXY_CHECK_OK, self::KEY, 1 );
		self::assertSame( Options::TAG_PROXY, $plugin->options()->effective_tag_source() );
		return $plugin;
	}

	public function test_proxy_mode_uses_the_proxy_module_url(): void {
		$tag = $this->tag( $this->proxy_ready_plugin(), null, true, FrontendFixture::SITE, 'https://shop.example.com/wp-json/cawp/v1/s' );
		self::assertSame( 'https://shop.example.com/wp-json/cawp/v1/s?k=' . self::KEY, $tag->src() );
		self::assertSame( Options::TAG_PROXY, $tag->mode() );
	}

	public function test_proxy_mode_without_a_proxy_module_falls_back_to_direct(): void {
		$tag = $this->tag( $this->proxy_ready_plugin() );
		self::assertSame( 'https://engine.example.com/_/e.js?k=' . self::KEY, $tag->src() );
		self::assertSame( Options::TAG_DIRECT, $tag->mode() );
	}

	public static function bad_proxy_urls(): array {
		return array(
			'other host'   => array( 'https://cdn.example.net/s.js' ),
			'other scheme' => array( 'http://shop.example.com/s.js' ),
			'other port'   => array( 'https://shop.example.com:8443/s.js' ),
			'relative'     => array( '/wp-json/cawp/v1/s' ),
			'fragment'     => array( 'https://shop.example.com/s.js#x' ),
			'quote'        => array( 'https://shop.example.com/s.js"onload="x' ),
			'user info'    => array( 'https://a@shop.example.com/s.js' ),
			'host prefix'  => array( 'https://shop.example.com.evil.example/s.js' ),
		);
	}

	#[DataProvider( 'bad_proxy_urls' )]
	public function test_proxy_url_of_another_origin_is_ignored( string $url ): void {
		list( $src, $mode ) = ScriptTag::build_src( Options::TAG_PROXY, FrontendFixture::ENGINE, 'https://shop.example.com', '/_/e.js', self::KEY, $url );
		self::assertSame( Options::TAG_DIRECT, $mode );
		self::assertSame( 'https://engine.example.com/_/e.js?k=' . self::KEY, $src );
	}

	public function test_proxy_url_with_a_query_gets_the_key_appended(): void {
		list( $src, $mode ) = ScriptTag::build_src( Options::TAG_PROXY, FrontendFixture::ENGINE, 'https://shop.example.com', '/_/e.js', self::KEY, 'https://shop.example.com/?rest_route=/cawp/v1/s' );
		self::assertSame( Options::TAG_PROXY, $mode );
		self::assertSame( 'https://shop.example.com/?rest_route=/cawp/v1/s&k=' . self::KEY, $src );
	}

	public function test_build_src_refuses_bad_input(): void {
		self::assertSame( array( '', '' ), ScriptTag::build_src( Options::TAG_DIRECT, FrontendFixture::ENGINE, '', '/_/e.js', 'short' ) );
		self::assertSame( array( '', '' ), ScriptTag::build_src( Options::TAG_DIRECT, FrontendFixture::ENGINE, '', '/_/e.js', self::KEY . "\n" ) );
		self::assertSame( array( '', '' ), ScriptTag::build_src( Options::TAG_DIRECT, FrontendFixture::ENGINE, '', '_/e.js', self::KEY ) );
		self::assertSame( array( '', '' ), ScriptTag::build_src( Options::TAG_DIRECT, '', '', '/_/e.js', self::KEY ) );
		// Edge mode without a site origin falls back to the engine.
		self::assertSame( array( 'https://engine.example.com/_/e.js?k=' . self::KEY, Options::TAG_DIRECT ), ScriptTag::build_src( Options::TAG_EDGE, FrontendFixture::ENGINE, '', '/_/e.js', self::KEY ) );
	}

	public static function origins(): array {
		return array(
			array( 'https://Shop.Example.com/', 'https://shop.example.com' ),
			array( 'https://shop.example.com/blog/', 'https://shop.example.com' ),
			array( 'https://shop.example.com:443/', 'https://shop.example.com' ),
			array( 'http://shop.example.com:80', 'http://shop.example.com' ),
			array( 'http://127.0.0.1:8881/', 'http://127.0.0.1:8881' ),
			array( 'https://shop.example.com:8443/x', 'https://shop.example.com:8443' ),
			array( 'https://[::1]:9000/', 'https://[::1]:9000' ),
			array( 'ftp://shop.example.com/', '' ),
			array( '/relative/', '' ),
			array( 'https://user:pass@shop.example.com/', '' ),
			array( '', '' ),
		);
	}

	#[DataProvider( 'origins' )]
	public function test_origin_of( string $url, string $expected ): void {
		self::assertSame( $expected, ScriptTag::origin_of( $url ) );
	}

	public function test_nothing_without_configuration(): void {
		$tag = $this->tag( FrontendFixture::plugin() );
		self::assertSame( Exclusions::NOT_CONFIGURED, $tag->reason() );
		self::assertFalse( $tag->prints_tag() );
		self::assertFalse( $tag->prints_queue() );
		self::assertSame( '', $tag->src() );
		self::assertSame( '', $tag->mode() );
	}

	public function test_contract_alone_is_not_enough(): void {
		$plugin = FrontendFixture::configured();
		$plugin->options()->update( array( 'site_key' => '' ) );
		$tag = $this->tag( $plugin );
		self::assertSame( Exclusions::NOT_CONFIGURED, $tag->reason() );
		self::assertSame( '', $tag->src() );
	}

	public function test_decision_is_taken_once_per_request(): void {
		$tag = $this->tag( FrontendFixture::configured(), new TagContext( array(), false, array( 'administrator' ) ) );
		self::assertSame( Exclusions::ROLE, $tag->reason() );
		self::assertSame( Exclusions::ROLE, $tag->reason() );
		self::assertFalse( $tag->prints_tag() );
		self::assertSame( 1, $this->context_calls );
	}

	public function test_filter_and_print_setting(): void {
		self::assertSame( Exclusions::FILTER, $this->tag( FrontendFixture::configured(), null, false )->reason() );
		$off = $this->tag( FrontendFixture::configured( array( 'print_tag' => false ) ) );
		self::assertSame( Exclusions::PRINT_OFF, $off->reason() );
		self::assertTrue( $off->prints_queue() );
		self::assertFalse( $off->prints_tag() );
	}

	public function test_enqueue_does_nothing_when_the_tag_is_not_printed(): void {
		// Would call wp_register_script() (undefined here) if it went on.
		$this->tag( FrontendFixture::configured(), new TagContext( array( 'feed' ) ) )->enqueue();
		$this->tag( FrontendFixture::plugin() )->enqueue();
		$this->addToAssertionCount( 1 );
	}

	public function test_optimizer_attributes_only_on_this_tag(): void {
		$tag   = $this->tag( FrontendFixture::configured() );
		$attrs = array(
			'src'   => 'https://engine.example.com/_/e.js?k=' . self::KEY,
			'id'    => 'cawp-page-js',
			'defer' => true,
		);
		self::assertSame(
			array_merge(
				$attrs,
				array(
					'data-no-optimize' => '1',
					'data-no-minify'   => '1',
					'data-cfasync'     => 'false',
				)
			),
			$tag->script_attributes( $attrs )
		);
		$other = array(
			'src' => 'https://cdn.example.net/x.js',
			'id'  => 'other-js',
		);
		self::assertSame( $other, $tag->script_attributes( $other ) );
		self::assertSame( array( 'id' => 'cawp-page-js-before' ), $tag->script_attributes( array( 'id' => 'cawp-page-js-before' ) ) );
		self::assertSame( 'not an array', $tag->script_attributes( 'not an array' ) );
	}

	public function test_preconnect_in_direct_mode_only(): void {
		$direct = $this->tag( FrontendFixture::configured() );
		self::assertSame( array( 'https://fonts.example.org', FrontendFixture::ENGINE ), $direct->resource_hints( array( 'https://fonts.example.org' ), 'preconnect' ) );
		self::assertSame( array(), $direct->resource_hints( array(), 'dns-prefetch' ) );

		$edge = $this->tag( FrontendFixture::configured( array( 'tag_source' => Options::TAG_EDGE ) ) );
		self::assertSame( array(), $edge->resource_hints( array(), 'preconnect' ) );

		$excluded = $this->tag( FrontendFixture::configured(), new TagContext( array(), false, array( 'editor' ) ) );
		self::assertSame( array(), $excluded->resource_hints( array(), 'preconnect' ) );

		$off = $this->tag( FrontendFixture::configured( array( 'print_tag' => false ) ) );
		self::assertSame( array(), $off->resource_hints( array(), 'preconnect' ) );
	}

	public function test_public_names_avoid_blocked_words(): void {
		foreach ( array( ScriptTag::HANDLE, ScriptTag::TAG_ID, ...array_keys( ScriptTag::OPTIMIZER_ATTRIBUTES ) ) as $name ) {
			self::assertTrue( Names::is_neutral( $name ), $name );
		}
		self::assertSame( 'cawp-page-js', ScriptTag::TAG_ID );
	}

	public function test_tag_source_follows_a_later_discovery_without_proxy(): void {
		$plugin = $this->proxy_ready_plugin();
		list( $contract ) = Contract::parse( '{"v":1,"pluginId":"cookieless-analytics","collectPath":"/_/e","scriptPath":"/_/e.js","namespace":"__ec"}' );
		self::assertNotNull( $contract );
		$plugin->options()->save_contract( $contract, 2 );
		$tag = $this->tag( $plugin, null, true, FrontendFixture::SITE, 'https://shop.example.com/wp-json/cawp/v1/s' );
		self::assertSame( Options::TAG_DIRECT, $tag->mode() );
	}
}
