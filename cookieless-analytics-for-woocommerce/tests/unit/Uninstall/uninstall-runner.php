<?php
/**
 * Runs uninstall.php once against an in-memory WordPress: options, tables and post meta per site, the multisite
 * functions, Action Scheduler and WP-Cron stubs, and a `wpdb` stand-in that understands the statements
 * uninstall.php sends (any other statement fails the run). UninstallTest starts it in its own PHP process, because
 * uninstall.php needs WP_UNINSTALL_PLUGIN and global WordPress functions.
 *
 * Usage: php uninstall-runner.php <scenario.json>; prints the state after the run as JSON.
 *
 * Scenario: {
 *   "define_uninstall": true, "multisite": false, "current": 1, "as_api": true,
 *   "sites": { "<id>": { "options": {name: value}, "tables": {"<table without prefix>": [rows]}, "cron": [hooks] } }
 * }
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

// phpcs:disable -- test double of WordPress.

$cawp_scenario = json_decode( (string) file_get_contents( $argv[1] ), true, 512, JSON_THROW_ON_ERROR );

/** In-memory sites. */
final class Cawp_Fake_World {

	/** @var array<int, array{options: array<string, mixed>, tables: array<string, list<array<string, mixed>>>, cron: list<string>}> */
	public static array $sites = array();

	public static int $current = 1;

	/** @var list<int> */
	public static array $stack = array();

	/** @var list<string> */
	public static array $calls = array();

	public static function prefix( int $site ): string {
		return 1 === $site ? 'wp_' : 'wp_' . $site . '_';
	}

	/** @return array{options: array<string, mixed>, tables: array<string, list<array<string, mixed>>>, cron: list<string>} */
	public static function &site(): array {
		return self::$sites[ self::$current ];
	}

	public static function call( string $what ): void {
		self::$calls[] = self::$current . ':' . $what;
	}
}

/** `wpdb` for the statements of uninstall.php. */
final class Cawp_Fake_Wpdb {

	public string $prefix = 'wp_';

	public string $options = 'wp_options';

	/** @var list<string> */
	public array $queries = array();

	public function sync(): void {
		$this->prefix  = Cawp_Fake_World::prefix( Cawp_Fake_World::$current );
		$this->options = $this->prefix . 'options';
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[dsi]/',
			static function ( array $m ) use ( &$i, $args ): string {
				$value = $args[ $i++ ] ?? null;
				if ( '%i' === $m[0] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	public function get_var( string $sql ): ?string {
		$this->queries[] = $sql;
		if ( 1 === preg_match( "/^SHOW TABLES LIKE '(.*)'$/s", $sql, $m ) ) {
			$name = stripslashes( $m[1] );
			$name = str_replace( array( '\\_', '\\%' ), array( '_', '%' ), $name );
			return $this->table_exists( $name ) ? $name : null;
		}
		throw new RuntimeException( 'unexpected get_var: ' . $sql );
	}

	/** @return list<string> */
	public function get_col( string $sql ): array {
		$this->queries[] = $sql;
		if ( 1 === preg_match( "/^SELECT action_id FROM `([^`]+)` WHERE hook IN \\('([^']*)', '([^']*)'\\)( AND status = 'pending')?$/", $sql, $m ) ) {
			$out = array();
			foreach ( $this->rows( $m[1] ) as $row ) {
				if ( in_array( $row['hook'], array( $m[2], $m[3] ), true ) && ( empty( $m[4] ) || 'pending' === $row['status'] ) ) {
					$out[] = (string) $row['action_id'];
				}
			}
			return $out;
		}
		throw new RuntimeException( 'unexpected get_col: ' . $sql );
	}

	public function query( string $sql ): int {
		$this->queries[] = $sql;
		$site            = &Cawp_Fake_World::site();
		if ( 1 === preg_match( "/^DELETE FROM (\\S+) WHERE option_name LIKE '(.*)'$/s", $sql, $m ) && $m[1] === $this->options ) {
			$re = self::like( stripslashes( $m[2] ) );
			$n  = 0;
			foreach ( array_keys( $site['options'] ) as $name ) {
				if ( 1 === preg_match( $re, (string) $name ) ) {
					unset( $site['options'][ $name ] );
					++$n;
				}
			}
			return $n;
		}
		if ( 1 === preg_match( '/^DELETE FROM `([^`]+)` WHERE action_id IN \\(([0-9,]+)\\)$/', $sql, $m ) ) {
			$ids = array_map( 'intval', explode( ',', $m[2] ) );
			return $this->delete_where( $m[1], static fn( array $row ): bool => in_array( (int) $row['action_id'], $ids, true ) );
		}
		if ( 1 === preg_match( "/^DELETE FROM `([^`]+)` WHERE (slug|meta_key) = '([^']*)'$/", $sql, $m ) ) {
			return $this->delete_where( $m[1], static fn( array $row ): bool => ( $row[ $m[2] ] ?? null ) === $m[3] );
		}
		if ( 1 === preg_match( '/^DROP TABLE IF EXISTS `([^`]+)`$/', $sql, $m ) ) {
			$table = $this->unprefixed( $m[1] );
			unset( $site['tables'][ $table ] );
			return 1;
		}
		throw new RuntimeException( 'unexpected query: ' . $sql );
	}

	private function unprefixed( string $table ): string {
		if ( ! str_starts_with( $table, $this->prefix ) ) {
			throw new RuntimeException( "table {$table} is not on the current site ({$this->prefix})" );
		}
		return substr( $table, strlen( $this->prefix ) );
	}

	private function table_exists( string $table ): bool {
		return str_starts_with( $table, $this->prefix ) && array_key_exists( $this->unprefixed( $table ), Cawp_Fake_World::site()['tables'] );
	}

	/** @return list<array<string, mixed>> */
	private function rows( string $table ): array {
		if ( ! $this->table_exists( $table ) ) {
			throw new RuntimeException( "no table {$table}" );
		}
		return Cawp_Fake_World::site()['tables'][ $this->unprefixed( $table ) ];
	}

	private function delete_where( string $table, Closure $match ): int {
		$rows = $this->rows( $table );
		$keep = array_values( array_filter( $rows, static fn( array $row ): bool => ! $match( $row ) ) );
		$site = &Cawp_Fake_World::site();
		$site['tables'][ $this->unprefixed( $table ) ] = $keep;
		return count( $rows ) - count( $keep );
	}

	private static function like( string $pattern ): string {
		$re = '';
		for ( $i = 0, $n = strlen( $pattern ); $i < $n; $i++ ) {
			$c = $pattern[ $i ];
			if ( '\\' === $c && $i + 1 < $n ) {
				$re .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $c ) {
				$re .= '.*';
			} elseif ( '_' === $c ) {
				$re .= '.';
			} else {
				$re .= preg_quote( $c, '/' );
			}
		}
		return '/^' . $re . '$/s';
	}
}

foreach ( $cawp_scenario['sites'] as $cawp_id => $cawp_site ) {
	Cawp_Fake_World::$sites[ (int) $cawp_id ] = array(
		'options' => (array) ( $cawp_site['options'] ?? array() ),
		'tables'  => (array) ( $cawp_site['tables'] ?? array() ),
		'cron'    => array_values( (array) ( $cawp_site['cron'] ?? array() ) ),
	);
}
Cawp_Fake_World::$current = (int) ( $cawp_scenario['current'] ?? 1 );
$wpdb                     = new Cawp_Fake_Wpdb();
$wpdb->sync();

function get_option( string $name, mixed $fallback = false ): mixed {
	return array_key_exists( $name, Cawp_Fake_World::site()['options'] ) ? Cawp_Fake_World::site()['options'][ $name ] : $fallback;
}
function delete_option( string $name ): bool {
	Cawp_Fake_World::call( 'delete_option ' . $name );
	$site = &Cawp_Fake_World::site();
	$had  = array_key_exists( $name, $site['options'] );
	unset( $site['options'][ $name ] );
	return $had;
}
function delete_transient( string $name ): bool {
	Cawp_Fake_World::call( 'delete_transient ' . $name );
	$site = &Cawp_Fake_World::site();
	unset( $site['options'][ '_transient_' . $name ], $site['options'][ '_transient_timeout_' . $name ] );
	return true;
}
function delete_post_meta_by_key( string $key ): bool {
	Cawp_Fake_World::call( 'delete_post_meta_by_key ' . $key );
	$site = &Cawp_Fake_World::site();
	if ( isset( $site['tables']['postmeta'] ) ) {
		$site['tables']['postmeta'] = array_values( array_filter( $site['tables']['postmeta'], static fn( array $row ): bool => $row['meta_key'] !== $key ) );
	}
	return true;
}
function wp_clear_scheduled_hook( string $hook ): int {
	Cawp_Fake_World::call( 'wp_clear_scheduled_hook ' . $hook );
	$site         = &Cawp_Fake_World::site();
	$before       = count( $site['cron'] );
	$site['cron'] = array_values( array_filter( $site['cron'], static fn( string $h ): bool => $h !== $hook ) );
	return $before - count( $site['cron'] );
}
function wp_cache_delete( string $key, string $group = '' ): bool {
	Cawp_Fake_World::call( 'wp_cache_delete ' . $group . ' ' . $key );
	return true;
}
function wp_cache_supports( string $feature ): bool {
	return 'flush_group' === $feature;
}
function wp_cache_flush_group( string $group ): bool {
	Cawp_Fake_World::call( 'wp_cache_flush_group ' . $group );
	return true;
}
function wp_get_environment_type(): string {
	return 'production';
}
function is_multisite(): bool {
	return true === ( $GLOBALS['cawp_scenario']['multisite'] ?? false );
}
/** @return list<int> */
function get_sites( array $args = array() ): array {
	if ( 'ids' !== ( $args['fields'] ?? '' ) || 0 !== ( $args['number'] ?? null ) ) {
		throw new RuntimeException( 'get_sites must ask for every id: ' . json_encode( $args ) );
	}
	return array_keys( Cawp_Fake_World::$sites );
}
function switch_to_blog( int $id ): bool {
	Cawp_Fake_World::$stack[] = Cawp_Fake_World::$current;
	Cawp_Fake_World::$current = $id;
	$GLOBALS['wpdb']->sync();
	Cawp_Fake_World::call( 'switch_to_blog' );
	return true;
}
function restore_current_blog(): bool {
	Cawp_Fake_World::call( 'restore_current_blog' );
	Cawp_Fake_World::$current = (int) array_pop( Cawp_Fake_World::$stack );
	$GLOBALS['wpdb']->sync();
	return true;
}
if ( true === ( $cawp_scenario['as_api'] ?? true ) ) {
	// Like Action Scheduler: the current site's pending actions of the hook and group are canceled, not deleted.
	function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
		Cawp_Fake_World::call( "as_unschedule_all_actions {$hook} {$group}" );
		$site = &Cawp_Fake_World::site();
		foreach ( $site['tables']['actionscheduler_actions'] ?? array() as $i => $row ) {
			if ( $row['hook'] === $hook && 'pending' === $row['status'] ) {
				$site['tables']['actionscheduler_actions'][ $i ]['status'] = 'canceled';
			}
		}
	}
}

if ( true === ( $cawp_scenario['define_uninstall'] ?? true ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'cookieless-analytics-for-woocommerce/cookieless-analytics-for-woocommerce.php' );
}

register_shutdown_function(
	static function (): void {
		echo json_encode(
			array(
				'current' => Cawp_Fake_World::$current,
				'stack'   => Cawp_Fake_World::$stack,
				'sites'   => Cawp_Fake_World::$sites,
				'calls'   => Cawp_Fake_World::$calls,
				'queries' => $GLOBALS['wpdb']->queries,
			)
		);
	}
);

require dirname( __DIR__, 3 ) . '/uninstall.php';
