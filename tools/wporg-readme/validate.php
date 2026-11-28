<?php
/**
 * Runs the wordpress.org readme validator (WordPressdotorg\Plugin_Directory\Readme\Validator and Parser, plus the
 * Trademarks and Markdown classes, from the wordpress.org meta repository at a pinned commit) against
 * /cawp-readme/readme.txt inside Playground, where the WordPress functions they call exist. Writes
 * /cawp-out/readme-check.json with the parsed fields and the validator's errors, warnings and notes.
 *
 * Contributors are looked up with get_user_by() on wordpress.org; here every name listed in `contributors.txt` (names
 * checked on profiles.wordpress.org by tools/wporg-readme-check.mjs) is created as a local user first, so a name
 * that has no profile is still reported. Required from a blueprint runPHP step after wp-load.php. Not shipped.
 *
 * @package CookielessAnalyticsWP
 */

// phpcs:disable

namespace WordPressdotorg\Plugin_Directory\Tools {
	class Filesystem {}
}

namespace WordPressdotorg\Plugin_Directory {
	class Tools {
		public static function get_plugin_committers( $post ) {
			return array();
		}
	}
}

namespace {
	use WordPressdotorg\Plugin_Directory\Readme\Parser;
	use WordPressdotorg\Plugin_Directory\Readme\Validator;

	register_shutdown_function(
		static function () {
			$e = error_get_last();
			if ( $e && in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
				file_put_contents( '/cawp-out/error.txt', $e['message'] . ' at ' . $e['file'] . ':' . $e['line'] );
			}
		}
	);

	require '/cawp-rp/php-markdown-1.9.1/Michelf/MarkdownExtra.inc.php';
	require '/cawp-rp/class-markdown.php';
	require '/cawp-rp/class-trademarks.php';
	require '/cawp-rp/class-parser.php';
	require '/cawp-rp/class-validator.php';

	foreach ( array_filter( array_map( 'trim', file( '/cawp-readme/contributors.txt' ) ?: array() ) ) as $login ) {
		if ( ! get_user_by( 'login', $login ) ) {
			wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@example.com' ) );
		}
	}

	$content   = (string) file_get_contents( '/cawp-readme/readme.txt' );
	$validator = Validator::instance();
	$result    = $validator->validate( $content );
	$messages  = array();
	foreach ( array( 'errors', 'warnings', 'notes' ) as $level ) {
		foreach ( $result[ $level ] as $code => $data ) {
			$messages[ $level ][] = array(
				'code'    => $code,
				'message' => wp_strip_all_tags( (string) $validator->translate_code_to_message( $code, $data ) ),
			);
		}
	}
	$parsed = new Parser( 'data:text/plain,' . urlencode( $content ) );
	file_put_contents(
		'/cawp-out/readme-check.json',
		wp_json_encode(
			array(
				'wp'       => get_bloginfo( 'version' ),
				'messages' => $messages,
				'parsed'   => array(
					'name'              => $parsed->name,
					'short_description' => $parsed->short_description,
					'short_length'      => mb_strlen( $parsed->short_description ),
					'tags'              => $parsed->tags,
					'requires'          => $parsed->requires,
					'tested'            => $parsed->tested,
					'requires_php'      => $parsed->requires_php,
					'stable_tag'        => $parsed->stable_tag,
					'license'           => $parsed->license,
					'license_uri'       => $parsed->license_uri,
					'contributors'      => $parsed->contributors,
					'sections'          => array_keys( $parsed->sections ),
					'screenshots'       => $parsed->screenshots,
					'parser_warnings'   => $parsed->warnings,
				),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		)
	);
}
