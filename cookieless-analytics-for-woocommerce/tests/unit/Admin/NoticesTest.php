<?php
/**
 * Admin notices.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Admin\Notices;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;

final class NoticesTest extends AdminTestCase {

	/**
	 * @param list<array{type: string, code: string}> $notices
	 * @return array<string, string> Type by code.
	 */
	private static function codes( array $notices ): array {
		return array_column( $notices, 'type', 'code' );
	}

	private function collect( Options $options, ?QueueStats $stats = null, bool $https = true, bool $woo = false, bool $crypto = true ): array {
		return self::codes( Notices::collect( $options, $stats, $this->clock->now(), $https, $woo, $crypto ) );
	}

	public function test_fresh_install_only_asks_for_setup(): void {
		self::assertSame( array( 'not_configured' => 'info' ), $this->collect( $this->options() ) );
	}

	public function test_configured_site_without_problems_shows_nothing(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );

		self::assertSame( array(), $this->collect( $options, new QueueStats(), true, true ) );
	}

	public function test_site_without_https(): void {
		self::assertSame( 'warning', $this->collect( $this->configure(), null, false )['not_https'] ?? '' );
	}

	public function test_paused_queue_is_an_error_and_shows_on_every_screen(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );
		$notices = Notices::collect( $options, new QueueStats( array( 'due' => 2 ), $this->clock->now() - 86400, '404', null, true ), $this->clock->now(), false, true, true );

		self::assertSame(
			array(
				'queue_paused' => 'error',
				'not_https'    => 'warning',
			),
			self::codes( $notices )
		);
		self::assertSame( array( 'queue_paused' ), array_column( Notices::for_screen( $notices, 'edit-post' ), 'code' ) );
		self::assertSame( array( 'queue_paused', 'not_https' ), array_column( Notices::for_screen( $notices, 'dashboard' ), 'code' ) );
		self::assertCount( 2, Notices::for_screen( $notices, 'settings_page_cawp' ) );
		self::assertCount( 2, Notices::for_screen( $notices, 'plugins' ) );
	}

	public function test_stale_queue(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );
		$now = $this->clock->now();

		self::assertArrayNotHasKey( 'queue_stale', $this->collect( $options, new QueueStats( array( 'due' => 1 ), $now - 6 * 3600 ) ) );
		self::assertSame( 'warning', $this->collect( $options, new QueueStats( array( 'due' => 1 ), $now - 6 * 3600 - 1 ) )['queue_stale'] ?? '' );
	}

	public function test_orders_skipped_for_an_unlisted_currency_are_a_warning(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );
		self::assertArrayNotHasKey( 'unlisted_currency', $this->collect( $options, new QueueStats() ) );
		self::assertSame( 'warning', $this->collect( $options, new QueueStats( array( 'skipped' => 2 ), null, '', null, false, 0, 0, 2 ) )['unlisted_currency'] ?? '' );
		self::assertStringContainsString( 'does not accept their currency', Notices::message( 'unlisted_currency' ) );
	}

	public function test_secret_problems_are_errors(): void {
		$this->options( 'old-salt-material-from-before-the-change-0000' )->set_api_key( self::API_KEY );
		self::assertSame( 'error', $this->collect( $this->configure() )['secret_unreadable'] ?? '' );

		$this->constants[ Options::PROXY_SECRET_CONSTANT ] = 'short';
		self::assertSame( 'error', $this->collect( $this->configure() )['invalid_constant'] ?? '' );
	}

	public function test_missing_api_key_with_store(): void {
		$options = $this->configure();
		self::assertSame( 'warning', $this->collect( $options, null, true, true )['no_api_key'] ?? '' );
		self::assertArrayNotHasKey( 'no_api_key', $this->collect( $options, null, true, false ) );

		$options->update( array( 'send_orders' => '0' ) );
		self::assertArrayNotHasKey( 'no_api_key', $this->collect( $options, null, true, true ) );
	}

	public function test_no_crypto_unless_the_key_is_a_constant(): void {
		$options = $this->configure();
		self::assertSame( 'warning', $this->collect( $options, null, true, false, false )['no_crypto'] ?? '' );

		$this->constants[ Options::API_KEY_CONSTANT ] = self::API_KEY;
		self::assertArrayNotHasKey( 'no_crypto', $this->collect( $options, null, true, false, false ) );
	}

	public function test_proxy_fallback(): void {
		$options = $this->configure( true );
		$options->update( array( 'tag_source' => 'proxy' ) );

		self::assertSame( 'warning', $this->collect( $options )['proxy_fallback'] ?? '' );
	}

	public function test_messages_and_render(): void {
		foreach ( array( 'queue_paused', 'secret_unreadable', 'invalid_constant', 'not_configured', 'not_https', 'proxy_fallback', 'queue_stale', 'no_api_key', 'no_crypto' ) as $code ) {
			self::assertNotSame( '', Notices::message( $code ), $code );
			self::assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', Notices::message( $code ) );
		}
		$html = self::capture(
			static fn() => Notices::render(
				array(
					array(
						'type' => 'error',
						'code' => 'queue_paused',
					),
					array(
						'type' => 'info',
						'code' => 'unknown',
					),
				),
				'https://shop.example.com/wp-admin/options-general.php?page=cawp&tab=status'
			)
		);

		self::assertSame( 1, substr_count( $html, '<div class="notice' ) );
		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'data-cawp-notice="queue_paused"', $html );
		self::assertStringContainsString( 'page=cawp&amp;tab=status', $html );
	}
}
