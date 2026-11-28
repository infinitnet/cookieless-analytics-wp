<?php
/**
 * Status panel rows.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Admin\StatusPanel;
use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueStats;

final class StatusPanelTest extends AdminTestCase {

	/**
	 * @param list<array{label: string, value: string, level: string}> $rows
	 * @return array{label: string, value: string, level: string}|null
	 */
	private static function find( array $rows, string $label ): ?array {
		foreach ( $rows as $row ) {
			if ( $label === $row['label'] ) {
				return $row;
			}
		}
		return null;
	}

	public function test_send_test_rows(): void {
		$now = $this->clock->now();
		self::assertSame( array( 'label' => 'Last send test', 'value' => 'Not run yet.', 'level' => 'info' ), StatusPanel::send_test_rows( null, $now )[0] );
		self::assertSame( array( 'label' => 'Last send test', 'value' => 'Passed, 5 seconds ago', 'level' => 'ok' ), StatusPanel::send_test_rows( array( 'code' => 'ok', 'at' => $now - 5 ), $now )[0] );
		self::assertSame( 'warning', StatusPanel::send_test_rows( array( 'code' => 'test_stored', 'at' => $now ), $now )[0]['level'] );
		self::assertSame( array( 'label' => 'Last send test', 'value' => 'Failed (timeout), 1 hour ago', 'level' => 'error' ), StatusPanel::send_test_rows( array( 'code' => 'timeout', 'at' => $now - 3600 ), $now )[0] );
	}

	public function test_unconfigured_site(): void {
		$rows = StatusPanel::rows( $this->options(), null, null, $this->clock->now() );

		self::assertSame( 'warning', self::find( $rows, 'Engine' )['level'] ?? '' );
		self::assertSame( 'warning', self::find( $rows, 'Script tag' )['level'] ?? '' );
		self::assertSame( 'Not set', self::find( $rows, 'API key' )['value'] ?? '' );
		self::assertNull( self::find( $rows, 'Proxy secret' ) );
		self::assertStringContainsString( 'No order queue', self::find( $rows, 'Order queue' )['value'] ?? '' );
	}

	public function test_configured_direct_site_shows_discovery_and_only_the_key_prefix(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );

		$rows = StatusPanel::rows( $options, null, null, $this->clock->now() );
		$json = (string) json_encode( $rows );

		self::assertSame( 'https://engine.example.com, discovery answer from 2 minutes ago', self::find( $rows, 'Engine' )['value'] ?? '' );
		self::assertSame( 'script /_/e.js, events /_/e, namespace __ec', self::find( $rows, 'Discovered' )['value'] ?? '' );
		self::assertSame( 'Printed. Source: The engine (default)', self::find( $rows, 'Script tag' )['value'] ?? '' );
		self::assertSame( 'Stored encrypted (ab12cd34...)', self::find( $rows, 'API key' )['value'] ?? '' );
		self::assertStringNotContainsString( self::API_KEY, $json );
		self::assertStringNotContainsString( 'Zz_-9', $json );
	}

	public function test_tag_off_says_another_tool_adds_it(): void {
		$options = $this->configure();
		$options->update( array( 'print_tag' => '0' ) );

		$row = self::find( StatusPanel::rows( $options, null, null, 0 ), 'Script tag' );
		self::assertSame( 'info', $row['level'] ?? '' );
		self::assertStringContainsString( 'another tool', $row['value'] ?? '' );
	}

	public function test_proxy_fallback_reasons(): void {
		$options = $this->configure( false );
		self::assertSame( '', StatusPanel::proxy_fallback_reason( $options ) );

		$options->save_contract( self::contract( true ), 1 );
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->save_contract( self::contract( false ), 2 );
		self::assertSame( 'no_capability', StatusPanel::proxy_fallback_reason( $options ) );

		$options->save_contract( self::contract( true ), 3 );
		self::assertSame( 'no_secret', StatusPanel::proxy_fallback_reason( $options ) );

		$options->set_proxy_secret( self::PROXY_KEY );
		self::assertSame( 'not_checked', StatusPanel::proxy_fallback_reason( $options ) );

		$options->save_proxy_check( Contract::PROXY_CHECK_DENIED, self::SITE_KEY, 4 );
		self::assertSame( 'denied', StatusPanel::proxy_fallback_reason( $options ) );

		$options->save_proxy_check( Contract::PROXY_CHECK_OK, 'zzzzzzzzzz0123456789', 5 );
		self::assertSame( 'not_checked', StatusPanel::proxy_fallback_reason( $options ), 'A pass for another site key does not count.' );

		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, 6 );
		self::assertSame( '', StatusPanel::proxy_fallback_reason( $options ) );
		$rows = StatusPanel::rows( $options, null, null, 10 );
		self::assertSame( 'Printed. Source: This site, through WordPress', self::find( $rows, 'Script tag' )['value'] ?? '' );
		self::assertSame( 'Stored encrypted', self::find( $rows, 'Proxy secret' )['value'] ?? '' );
		self::assertStringNotContainsString( self::PROXY_KEY, (string) json_encode( $rows ) );

		foreach ( array( 'no_capability', 'no_secret', 'denied', 'not_checked' ) as $reason ) {
			self::assertStringContainsString( 'directly from the engine', StatusPanel::proxy_fallback_text( $reason ) );
		}
	}

	public function test_proxy_notes_of_the_proxy_module(): void {
		$options = $this->configure( false );
		$options->save_contract( self::contract( true ), 1 );
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->set_proxy_secret( self::PROXY_KEY );
		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, 2 );
		self::assertSame( 'proxy', $options->effective_tag_source() );

		$sub  = array( 'proxy_subdirectory' => 'Subdirectory note from the module.' );
		$rows = StatusPanel::rows( $options, null, null, 10, $sub );
		self::assertSame( 'subdirectory', StatusPanel::proxy_fallback_reason( $options, $sub ) );
		self::assertSame( 'Printed. Source: The engine (default)', self::find( $rows, 'Script tag' )['value'] ?? '' );
		self::assertSame( array( 'label' => 'Proxy', 'value' => 'Subdirectory note from the module.', 'level' => 'warning' ), self::find( $rows, 'Proxy' ) );

		$self = array( 'proxy_self_target' => '' );
		self::assertSame( 'self_target', StatusPanel::proxy_fallback_reason( $options, $self ) );
		$rows = StatusPanel::rows( $options, null, null, 10, $self );
		self::assertSame( 'Printed. Source: The engine (default)', self::find( $rows, 'Script tag' )['value'] ?? '' );
		self::assertStringContainsString( 'own address', self::find( $rows, 'Proxy' )['value'] ?? '' );

		$problem = array( 'proxy_no_address' => 'No address note.' );
		self::assertSame( '', StatusPanel::proxy_fallback_reason( $options, $problem ) );
		$rows = StatusPanel::rows( $options, null, null, 10, $problem );
		self::assertSame( 'Printed. Source: This site, through WordPress', self::find( $rows, 'Script tag' )['value'] ?? '' );
		self::assertNull( self::find( $rows, 'Proxy' ) );
		self::assertSame( array( 'label' => 'Last proxy problem', 'value' => 'No address note.', 'level' => 'warning' ), self::find( $rows, 'Last proxy problem' ) );

		$options->update( array( 'tag_source' => 'direct' ) );
		self::assertSame( '', StatusPanel::proxy_fallback_reason( $options, $sub ), 'Notes only count while the proxy is chosen.' );
		foreach ( array( 'subdirectory', 'self_target' ) as $reason ) {
			self::assertStringContainsString( 'directly from the engine', StatusPanel::proxy_fallback_text( $reason ) );
		}
	}

	public function test_fallback_row_is_shown(): void {
		$options = $this->configure( true );
		$options->update( array( 'tag_source' => 'proxy' ) );

		$row = self::find( StatusPanel::rows( $options, null, null, 0 ), 'Proxy' );
		self::assertSame( 'warning', $row['level'] ?? '' );
		self::assertStringContainsString( 'no proxy secret', $row['value'] ?? '' );
	}

	public function test_queue_figures(): void {
		$now   = $this->clock->now();
		$stats = new QueueStats(
			array(
				'held'    => 1,
				'due'     => 2,
				'sent'    => 40,
				'failed'  => 1,
				'skipped' => 3,
			),
			$now - 7 * 3600,
			'http_503',
			$now - 90,
			false,
			3,
			12
		);

		$rows = StatusPanel::rows( $this->configure(), $stats, null, $now );

		self::assertSame( '3 waiting, 40 sent, 1 failed, 3 skipped', self::find( $rows, 'Order queue' )['value'] ?? '' );
		self::assertSame( 'warning', self::find( $rows, 'Order queue' )['level'] ?? '' );
		self::assertSame( '7 hours old', self::find( $rows, 'Oldest waiting entry' )['value'] ?? '' );
		self::assertSame( 'warning', self::find( $rows, 'Oldest waiting entry' )['level'] ?? '' );
		self::assertSame( 'http_503, 1 minute ago', self::find( $rows, 'Last error' )['value'] ?? '' );
		self::assertSame( '25% (3 of 12 reported purchases)', self::find( $rows, 'Orders without session' )['value'] ?? '' );
		self::assertNull( self::find( $rows, 'Queue state' ) );
	}

	public function test_paused_and_empty_queue(): void {
		$paused = StatusPanel::rows( $this->configure(), new QueueStats( array(), null, '404', null, true ), null, 0 );
		self::assertSame( 'error', self::find( $paused, 'Order queue' )['level'] ?? '' );
		self::assertSame( 'error', self::find( $paused, 'Queue state' )['level'] ?? '' );
		self::assertSame(
			'Paused because the engine refused the API key, the site id or the site, or answered with a redirect. Check the Connection tab. The queue checks the key again on its own one hour after the pause, then at doubling intervals up to once a day, and resumes when the check passes; a new pause within an hour of such a resume continues the doubling; a passing Send test, or a Test connection whose API key step and key check pass, resumes it at once.',
			self::find( $paused, 'Queue state' )['value'] ?? ''
		);
		self::assertSame( '404', self::find( $paused, 'Last error' )['value'] ?? '' );

		$empty = StatusPanel::rows( $this->configure(), new QueueStats(), null, 0 );
		self::assertSame( 'ok', self::find( $empty, 'Order queue' )['level'] ?? '' );
		self::assertNull( self::find( $empty, 'Oldest waiting entry' ) );
		self::assertNull( self::find( $empty, 'Orders without session' ) );
		self::assertNull( self::find( $empty, 'Unlisted currency' ) );

		$unlisted = StatusPanel::rows( $this->configure(), new QueueStats( array( 'skipped' => 3 ), null, '', null, false, 0, 0, 3 ), null, 0 );
		self::assertSame( 'warning', self::find( $unlisted, 'Unlisted currency' )['level'] ?? '' );
		self::assertSame( '3 orders not reported: the engine does not accept their currency', self::find( $unlisted, 'Unlisted currency' )['value'] ?? '' );
	}

	public function test_last_check_rows(): void {
		$check = array(
			'at'        => $this->clock->now() - 30,
			'discovery' => array(
				'status' => 'ok',
				'code'   => '',
				'http'   => 200,
			),
			'api_key'   => array(
				'status' => 'error',
				'code'   => 'rejected',
				'http'   => 404,
			),
			'proxy'     => array(
				'status' => 'skipped',
				'code'   => 'no_capability',
				'http'   => 0,
			),
		);

		$rows = StatusPanel::check_rows( $check, $this->clock->now() );

		self::assertSame( array( 'ok', 'error', 'info', 'info' ), array_column( $rows, 'level' ) );
		self::assertSame( '30 seconds ago', $rows[3]['value'] );
		self::assertSame( array(), StatusPanel::check_rows( null, 0 ) );
		$all = StatusPanel::rows( $this->options(), null, $check, $this->clock->now() );
		self::assertSame( $rows, array_values( array_filter( $all, static fn( array $row ): bool => in_array( $row, $rows, true ) ) ) );
	}

	public function test_age(): void {
		self::assertSame( '1 second', StatusPanel::age( 1 ) );
		self::assertSame( '59 seconds', StatusPanel::age( 59 ) );
		self::assertSame( '1 minute', StatusPanel::age( 60 ) );
		self::assertSame( '59 minutes', StatusPanel::age( 3599 ) );
		self::assertSame( '1 hour', StatusPanel::age( 3600 ) );
		self::assertSame( '23 hours', StatusPanel::age( 86399 ) );
		self::assertSame( '2 days', StatusPanel::age( 2 * 86400 + 5 ) );
	}

	public function test_secret_texts_by_state(): void {
		self::assertSame( 'Set in wp-config.php (ab12cd34...)', StatusPanel::secret_text( Options::SECRET_CONSTANT, 'ab12cd34' ) );
		self::assertSame( 'Set in wp-config.php', StatusPanel::secret_text( Options::SECRET_CONSTANT, '' ) );
		self::assertStringContainsString( 'Enter it again', StatusPanel::secret_text( Options::SECRET_UNREADABLE, '' ) );
		self::assertStringContainsString( 'right form', StatusPanel::secret_text( Options::SECRET_INVALID_CONSTANT, '' ) );
		self::assertSame( 'Not set', StatusPanel::secret_text( Options::SECRET_NONE, '' ) );
	}

	public function test_render_escapes(): void {
		$html = self::capture(
			static fn() => StatusPanel::render(
				array(
					array(
						'label' => '<b>x</b>',
						'value' => '"><script>alert(1)</script>',
						'level' => 'ok" onclick="x',
					),
				)
			)
		);

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<b>', $html );
		self::assertStringNotContainsString( '" onclick', $html );
		self::assertStringContainsString( '&lt;script&gt;', $html );
	}
}
