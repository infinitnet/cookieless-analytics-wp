<?php
/**
 * Option storage in the site's options table.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Per site options through the WordPress options API.
 */
final class WpOptionStore implements OptionStore {

	/**
	 * Reads an option.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $fallback Value when the option is absent.
	 * @return mixed
	 */
	public function get( string $name, mixed $fallback = null ): mixed {
		return get_option( $name, $fallback );
	}

	/**
	 * Writes an option.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $value    Value.
	 * @param bool   $autoload Whether WordPress loads it on every request.
	 * @return bool
	 */
	public function set( string $name, mixed $value, bool $autoload ): bool {
		if ( get_option( $name, null ) === $value ) {
			return true;
		}
		return update_option( $name, $value, $autoload );
	}

	/**
	 * Deletes an option.
	 *
	 * @param string $name Option name.
	 */
	public function delete( string $name ): void {
		delete_option( $name );
	}
}
