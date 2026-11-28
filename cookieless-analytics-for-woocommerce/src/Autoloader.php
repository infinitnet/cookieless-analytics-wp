<?php
/**
 * PSR-4 autoloader for the plugin namespace. No Composer at runtime.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP;

/**
 * Maps `<prefix>\Sub\Name` to `<base>/Sub/Name.php`.
 */
final class Autoloader {

	/**
	 * Namespace prefix with a trailing backslash.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Base directory with a trailing slash.
	 *
	 * @var string
	 */
	private string $base;

	/**
	 * Constructor.
	 *
	 * @param string $prefix Namespace prefix, with or without a trailing backslash.
	 * @param string $base   Directory that holds the classes of the prefix.
	 */
	public function __construct( string $prefix, string $base ) {
		$this->prefix = trim( $prefix, '\\' ) . '\\';
		$this->base   = rtrim( $base, '/\\' ) . '/';
	}

	/**
	 * Registers an autoloader for one prefix.
	 *
	 * @param string $prefix Namespace prefix.
	 * @param string $base   Base directory.
	 * @return self The registered instance.
	 */
	public static function register( string $prefix, string $base ): self {
		$loader = new self( $prefix, $base );
		spl_autoload_register( array( $loader, 'load' ) );
		return $loader;
	}

	/**
	 * Returns the file a class maps to, or an empty string when it is outside the prefix or not a valid name.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return string Absolute path.
	 */
	public function path_for( string $class_name ): string {
		$class_name = ltrim( $class_name, '\\' );
		if ( ! str_starts_with( $class_name, $this->prefix ) ) {
			return '';
		}
		$relative = substr( $class_name, strlen( $this->prefix ) );
		if ( '' === $relative || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $relative ) ) {
			return '';
		}
		return $this->base . str_replace( '\\', '/', $relative ) . '.php';
	}

	/**
	 * Autoload callback.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public function load( string $class_name ): void {
		$file = $this->path_for( $class_name );
		if ( '' !== $file && is_file( $file ) ) {
			require_once $file;
		}
	}
}
