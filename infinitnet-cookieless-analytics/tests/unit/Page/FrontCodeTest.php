<?php
/**
 * The inline store code: how PHP prints it, and what it does in a browser like environment (Node).
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Woo\Page\FrontCode;
use PHPUnit\Framework\TestCase;

final class FrontCodeTest extends TestCase {

	private const SID = 'abcdefghij0123456789';

	private static function file(): string {
		return CAWP_TESTS_PLUGIN_DIR . '/assets/front/shop.js';
	}

	private static function code( bool $load = true, bool $watch = true, string $ns = '__ec' ): string {
		return ( new FrontCode( self::file() ) )->code( new Names( $ns ), '/?wc-ajax=cawp_sync', $load, $watch );
	}

	public function test_config_replaces_the_marker(): void {
		$js = self::code( true, false );
		self::assertStringNotContainsString( FrontCode::MARKER, $js );
		self::assertStringEndsWith( '})(window, document, {"n":"__ec","k":"data-ec-optout","u":"/?wc-ajax=cawp_sync","l":1,"e":0});', $js );
		self::assertStringContainsString( '"k":"data-xy-optout"', self::code( false, true, '__xy' ) );
	}

	public function test_code_is_compact_and_safe_for_the_footer_block(): void {
		$js = self::code();
		self::assertStringNotContainsString( "\t", $js );
		self::assertDoesNotMatchRegularExpression( '/^\/\//m', $js, 'comment lines are dropped' );
		self::assertDoesNotMatchRegularExpression( '/<\/script|<!--/i', $js, 'FooterQueue::add_code() would refuse it' );
		self::assertLessThan( 5000, strlen( $js ) );
	}

	public function test_code_has_no_words_content_blockers_match(): void {
		self::assertTrue( Names::is_neutral( self::code() ) );
	}

	public function test_missing_file_or_marker_gives_no_code(): void {
		self::assertSame( '', ( new FrontCode( '/nonexistent/shop.js' ) )->code( new Names(), '/x', true, true ) );
		$dir  = sys_get_temp_dir() . '/cawp-front-' . getmypid();
		$file = $dir . '/shop.js';
		@mkdir( $dir ); // phpcs:ignore
		file_put_contents( $file, '(function(){})(window, document, {});' ); // phpcs:ignore
		self::assertSame( '', ( new FrontCode( $file ) )->code( new Names(), '/x', true, true ), 'no marker' );
		file_put_contents( $file, FrontCode::MARKER . FrontCode::MARKER ); // phpcs:ignore
		self::assertSame( '', ( new FrontCode( $file ) )->code( new Names(), '/x', true, true ), 'two markers' );
		unlink( $file ); // phpcs:ignore
		rmdir( $dir ); // phpcs:ignore
		self::assertSame( '', ( new FrontCode( self::file() ) )->code( new Names(), '', true, true ), 'no URL' );
	}

	public function test_compact_keeps_code_lines_as_they_are(): void {
		self::assertSame( "var a = \"// not a comment\";\nb();", FrontCode::compact( "\t// a comment\n\n\tvar a = \"// not a comment\";\r\n  b();  \n" ) );
	}

	public function test_sends_the_sid_after_load_on_cart_and_checkout_pages(): void {
		$out = $this->run_scenario( self::code( true, false ), 'load_sync' );
		self::assertSame( array( 'fetch:{"s":"' . self::SID . '"}' ), $out['posts'] );
		self::assertSame( '/?wc-ajax=cawp_sync', $out['first']['url'] );
		self::assertSame( 'POST', $out['first']['method'] );
		self::assertSame( 'text/plain', $out['first']['type'] );
		self::assertSame( array( 'posts' => array(), 'first' => null ), $this->run_scenario( self::code( false, false ), 'load_sync' ), 'other pages only sync after a cart signal' );
	}

	public function test_opt_out_state_is_sent_instead_of_the_sid(): void {
		self::assertSame( array( 'fetch:{"o":1}' ), $this->run_scenario( self::code(), 'off_flag' ) );
		self::assertSame( array( 'fetch:{"s":"' . self::SID . '"}' ), $this->run_scenario( self::code(), 'counted_flag_wins_over_storage' ), 'the engine 1.4.0 flag is read first' );
		self::assertSame(
			array(
				'set'   => array( 'fetch:{"o":1}' ),
				'unset' => array( 'fetch:{"s":"' . self::SID . '"}' ),
			),
			$this->run_scenario( self::code(), 'old_engine_storage' ),
			'older engines: the opt-out storage key'
		);
		self::assertSame( array( 'fetch:{"s":"' . self::SID . '"}' ), $this->run_scenario( self::code(), 'storage_throws' ) );
		self::assertSame( array( 'fetch:{}' ), $this->run_scenario( self::code(), 'no_sid_yet' ) );
	}

	public function test_events_are_sent_once_and_acknowledged(): void {
		$out = $this->run_scenario( self::code( true, true ), 'events_and_ack' );
		self::assertSame(
			array(
				'fetch:{"s":"' . self::SID . '"}',
				'fetch:{"a":["00000001"]}',
				'fetch:{"s":"' . self::SID . '"}',
				'fetch:{"a":["00000001","00000002"]}',
			),
			$out['posts']
		);
		self::assertSame(
			array(
				array( 'add_to_cart', array( 'id' => 12, 'qty' => 1 ) ),
				array( 'apply_coupon', array( 'type' => 'percent' ) ),
			),
			$out['events'],
			'an id handed out twice is sent once'
		);
		self::assertSame( array( true, true ), $this->run_scenario( self::code(), 'keepalive' ), 'both calls survive a page that is closing' );
	}

	public function test_a_signal_before_the_engine_is_ready_syncs_once_it_is(): void {
		$out = $this->run_scenario( self::code( false, true ), 'engine_later' );
		self::assertSame( array(), $out['before'] );
		self::assertSame( array( 'fetch:{"s":"' . self::SID . '"}' ), $out['after'] );
	}

	public function test_a_burst_of_signals_is_one_call(): void {
		self::assertSame( array( 'fetch:{"s":"' . self::SID . '"}' ), $this->run_scenario( self::code( false, true ), 'debounce' ) );
	}

	public function test_a_signal_during_a_call_runs_one_more_call_after_it(): void {
		self::assertSame( array( 'first' => 1, 'during' => 1, 'after' => 2 ), $this->run_scenario( self::code( false, true ), 'busy' ) );
	}

	public function test_listeners_when_watching(): void {
		$out = $this->run_scenario( self::code( false, true ), 'listeners' );
		self::assertSame(
			array(
				'jq:added_to_cart',
				'jq:applied_coupon',
				'jq:removed_coupon',
				'jq:removed_from_cart',
				'jq:updated_cart_totals',
				'jq:updated_checkout',
				'jq:updated_wc_div',
				'jq:wc_cart_emptied',
				'wc-blocks_added_to_cart',
				'wc-blocks_removed_from_cart',
			),
			$out['events']
		);
		self::assertSame( array( 'type' => 'resource' ), $out['observed'] );
		self::assertTrue( $out['subscribed'] );
		self::assertSame( 'wc/store/cart', $out['key'] );
		self::assertFalse( $out['blocksGlobalRead'], 'wc.wcBlocksData is never read (WooCommerce warns about the dependency)' );
		self::assertSame( array(), $out['posts'] );
	}

	public function test_no_listeners_without_cart_events(): void {
		$out = $this->run_scenario( self::code( true, false ), 'listeners' );
		self::assertSame( array(), $out['events'] );
		self::assertNull( $out['observed'] );
		self::assertFalse( $out['subscribed'] );
		self::assertSame( array( 'fetch:{"s":"' . self::SID . '"}' ), $out['posts'], 'the sid still reaches the server for orders' );
	}

	public function test_listeners_wait_for_the_document(): void {
		$out = $this->run_scenario( self::code( false, true ), 'loading_document' );
		self::assertSame( 0, $out['before'] );
		self::assertContains( 'jq:added_to_cart', $out['after'] );
	}

	public function test_observer_reacts_to_cart_writes_only(): void {
		$out  = $this->run_scenario( self::code( false, true ), 'observer' );
		$hits = array_keys( array_filter( $out ) );
		sort( $hits );
		$expected = array(
			'fetch https://shop.example.com/?rest_route=%2Fwc%2Fstore%2Fv1%2Fcart%2Fremove-item',
			'fetch https://shop.example.com/?rest_route=/wc/store/v1/batch',
			'fetch https://shop.example.com/?wc-ajax=add_to_cart',
			'fetch https://shop.example.com/?wc-ajax=apply_coupon',
			'fetch https://shop.example.com/?wc-ajax=remove_coupon',
			'fetch https://shop.example.com/?wc-ajax=remove_from_cart',
			'fetch https://shop.example.com/?wc-ajax=update_order_review',
			'fetch https://shop.example.com/wp%2Djson/wc/store/v1/batch',
			'fetch https://shop.example.com/wp-json/wc/store/cart/add-item',
			'fetch https://shop.example.com/wp-json/wc/store/v1/batch',
			'fetch https://shop.example.com/wp-json/wc/store/v1/cart/add-item',
			'fetch https://shop.example.com/wp-json/wc/store/v1/cart/apply-coupon',
			'fetch https://shop.example.com/wp-json/wc/store/v1/cart/remove-coupon',
			'fetch https://shop.example.com/wp-json/wc/store/v1/cart/remove-item?key=x',
			'fetch https://shop.example.com/wp-json/wc/store/v1/cart/update-item',
		);
		$with_xhr = array();
		foreach ( $expected as $hit ) {
			$with_xhr[] = $hit;
			$with_xhr[] = 'xmlhttprequest ' . substr( $hit, 6 );
		}
		sort( $with_xhr );
		self::assertSame( $with_xhr, $hits, 'reads, the own sync call, other origins and other resource types are ignored' );
	}

	public function test_cart_store_changes(): void {
		self::assertSame(
			array( 'initial' => 0, 'same' => 0, 'qty' => 1, 'coupon' => 2, 'removed' => 3 ),
			$this->run_scenario( self::code( false, true ), 'store_changes' )
		);
		self::assertSame( 'ok', $this->run_scenario( self::code( false, true ), 'store_missing' ) );
	}

	public function test_failures_are_quiet(): void {
		self::assertSame( array(), $this->run_scenario( self::code(), 'no_fetch' ) );
		$out = $this->run_scenario( self::code( true, true ), 'failed_answer' );
		self::assertCount( 2, $out['posts'], 'a failed call does not block the next one' );
		self::assertSame( array(), $out['events'] );
	}

	/**
	 * Runs a scenario of shop-harness.cjs; skips the test when Node is missing.
	 *
	 * @return mixed Decoded output.
	 */
	private function run_scenario( string $code, string $scenario ): mixed {
		$bin   = getenv( 'NODE_BIN' ) ?: 'node';
		$pipes = array();
		$proc  = @proc_open( array( $bin, __DIR__ . '/shop-harness.cjs' ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes ); // phpcs:ignore
		if ( ! is_resource( $proc ) ) {
			self::markTestSkipped( 'Node is not available.' );
		}
		fwrite( $pipes[0], (string) json_encode( array( 'code' => $code, 'scenario' => $scenario ) ) );
		fclose( $pipes[0] );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $proc );
		if ( 127 === $status ) {
			self::markTestSkipped( 'Node is not available.' );
		}
		self::assertSame( 0, $status, $err );
		return json_decode( $out, true, 512, JSON_THROW_ON_ERROR );
	}
}
