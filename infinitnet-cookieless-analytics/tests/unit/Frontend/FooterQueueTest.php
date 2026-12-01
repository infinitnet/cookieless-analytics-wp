<?php
/**
 * The footer block that hands the page queue to the engine script.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Frontend\FooterQueue;
use Infinitnet\CookielessAnalyticsWP\Support\EventBuffer;
use PHPUnit\Framework\TestCase;

final class FooterQueueTest extends TestCase {

	public function test_empty_queue_prints_nothing(): void {
		self::assertSame( '', FooterQueue::script( new Names(), array() ) );
	}

	public function test_pushes_events_to_the_namespace_queue(): void {
		$buffer = new EventBuffer();
		$buffer->push( 'view_item', array( 'id' => 12, 'name' => 'Mug', 'price' => 9.5 ), true );
		$buffer->push( 'add_to_cart', array( 'qty' => 1 ) );
		$js = FooterQueue::script( new Names(), $buffer->entries() );
		self::assertStringContainsString( '(window,"__ecq",[["view_item",{"id":12,"name":"Mug","price":9.5},1],["add_to_cart",{"qty":1},0]]);', $js );
		self::assertStringContainsString( 'a.push(["event",e[i][0],e[i][1]])', $js );
		self::assertStringContainsString( 't==="reload"||t==="back_forward"', $js );
		self::assertStringContainsString( 'a=w[q]=w[q]||[]', $js, 'works before and after the engine replaced the queue' );
	}

	public function test_script_skips_first_navigation_events_on_reload_when_run(): void {
		$buffer = new EventBuffer();
		$buffer->push( 'view_item', array( 'id' => 1 ), true );
		$buffer->push( 'add_to_cart', array( 'qty' => 2 ) );
		$js = FooterQueue::script( new Names(), $buffer->entries() );
		// Runs the block in Node against a stub window: before the engine started (array queue) and after it
		// replaced the queue with its push object, for each navigation type.
		$runner = 'const code=' . json_encode( $js ) . ';const out={};'
			. 'for(const type of ["navigate","reload","back_forward",""]){for(const started of [0,1]){const got=[];'
			. 'const w={performance:{getEntriesByType:()=>type?[{type}]:[]}};if(started)w.__ecq={push:(x)=>got.push(x)};'
			. 'new Function("window",code)(w);out[type+":"+started]=(started?got:w.__ecq).map((x)=>x[0]+"/"+x[1]).join(",")}}'
			. 'process.stdout.write(JSON.stringify(out));';
		$result = $this->node( $runner );
		$all    = 'event/view_item,event/add_to_cart';
		$repeat = 'event/add_to_cart';
		self::assertSame(
			array(
				'navigate:0'     => $all,
				'navigate:1'     => $all,
				'reload:0'       => $repeat,
				'reload:1'       => $repeat,
				'back_forward:0' => $repeat,
				'back_forward:1' => $repeat,
				':0'             => $all,
				':1'             => $all,
			),
			$result
		);
	}

	/**
	 * Runs JavaScript in Node and decodes its JSON output; skips the test when Node is not available.
	 */
	private function node( string $code ): array {
		$bin   = getenv( 'NODE_BIN' ) ?: 'node';
		$pipes = array();
		$proc  = @proc_open( array( $bin, '-e', $code ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes ); // phpcs:ignore
		if ( ! is_resource( $proc ) ) {
			self::markTestSkipped( 'Node is not available.' );
		}
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $proc );
		if ( 127 === $status ) {
			self::markTestSkipped( 'Node is not available.' );
		}
		self::assertSame( 0, $status, $err );
		$data = json_decode( $out, true );
		self::assertIsArray( $data );
		return $data;
	}

	public function test_custom_namespace(): void {
		$js = FooterQueue::script( new Names( '__shop' ), array( $this->entry( 'x' ) ) );
		self::assertStringContainsString( '(window,"__shopq",', $js );
	}

	public function test_empty_and_numeric_props_stay_objects(): void {
		$js = FooterQueue::script(
			new Names(),
			array(
				$this->entry( 'a' ),
				array(
					'name'             => 'b',
					'props'            => array( '0' => 'x' ),
					'first_navigation' => false,
				),
			)
		);
		self::assertStringContainsString( '[["a",{},0],["b",{"0":"x"},0]]', $js );
	}

	public function test_script_breakout_is_escaped(): void {
		$js = FooterQueue::script(
			new Names(),
			array(
				array(
					'name'             => 'a',
					'props'            => array( 'name' => '</script><script>alert("x")</script> & \'q\'' ),
					'first_navigation' => false,
				),
			)
		);
		self::assertStringNotContainsString( '</script', $js );
		$data = substr( $js, (int) strpos( $js, '(window,' ) );
		self::assertStringNotContainsString( '<', $data );
		self::assertStringNotContainsString( '>', $data );
		self::assertStringContainsString( '\u003C/script\u003E', $js );
		self::assertStringContainsString( '\u0026', $js );
		self::assertStringContainsString( '\u0027q\u0027', $js );
	}

	public function test_json_never_fails(): void {
		self::assertSame( '"\ufffd"', FooterQueue::json( "\xff" ) );
		self::assertSame( '"a/b"', FooterQueue::json( 'a/b' ) );
	}

	public function test_extra_code_follows_the_pushes(): void {
		$js = FooterQueue::script( new Names(), array( $this->entry( 'x' ) ), array( 'var a=1;', 'var b=2;' ) );
		$parts = explode( "\n", $js );
		self::assertCount( 3, $parts );
		self::assertSame( 'var a=1;', $parts[1] );
		self::assertSame( 'var b=2;', $parts[2] );
		self::assertSame( 'var a=1;', FooterQueue::script( new Names(), array(), array( 'var a=1;' ) ) );
	}

	public function test_add_code_rules(): void {
		$queue = $this->queue( new EventBuffer(), false );
		self::assertTrue( $queue->add_code( 'shop', 'var a=1;' ) );
		self::assertTrue( $queue->add_code( 'shop', 'var a=2;' ), 'same id replaces' );
		self::assertFalse( $queue->add_code( 'Bad Id', 'var a=1;' ) );
		self::assertFalse( $queue->add_code( 'x', '   ' ) );
		self::assertFalse( $queue->add_code( 'x', 'a="</SCRIPT>"' ) );
		self::assertFalse( $queue->add_code( 'x', 'a="<!--"' ) );
	}

	public function test_flush_drains_and_closes_the_queue_even_when_not_allowed(): void {
		$buffer = new EventBuffer();
		$buffer->push( 'view_cart' );
		$queue = $this->queue( $buffer, false );
		$queue->flush();
		self::assertSame( array(), $buffer->entries() );
		self::assertFalse( $buffer->push( 'late' ), 'nothing is added after the footer' );
		self::assertFalse( $queue->add_code( 'late', 'var a=1;' ) );
	}

	public function test_flush_with_nothing_to_print_registers_nothing(): void {
		// An allowed page with an empty queue returns before any WordPress call.
		$calls = 0;
		$queue = new FooterQueue(
			new EventBuffer(),
			static fn(): Names => new Names(),
			static function () use ( &$calls ): bool {
				++$calls;
				return true;
			}
		);
		$queue->flush();
		$queue->flush();
		self::assertSame( 1, $calls, 'runs once' );
	}

	public function test_inline_attributes_only_on_the_queue_block(): void {
		$queue = $this->queue( new EventBuffer(), true );
		$attrs = $queue->inline_attributes( array( 'id' => 'cawp-q-js-after' ) );
		self::assertSame( '1', $attrs['data-no-optimize'] );
		self::assertSame( 'false', $attrs['data-cfasync'] );
		self::assertSame( array( 'id' => 'other-js-after' ), $queue->inline_attributes( array( 'id' => 'other-js-after' ) ) );
	}

	public function test_names_and_priority(): void {
		self::assertTrue( Names::is_neutral( FooterQueue::HANDLE ) );
		self::assertTrue( Names::is_neutral( FooterQueue::TAG_ID ) );
		self::assertLessThan( 20, FooterQueue::PRIORITY, 'before wp_print_footer_scripts' );
		self::assertGreaterThan( 10, FooterQueue::PRIORITY, 'after other parts push at the default priority' );
	}

	private function queue( EventBuffer $buffer, bool $allowed ): FooterQueue {
		return new FooterQueue( $buffer, static fn(): Names => new Names(), static fn(): bool => $allowed );
	}

	private function entry( string $name ): array {
		return array(
			'name'             => $name,
			'props'            => array(),
			'first_navigation' => false,
		);
	}
}
