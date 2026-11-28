<?php
/**
 * Tests of uninstall.php against an in-memory WordPress (uninstall-runner.php), one PHP process per run.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Uninstall;

use PHPUnit\Framework\TestCase;

final class UninstallTest extends TestCase {

	/** Every option the plugin writes, besides locks and transients. */
	private const PLUGIN_OPTIONS = array( 'cawp_settings', 'cawp_contract', 'cawp_proxy_check', 'cawp_api_key', 'cawp_proxy_secret', 'cawp_ref_secret', 'cawp_queue', 'cawp_outbox_version' );

	/**
	 * A site with every kind of plugin data next to data of WordPress and other plugins.
	 *
	 * @param mixed $remove_data Stored value of the setting; null leaves the setting out (default on).
	 * @param bool  $woo         Whether the site has the WooCommerce and Action Scheduler tables.
	 * @return array<string, mixed>
	 */
	private static function site( mixed $remove_data, bool $woo = true ): array {
		$settings = array( 'engine_url' => 'https://engine.example.com', 'site_key' => 'abcdefghij0123456789' );
		if ( null !== $remove_data ) {
			$settings['remove_data'] = $remove_data;
		}
		$options = array(
			'blogname'                          => 'Example',
			'cawp_settings'                     => $settings,
			'cawp_contract'                     => array( 'at' => 1 ),
			'cawp_proxy_check'                  => array( 'result' => 'ok' ),
			'cawp_api_key'                      => 'cawp1:abc',
			'cawp_proxy_secret'                 => 'cawp1:def',
			'cawp_ref_secret'                   => str_repeat( 'a', 64 ),
			'cawp_queue'                        => array( 'paused' => false, 'probes' => 2, 'probe_resumed_at' => 1700000000 ),
			'cawp_outbox_version'               => '1',
			'cawp_lock_flush'                   => '123|abc',
			'cawp_lock_cleanup'                 => '124|abd',
			'_transient_cawp_last_check'        => array( 'steps' => array() ),
			'_transient_timeout_cawp_last_check' => 1800000000,
			'_transient_cawp_v_0123456789abcdef0123456789abcdef' => array( 'sid' => 'x' ),
			'_transient_timeout_cawp_v_0123456789abcdef0123456789abcdef' => 1800000000,
			// Proxy state (Proxy\WpStateStore without a persistent object cache).
			'_transient_cawp_px_script'         => array( 'body' => 'x' ),
			'_transient_timeout_cawp_px_script' => 1800000000,
			'_transient_cawp_px_brk'            => array( 'fails' => 1 ),
			'_transient_cawp_px_v_0123456789abcdef01234567' => array( 'tokens' => 3, 'at' => 4 ),
			'_transient_timeout_cawp_px_v_0123456789abcdef01234567' => 1800000000,
			// Look alike names of other code: the underscore in the prefix must not act as a wildcard.
			'_transient_cawpother'              => 'other',
			'cawplock_other'                    => 'other',
			'_transient_other'                  => 'other',
		);
		$tables = array( 'options' => array() );
		if ( $woo ) {
			$tables += array(
				'cawp_outbox'             => array( array( 'id' => 1 ) ),
				'wc_orders_meta'          => array(
					array( 'order_id' => 10, 'meta_key' => '_cawp_reported' ),
					array( 'order_id' => 10, 'meta_key' => '_cawp_objected' ),
					array( 'order_id' => 10, 'meta_key' => '_other_meta' ),
				),
				'postmeta'                => array(
					array( 'post_id' => 10, 'meta_key' => '_cawp_reported' ),
					array( 'post_id' => 10, 'meta_key' => '_cawp_objected' ),
					array( 'post_id' => 10, 'meta_key' => '_other_meta' ),
				),
				'actionscheduler_actions' => array(
					array( 'action_id' => 1, 'hook' => 'cawp_flush', 'status' => 'pending' ),
					array( 'action_id' => 2, 'hook' => 'cawp_cleanup', 'status' => 'pending' ),
					array( 'action_id' => 3, 'hook' => 'cawp_flush', 'status' => 'complete' ),
					array( 'action_id' => 4, 'hook' => 'woocommerce_cleanup_draft_orders', 'status' => 'pending' ),
				),
				'actionscheduler_logs'    => array(
					array( 'action_id' => 1 ),
					array( 'action_id' => 3 ),
					array( 'action_id' => 4 ),
				),
				'actionscheduler_groups'  => array(
					array( 'slug' => 'cookieless-analytics' ),
					array( 'slug' => 'woocommerce-db-updates' ),
				),
			);
		}
		return array(
			'options' => $options,
			'tables'  => $tables,
			'cron'    => array( 'cawp_flush', 'cawp_cleanup', 'cawp_proxy_daily_check', 'wp_version_check' ),
		);
	}

	/**
	 * Runs uninstall.php in its own PHP process.
	 *
	 * @param array<string, mixed> $scenario Scenario for uninstall-runner.php.
	 * @return array<string, mixed> State after the run.
	 */
	private static function uninstall( array $scenario ): array {
		$file = tempnam( sys_get_temp_dir(), 'cawp-uninstall-' );
		self::assertIsString( $file );
		file_put_contents( $file, json_encode( $scenario, JSON_THROW_ON_ERROR ) );
		$pipes   = array();
		$process = proc_open(
			array( PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'log_errors=0', __DIR__ . '/uninstall-runner.php', $file ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		self::assertIsResource( $process );
		$out  = (string) stream_get_contents( $pipes[1] );
		$err  = (string) stream_get_contents( $pipes[2] );
		$code = proc_close( $process );
		unlink( $file );
		self::assertSame( '', $err, 'no notice, warning or deprecation at E_ALL' );
		self::assertSame( 0, $code, $out );
		return json_decode( $out, true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * @param array<string, mixed> $site Site state.
	 * @return list<string>
	 */
	private static function option_names( array $site ): array {
		$names = array_keys( $site['options'] );
		sort( $names );
		return $names;
	}

	/**
	 * @param array<string, mixed> $site  Site state.
	 * @param string               $table Table without prefix.
	 * @param string               $col   Column.
	 * @return list<mixed>
	 */
	private static function column( array $site, string $table, string $col ): array {
		return array_column( $site['tables'][ $table ] ?? array(), $col );
	}

	/**
	 * What a site with "Remove all plugin data on uninstall" on looks like after uninstall.
	 *
	 * @param array<string, mixed> $site Site state.
	 */
	private static function assert_all_removed( array $site ): void {
		self::assertSame( array( '_transient_cawpother', '_transient_other', 'blogname', 'cawplock_other' ), self::option_names( $site ), 'only foreign options stay' );
		self::assertArrayNotHasKey( 'cawp_outbox', $site['tables'], 'outbox table dropped' );
		self::assertSame( array( '_other_meta' ), self::column( $site, 'wc_orders_meta', 'meta_key' ), 'HPOS order meta' );
		self::assertSame( array( '_other_meta' ), self::column( $site, 'postmeta', 'meta_key' ), 'post meta' );
		self::assertSame( array( 4 ), self::column( $site, 'actionscheduler_actions', 'action_id' ), 'every action of the queue removed, others kept' );
		self::assertSame( array( 4 ), self::column( $site, 'actionscheduler_logs', 'action_id' ), 'their logs removed' );
		self::assertSame( array( 'woocommerce-db-updates' ), self::column( $site, 'actionscheduler_groups', 'slug' ), 'group removed' );
		self::assertSame( array( 'wp_version_check' ), $site['cron'], 'WP-Cron fallback cleared' );
	}

	/**
	 * What a site with the setting off looks like after uninstall: settings, secret, table, meta and history stay.
	 *
	 * @param array<string, mixed> $site Site state.
	 */
	private static function assert_data_kept( array $site ): void {
		$expected = array_merge( self::PLUGIN_OPTIONS, array( '_transient_cawpother', '_transient_other', 'blogname', 'cawplock_other' ) );
		sort( $expected );
		self::assertSame( $expected, self::option_names( $site ), 'options kept; locks and transients removed' );
		self::assertSame( array( array( 'id' => 1 ) ), $site['tables']['cawp_outbox'], 'outbox table kept' );
		self::assertSame( array( '_cawp_reported', '_cawp_objected', '_other_meta' ), self::column( $site, 'wc_orders_meta', 'meta_key' ) );
		self::assertSame( array( '_cawp_reported', '_cawp_objected', '_other_meta' ), self::column( $site, 'postmeta', 'meta_key' ) );
		$pending = array_filter( $site['tables']['actionscheduler_actions'], static fn( array $row ): bool => 'pending' === $row['status'] && str_starts_with( $row['hook'], 'cawp_' ) );
		self::assertSame( array(), array_values( $pending ), 'no pending action of the queue' );
		self::assertContains( 3, self::column( $site, 'actionscheduler_actions', 'action_id' ), 'past action kept' );
		self::assertContains( 4, self::column( $site, 'actionscheduler_actions', 'action_id' ), 'foreign action kept' );
		self::assertContains( 'cookieless-analytics', self::column( $site, 'actionscheduler_groups', 'slug' ) );
		self::assertSame( array( 'wp_version_check' ), $site['cron'], 'WP-Cron fallback cleared' );
	}

	public function test_default_setting_removes_everything(): void {
		$state = self::uninstall( array( 'sites' => array( 1 => self::site( null ) ) ) );
		self::assert_all_removed( $state['sites'][1] );
		self::assertContains( '1:as_unschedule_all_actions cawp_flush cookieless-analytics', $state['calls'] );
		self::assertContains( '1:as_unschedule_all_actions cawp_cleanup cookieless-analytics', $state['calls'] );
		self::assertContains( '1:delete_post_meta_by_key _cawp_reported', $state['calls'] );
		self::assertContains( '1:delete_post_meta_by_key _cawp_objected', $state['calls'] );
		self::assertContains( '1:wp_cache_flush_group orders', $state['calls'] );
	}

	public function test_proxy_state_is_removed_by_name_for_object_caches(): void {
		foreach ( array( true, false ) as $setting ) {
			$state = self::uninstall( array( 'sites' => array( 1 => self::site( $setting, false ) ) ) );
			self::assertSame( array( 'wp_version_check' ), $state['sites'][1]['cron'], 'daily proxy recheck cleared' );
			self::assertContains( '1:wp_clear_scheduled_hook cawp_proxy_daily_check', $state['calls'] );
			self::assertContains( '1:delete_transient cawp_outbox_retry', $state['calls'] );
			foreach ( array( 'script', 'script_lock', 'brk', 'site', 'note' ) as $key ) {
				self::assertContains( '1:delete_transient cawp_px_' . $key, $state['calls'] );
				self::assertContains( '1:wp_cache_delete cawp_proxy ' . $key, $state['calls'] );
			}
			self::assertSame( array(), preg_grep( '/^_transient_(timeout_)?cawp_px_/', self::option_names( $state['sites'][1] ) ), 'every proxy transient row removed' );
		}
	}

	public function test_setting_on_removes_everything(): void {
		self::assert_all_removed( self::uninstall( array( 'sites' => array( 1 => self::site( true ) ) ) )['sites'][1] );
	}

	public function test_setting_off_keeps_settings_secret_table_and_meta(): void {
		$state = self::uninstall( array( 'sites' => array( 1 => self::site( false ) ) ) );
		self::assert_data_kept( $state['sites'][1] );
		// The API canceled the pending actions; the canceled rows are history and stay.
		$canceled = array_column( array_filter( $state['sites'][1]['tables']['actionscheduler_actions'], static fn( array $r ): bool => 'canceled' === $r['status'] ), 'action_id' );
		self::assertSame( array( 1, 2 ), array_values( $canceled ) );
		self::assertNotContains( '1:delete_post_meta_by_key _cawp_reported', $state['calls'] );
		self::assertNotContains( '1:delete_post_meta_by_key _cawp_objected', $state['calls'] );
		foreach ( self::PLUGIN_OPTIONS as $option ) {
			self::assertNotContains( '1:delete_option ' . $option, $state['calls'] );
		}
	}

	public function test_setting_off_as_stored_by_a_form(): void {
		self::assert_data_kept( self::uninstall( array( 'sites' => array( 1 => self::site( '0' ) ) ) )['sites'][1] );
	}

	public function test_unreadable_setting_counts_as_the_default(): void {
		self::assert_all_removed( self::uninstall( array( 'sites' => array( 1 => self::site( 'maybe' ) ) ) )['sites'][1] );
	}

	public function test_without_action_scheduler_api_the_table_rows_go(): void {
		$state = self::uninstall(
			array(
				'as_api' => false,
				'sites'  => array( 1 => self::site( false ) ),
			)
		);
		self::assert_data_kept( $state['sites'][1] );
		self::assertSame( array( 3, 4 ), self::column( $state['sites'][1], 'actionscheduler_actions', 'action_id' ), 'pending actions of the queue deleted' );
		self::assertSame( array( 3, 4 ), self::column( $state['sites'][1], 'actionscheduler_logs', 'action_id' ), 'and their logs' );
	}

	public function test_site_without_woocommerce_tables(): void {
		$state = self::uninstall( array( 'sites' => array( 1 => self::site( null, false ) ) ) );
		$site  = $state['sites'][1];
		self::assertSame( array( '_transient_cawpother', '_transient_other', 'blogname', 'cawplock_other' ), self::option_names( $site ) );
		self::assertSame( array( 'wp_version_check' ), $site['cron'] );
		self::assertSame( array(), preg_grep( '/^1:as_unschedule/', $state['calls'] ), 'Action Scheduler is not asked about a site without its table' );
		self::assertSame( array(), preg_grep( '/ FROM `?wp_(actionscheduler|wc_orders_meta|cawp_outbox)/', $state['queries'] ), 'no statement on a missing table (DROP TABLE IF EXISTS aside)' );
	}

	public function test_multisite_each_site_by_its_own_setting(): void {
		$state = self::uninstall(
			array(
				'multisite' => true,
				'current'   => 1,
				'sites'     => array(
					1 => self::site( null ),
					2 => self::site( false ),
					3 => self::site( true, false ),
				),
			)
		);
		self::assert_all_removed( $state['sites'][1] );
		self::assert_data_kept( $state['sites'][2] );
		self::assertSame( array( '_transient_cawpother', '_transient_other', 'blogname', 'cawplock_other' ), self::option_names( $state['sites'][3] ) );
		self::assertSame( 1, $state['current'], 'back on the site the uninstall started on' );
		self::assertSame( array(), $state['stack'], 'every switch restored' );
		$switches = array_values( preg_grep( '/:(switch_to_blog|restore_current_blog)$/', $state['calls'] ) );
		self::assertSame( array( '1:switch_to_blog', '1:restore_current_blog', '2:switch_to_blog', '2:restore_current_blog', '3:switch_to_blog', '3:restore_current_blog' ), $switches );
		self::assertContains( '2:as_unschedule_all_actions cawp_flush cookieless-analytics', $state['calls'], 'Action Scheduler asked on each site' );
		foreach ( $state['queries'] as $sql ) {
			self::assertDoesNotMatchRegularExpression( '/\bwp_4_/', $sql );
		}
	}

	public function test_multisite_started_from_another_site(): void {
		$state = self::uninstall(
			array(
				'multisite' => true,
				'current'   => 2,
				'sites'     => array(
					1 => self::site( false ),
					2 => self::site( null ),
				),
			)
		);
		self::assert_data_kept( $state['sites'][1] );
		self::assert_all_removed( $state['sites'][2] );
		self::assertSame( 2, $state['current'] );
	}

	public function test_nothing_happens_outside_an_uninstall(): void {
		$before = self::site( null );
		$state  = self::uninstall(
			array(
				'define_uninstall' => false,
				'sites'            => array( 1 => $before ),
			)
		);
		self::assertSame( $before['options'], $state['sites'][1]['options'] );
		self::assertSame( $before['tables'], $state['sites'][1]['tables'] );
		self::assertSame( array(), $state['calls'] );
		self::assertSame( array(), $state['queries'] );
	}
}
