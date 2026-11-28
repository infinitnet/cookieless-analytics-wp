<?php
/**
 * Runs the official Plugin Check (wordpress.org slug plugin-check) inside Playground against the plugin as it is
 * installed from the release ZIP, with every check of every category, experimental ones included, in the mode for
 * a new submission. Plugin Check's own WP-CLI command cannot run here: Playground's CLI defines STDIN, and the bundled
 * PHP_CodeSniffer then blocks on it. This file drives the same runner class API the command uses and writes the
 * results as JSON to /cawp-out/plugin-check.json.
 *
 * Required from a blueprint `runPHP` step after `wp-load.php`. Not part of the plugin ZIP.
 *
 * @package CookielessAnalyticsWP
 */

// phpcs:disable

use WordPress\Plugin_Check\Checker\Abstract_Check_Runner;
use WordPress\Plugin_Check\Checker\Check_Categories;
use WordPress\Plugin_Check\Checker\Runtime_Check;
use WordPress\Plugin_Check\Checker\Runtime_Environment_Setup;

require_once ABSPATH . 'wp-admin/includes/plugin.php';

const CAWP_PC_SLUG = 'cookieless-analytics-for-woocommerce';

/** Runner with fixed parameters: the plugin, all checks, experimental checks on, mode "new". */
final class CAWP_Plugin_Check_Runner extends Abstract_Check_Runner {
	public static function is_plugin_check() {
		return true;
	}
	protected function get_plugin_param() {
		return CAWP_PC_SLUG;
	}
	protected function get_check_slugs_param() {
		return array();
	}
	protected function get_check_exclude_slugs_param() {
		return array();
	}
	protected function get_include_experimental_param() {
		return true;
	}
	protected function get_categories_param() {
		return array();
	}
	protected function get_slug_param() {
		return CAWP_PC_SLUG;
	}
	protected function get_mode_param() {
		return 'new';
	}
}

$out = array(
	'wp'             => get_bloginfo( 'version' ),
	'php'            => PHP_VERSION,
	'plugin_check'   => get_plugin_data( WP_PLUGIN_DIR . '/plugin-check/plugin.php', false, false )['Version'] ?? '',
	'plugin_version' => get_plugin_data( WP_PLUGIN_DIR . '/' . CAWP_PC_SLUG . '/' . CAWP_PC_SLUG . '.php', false, false )['Version'] ?? '',
	'active'         => is_plugin_active( CAWP_PC_SLUG . '/' . CAWP_PC_SLUG . '.php' ),
	'categories'     => array_values( Check_Categories::get_category_slugs() ),
	'checks'         => array(),
	'errors'         => array(),
	'warnings'       => array(),
);

try {
	$runner = new CAWP_Plugin_Check_Runner();
	$runner->set_experimental_flag( true );
	$runner->set_check_slugs( array() );
	$runner->set_plugin( CAWP_PC_SLUG );
	$runner->set_categories( array() );
	$runner->set_slug( CAWP_PC_SLUG );
	$runner->set_mode( 'new' );
	$checks = $runner->get_checks_to_run();
	foreach ( $checks as $slug => $check ) {
		$out['checks'][ $slug ] = array(
			'categories' => $check->get_categories(),
			'runtime'    => $check instanceof Runtime_Check,
		);
	}
	// What the admin screen does before its first AJAX call: the test tables (own prefix) and the drop-in.
	$setup = new Runtime_Environment_Setup();
	$setup->set_up();
	$out['runtime_ready'] = $setup->is_set_up();
	$cleanup              = $runner->prepare();
	$result               = $runner->run();
	$cleanup();
	$setup->clean_up();
	$flatten = static function ( array $by_file, string $type ): array {
		$rows = array();
		foreach ( $by_file as $file => $lines ) {
			foreach ( $lines as $line => $columns ) {
				foreach ( $columns as $column => $messages ) {
					foreach ( $messages as $m ) {
						$rows[] = array(
							'type'     => $type,
							'file'     => $file,
							'line'     => $line,
							'column'   => $column,
							'code'     => $m['code'] ?? '',
							'message'  => $m['message'] ?? '',
							'severity' => $m['severity'] ?? null,
							'docs'     => $m['docs'] ?? '',
						);
					}
				}
			}
		}
		return $rows;
	};
	$out['errors']   = $flatten( $result->get_errors(), 'ERROR' );
	$out['warnings'] = $flatten( $result->get_warnings(), 'WARNING' );
	$out['counts']   = array(
		'errors'   => $result->get_error_count(),
		'warnings' => $result->get_warning_count(),
	);
} catch ( \Throwable $e ) {
	$out['exception'] = get_class( $e ) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
}

file_put_contents( '/cawp-out/plugin-check.json', wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
