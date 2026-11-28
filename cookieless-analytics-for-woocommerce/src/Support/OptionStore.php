<?php
/**
 * Storage of the plugin's options.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

/**
 * Raw option storage. WpOptionStore uses the site's options; tests use an array.
 */
interface OptionStore {

	/**
	 * Reads an option.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $fallback Value when the option is absent.
	 * @return mixed
	 */
	public function get( string $name, mixed $fallback = null ): mixed;

	/**
	 * Writes an option.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $value    Value.
	 * @param bool   $autoload Whether WordPress loads it on every request.
	 * @return bool False when the write failed; writing an unchanged value counts as success.
	 */
	public function set( string $name, mixed $value, bool $autoload ): bool;

	/**
	 * Deletes an option.
	 *
	 * @param string $name Option name.
	 */
	public function delete( string $name ): void;
}
