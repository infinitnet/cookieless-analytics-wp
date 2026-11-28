<?php
/**
 * Exclusion rules of the script tag.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Frontend;

use Infinitnet\CookielessAnalyticsWP\Frontend\Exclusions;
use Infinitnet\CookielessAnalyticsWP\Frontend\TagContext;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExclusionsTest extends TestCase {

	private int $filter_calls = 0;

	private function reason( bool $configured, array $settings, TagContext $context, bool $filter = true ): string {
		$this->filter_calls = 0;
		return Exclusions::reason(
			$configured,
			array_merge( Options::defaults(), $settings ),
			$context,
			function () use ( $filter ): bool {
				++$this->filter_calls;
				return $filter;
			}
		);
	}

	public function test_visitor_on_a_normal_page_gets_the_tag(): void {
		self::assertSame( Exclusions::PRINT, $this->reason( true, array(), new TagContext() ) );
		self::assertSame( 1, $this->filter_calls );
	}

	public function test_not_configured_wins_over_everything(): void {
		self::assertSame( Exclusions::NOT_CONFIGURED, $this->reason( false, array( 'print_tag' => false ), new TagContext( array( 'admin' ), true, array( 'administrator' ) ) ) );
		self::assertSame( 0, $this->filter_calls );
	}

	public static function contexts(): array {
		return array(
			'admin'      => array( 'admin' ),
			'feed'       => array( 'feed' ),
			'rest'       => array( 'rest' ),
			'preview'    => array( 'preview' ),
			'customizer' => array( 'customizer' ),
			'embed'      => array( 'embed' ),
		);
	}

	#[DataProvider( 'contexts' )]
	public function test_request_kinds_without_tag( string $kind ): void {
		self::assertSame( Exclusions::CONTEXT, $this->reason( true, array(), new TagContext( array( $kind ) ) ) );
		self::assertSame( 0, $this->filter_calls, 'the filter is only asked when the built-in rules pass' );
	}

	public function test_order_pages_are_skipped_by_default(): void {
		self::assertSame( Exclusions::ORDER_PAGE, $this->reason( true, array(), new TagContext( array(), true ) ) );
		self::assertSame( Exclusions::ORDER_PAGE, $this->reason( true, array( 'skip_order_pages' => true ), new TagContext( array(), true ) ) );
	}

	public function test_order_pages_get_the_tag_when_the_setting_is_off(): void {
		self::assertSame( Exclusions::PRINT, $this->reason( true, array( 'skip_order_pages' => false ), new TagContext( array(), true ) ) );
	}

	public function test_excluded_roles(): void {
		self::assertSame( Exclusions::ROLE, $this->reason( true, array(), new TagContext( array(), false, array( 'administrator' ) ) ) );
		self::assertSame( Exclusions::ROLE, $this->reason( true, array(), new TagContext( array(), false, array( 'customer', 'shop_manager' ) ) ) );
		self::assertSame( Exclusions::PRINT, $this->reason( true, array(), new TagContext( array(), false, array( 'customer' ) ) ) );
		self::assertSame( Exclusions::PRINT, $this->reason( true, array( 'excluded_roles' => array() ), new TagContext( array(), false, array( 'administrator' ) ) ) );
		self::assertSame( Exclusions::ROLE, $this->reason( true, array( 'excluded_roles' => array( 'customer' ) ), new TagContext( array(), false, array( 'customer' ) ) ) );
	}

	public function test_filter_false_removes_the_tag(): void {
		self::assertSame( Exclusions::FILTER, $this->reason( true, array(), new TagContext(), false ) );
		self::assertSame( 1, $this->filter_calls );
	}

	public function test_filter_must_return_exactly_true(): void {
		$reason = Exclusions::reason( true, Options::defaults(), new TagContext(), static fn(): mixed => 1 );
		self::assertSame( Exclusions::FILTER, $reason );
	}

	public function test_print_off_keeps_the_queue(): void {
		$reason = $this->reason( true, array( 'print_tag' => false ), new TagContext() );
		self::assertSame( Exclusions::PRINT_OFF, $reason );
		self::assertFalse( Exclusions::prints_tag( $reason ) );
		self::assertTrue( Exclusions::prints_queue( $reason ) );
	}

	public function test_print_off_does_not_override_an_exclusion(): void {
		self::assertSame( Exclusions::ROLE, $this->reason( true, array( 'print_tag' => false ), new TagContext( array(), false, array( 'editor' ) ) ) );
		self::assertSame( Exclusions::FILTER, $this->reason( true, array( 'print_tag' => false ), new TagContext(), false ) );
	}

	public function test_tag_and_queue_per_reason(): void {
		$table = array(
			Exclusions::PRINT          => array( true, true ),
			Exclusions::PRINT_OFF      => array( false, true ),
			Exclusions::NOT_CONFIGURED => array( false, false ),
			Exclusions::CONTEXT        => array( false, false ),
			Exclusions::ORDER_PAGE     => array( false, false ),
			Exclusions::ROLE           => array( false, false ),
			Exclusions::FILTER         => array( false, false ),
		);
		foreach ( $table as $reason => $expected ) {
			self::assertSame( $expected, array( Exclusions::prints_tag( $reason ), Exclusions::prints_queue( $reason ) ), (string) $reason );
		}
	}

	public function test_context_keeps_only_strings(): void {
		$context = new TagContext( array( 'feed', 3, null ), false, array( 'customer', false ) );
		self::assertSame( array( 'feed' ), $context->kinds );
		self::assertSame( array( 'customer' ), $context->roles );
		self::assertSame( array( 'order-received', 'order-pay', 'view-order' ), TagContext::ORDER_ENDPOINTS );
	}
}
