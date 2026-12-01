<?php
/**
 * Classic test theme setup.
 *
 * @package CookielessAnalyticsWP
 */

add_action(
	'after_setup_theme',
	static function (): void {
		add_theme_support( 'title-tag' );
	}
);
