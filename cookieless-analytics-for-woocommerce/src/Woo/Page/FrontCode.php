<?php
/**
 * The inline store code of the footer block.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

use Infinitnet\CookielessAnalyticsWP\Engine\Names;
use Infinitnet\CookielessAnalyticsWP\Frontend\FooterQueue;

/**
 * Reads `assets/front/shop.js` and puts its configuration in place of the marker `/*cfg*\/{}`. The plugin
 * directory name holds a word content blockers match, so the code is printed inline in the footer block (plan 4.1)
 * and never requested as a file. Comment lines and indentation are dropped to keep the block small.
 *
 * The configuration holds no visitor data, only values that are the same for every visitor of the page: the
 * namespace, the opt-out storage key, the sync URL, whether the page syncs after load (cart and checkout pages)
 * and whether cart changes are watched. So the block is safe in cached pages.
 */
final class FrontCode {

	/** Marker in shop.js that the configuration replaces. */
	public const MARKER = '/*cfg*/{}';

	/** Id of the code in the footer block. */
	public const ID = 'shop';

	/**
	 * Path of shop.js.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Source read once.
	 *
	 * @var string|null
	 */
	private ?string $source = null;

	/**
	 * Constructor.
	 *
	 * @param string $file Path of shop.js.
	 */
	public function __construct( string $file ) {
		$this->file = $file;
	}

	/**
	 * The code for a page.
	 *
	 * @param Names  $names Public names of the engine install.
	 * @param string $url   Sync URL.
	 * @param bool   $load  Whether the page syncs after load.
	 * @param bool   $watch Whether cart changes are watched.
	 * @return string Empty when the file is missing or has no single marker.
	 */
	public function code( Names $names, string $url, bool $load, bool $watch ): string {
		$source = $this->source();
		if ( '' === $source || '' === $url ) {
			return '';
		}
		$config = FooterQueue::json(
			array(
				'n' => $names->namespace,
				'k' => $names->attr_optout,
				'u' => $url,
				'l' => $load ? 1 : 0,
				'e' => $watch ? 1 : 0,
			)
		);
		return str_replace( self::MARKER, $config, $source );
	}

	/**
	 * The compacted source; empty when it cannot be used.
	 *
	 * @return string
	 */
	private function source(): string {
		if ( null === $this->source ) {
			$raw          = is_readable( $this->file ) ? (string) file_get_contents( $this->file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file of the plugin.
			$this->source = 1 === substr_count( $raw, self::MARKER ) ? self::compact( $raw ) : '';
		}
		return $this->source;
	}

	/**
	 * Drops lines that hold only a `//` comment, the indentation and empty lines. Code lines are kept as they are,
	 * so strings and regular expressions are never touched.
	 *
	 * @param string $js Source.
	 * @return string
	 */
	public static function compact( string $js ): string {
		$out   = array();
		$lines = preg_split( '/\R/', $js );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$line = trim( $line );
			if ( '' === $line || str_starts_with( $line, '//' ) ) {
				continue;
			}
			$out[] = $line;
		}
		return implode( "\n", $out );
	}
}
