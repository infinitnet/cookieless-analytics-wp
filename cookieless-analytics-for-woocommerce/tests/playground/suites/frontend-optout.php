<?php
/**
 * Suite: opt-out shortcode and block render (plan 4.3). Written against the plan; pending until lane A merges
 * the shortcode and the block.
 *
 * @package CookielessAnalyticsWP
 * @var Cawp_Test_Checks $t
 */

declare( strict_types=1 );

use Infinitnet\CookielessAnalyticsWP\Engine\Names;

$cawp_features = cawp_test_features();
$cawp_words    = Names::FORBIDDEN_PUBLIC_WORDS;

/**
 * Attribute names and class values of a rendered control, the parts a content blocker reads.
 *
 * @param string $html Rendered markup.
 * @return string
 */
$cawp_public_parts = static function ( string $html ): string {
	preg_match_all( '/\s([a-zA-Z0-9_:-]+)(?==)/', $html, $names );
	preg_match_all( '/class="([^"]*)"/', $html, $classes );
	return strtolower( implode( ' ', array_merge( $names[1], $classes[1] ) ) );
};
$cawp_neutral      = static function ( string $parts ) use ( $cawp_words ): array {
	return array_values( array_filter( $cawp_words, static fn( string $w ): bool => str_contains( $parts, $w ) ) );
};

if ( ! $cawp_features['shortcode'] ) {
	foreach ( array( 'shortcode default output', 'shortcode custom labels and class', 'shortcode escapes labels', 'shortcode uses the label settings', 'shortcode follows a custom namespace', 'shortcode public names avoid blocked words', 'admin note when the tag is not printed', 'no admin note for visitors' ) as $cawp_name ) {
		$t->pending( $cawp_name, CAWP_TEST_PENDING_LANEA . ' (shortcode ' . CAWP_TEST_SHORTCODE . ' not registered)' );
	}
} else {
	cawp_test_mock_config( array( 'namespace' => '__ec' ) );
	cawp_test_configure( array() );
	wp_set_current_user( 0 );

	$cawp_html = do_shortcode( '[' . CAWP_TEST_SHORTCODE . ']' );
	$t->contains( 'shortcode default output: a button', $cawp_html, '<button type="button"' );
	$t->contains( 'shortcode default output: element button class', $cawp_html, 'wp-element-button' );
	$t->ok( 'shortcode default output: optout attribute', 1 === preg_match( '/\sdata-ec-optout(\s|=|>)/', $cawp_html ), $cawp_html );
	$t->contains( 'shortcode default output: label off', $cawp_html, 'data-ec-optout-off="Stop counting my visits"' );
	$t->contains( 'shortcode default output: label on', $cawp_html, 'data-ec-optout-on="Count my visits again"' );
	$t->contains( 'shortcode default output: visible label', $cawp_html, '>Stop counting my visits<' );
	$t->same( 'shortcode public names avoid blocked words', array(), $cawp_neutral( $cawp_public_parts( $cawp_html ) ) );
	$t->ok( 'shortcode prints no script or style tag', 0 === preg_match( '/<(script|style|link)\b/i', $cawp_html ), $cawp_html );

	$cawp_html = do_shortcode( '[' . CAWP_TEST_SHORTCODE . ' label="Pause counting" label_out="Resume counting" class="cawp-test-extra"]' );
	$t->contains( 'shortcode custom labels and class: off', $cawp_html, 'data-ec-optout-off="Pause counting"' );
	$t->contains( 'shortcode custom labels and class: on', $cawp_html, 'data-ec-optout-on="Resume counting"' );
	$t->ok( 'shortcode custom labels and class: class', 1 === preg_match( '/class="[^"]*\bcawp-test-extra\b[^"]*"/', $cawp_html ), $cawp_html );

	$cawp_html = do_shortcode( '[' . CAWP_TEST_SHORTCODE . ' label="<b>x</b> &amp; &quot;q&quot;" class="a&quot; onclick=&quot;x"]' );
	$t->not_contains( 'shortcode escapes labels: no raw tag', $cawp_html, '<b>x</b>' );
	$t->not_contains( 'shortcode escapes labels: no injected attribute', $cawp_html, 'onclick="x"' );

	cawp_test_configure(
		array(
			'settings' => array(
				'optout_label_off' => 'Do not count me',
				'optout_label_on'  => 'Count me again',
			),
		)
	);
	$cawp_html = do_shortcode( '[' . CAWP_TEST_SHORTCODE . ']' );
	$t->contains( 'shortcode uses the label settings: off', $cawp_html, 'data-ec-optout-off="Do not count me"' );
	$t->contains( 'shortcode uses the label settings: on', $cawp_html, 'data-ec-optout-on="Count me again"' );

	cawp_test_mock_config( array( 'namespace' => '__xy' ) );
	cawp_test_configure( array() );
	$cawp_html = do_shortcode( '[' . CAWP_TEST_SHORTCODE . ']' );
	$t->ok( 'shortcode follows a custom namespace', 1 === preg_match( '/\sdata-xy-optout(\s|=|>)/', $cawp_html ) && str_contains( $cawp_html, 'data-xy-optout-off=' ), $cawp_html );
	cawp_test_mock_config( array( 'namespace' => '__ec' ) );
	cawp_test_configure( array() );

	// Admin note: an administrator is an excluded role by default, so the tag is not printed for them.
	$cawp_admin = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) ( $cawp_admin[0] ?? 1 ) );
	$cawp_for_admin = do_shortcode( '[' . CAWP_TEST_SHORTCODE . ']' );
	wp_set_current_user( 0 );
	$cawp_for_visitor = do_shortcode( '[' . CAWP_TEST_SHORTCODE . ']' );
	$t->ok( 'admin note when the tag is not printed', strlen( trim( wp_strip_all_tags( $cawp_for_admin ) ) ) > strlen( trim( wp_strip_all_tags( $cawp_for_visitor ) ) ), array( $cawp_for_admin, $cawp_for_visitor ) );
	$t->same( 'no admin note for visitors: only the label text', 'Stop counting my visits', trim( wp_strip_all_tags( $cawp_for_visitor ) ) );
}

if ( '' === $cawp_features['block_name'] || ! $cawp_features['block_registered'] ) {
	foreach ( array( 'block registered from block.json', 'block name avoids blocked words', 'block renders the same control', 'block public names avoid blocked words' ) as $cawp_name ) {
		$t->pending( $cawp_name, CAWP_TEST_PENDING_LANEA . ' (' . CAWP_TEST_BLOCK_JSON . ' missing or block not registered)' );
	}
} else {
	$cawp_block = $cawp_features['block_name'];
	$t->ok( 'block registered from block.json', true );
	$t->same( 'block name avoids blocked words', array(), $cawp_neutral( strtolower( $cawp_block ) ) );
	$cawp_type = WP_Block_Type_Registry::get_instance()->get_registered( $cawp_block );
	$t->same( 'block API version 3', 3, (int) ( $cawp_type->api_version ?? 0 ) );
	$t->ok( 'block is server rendered', is_callable( $cawp_type->render_callback ?? null ) );
	cawp_test_configure( array() );
	wp_set_current_user( 0 );
	$cawp_html = do_blocks( '<!-- wp:' . $cawp_block . ' /-->' );
	$t->ok( 'block renders the same control', str_contains( $cawp_html, '<button type="button"' ) && 1 === preg_match( '/\sdata-ec-optout(\s|=|>)/', $cawp_html ) && str_contains( $cawp_html, 'data-ec-optout-on="Count my visits again"' ), $cawp_html );
	$t->same( 'block public names avoid blocked words', array(), $cawp_neutral( $cawp_public_parts( $cawp_html ) ) );
	$t->ok( 'block assets are not loaded from the plugin directory on the front end', array() === array_filter( array( $cawp_type->style_handles ?? array(), $cawp_type->view_script_handles ?? array() ), static fn( $h ): bool => ! empty( $h ) ), array( $cawp_type->style_handles ?? null, $cawp_type->view_script_handles ?? null ) );
}

cawp_test_reset_options();
