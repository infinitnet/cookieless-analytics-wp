<?php
/**
 * Plugin Name: CAWP test optimizer and page cache
 * Description: Test only. Simulates what page optimizers and a full page cache do to a page, for tests-e2e/optimizer.e2e.mjs and tests-e2e/store-cache.e2e.mjs. Inert unless a request carries one of its cookies. Never part of the plugin ZIP.
 *
 * - Cookie `cawp_test_probe=1`: the plugin's footer queue gets one event `cache_probe` (through Plugin::page_queue()),
 *   so a page without WooCommerce has a footer block to check.
 * - Cookie `cawp_test_optimizer=<mode>[,<mode>...]` rewrites the finished HTML like an optimizer:
 *   `defer-all` (every external script gets `defer`, `data-wp-strategy` removed), `async` (`defer` becomes `async`),
 *   `footer` (every script of the head moves to the end of the body), `query` (`ver=9.9` appended to every script
 *   URL), `strip-data` (every `data-*` attribute of every script tag removed), `delay` (every classic script
 *   without `data-no-optimize="1"` waits for the first interaction, as delay features with an exclusion list do),
 *   `delay-all` (the same, ignoring the exclusion attributes).
 * - Cookie `cawp_test_page_cache=1`: a naive full page cache. A GET without a login cookie is served from the cache
 *   before any plugin loads (header `X-Cawp-Test-Cache: HIT`); otherwise the page is stored after it was rendered
 *   (`MISS`) unless it defined `DONOTCACHEPAGE` or sent `Cache-Control` with `no-cache`, `no-store` or `private`.
 *   It ignores WooCommerce's cart cookies on purpose, so a cart holder can be served a cached page.
 *   `?cawp_test_page_cache=flush` with the run's test token empties it.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

// phpcs:disable WordPress.Security.NonceVerification, WordPress.WP.AlternativeFunctions, WordPress.Security.ValidatedSanitizedInput -- test switches on a local test site.

/**
 * Directory of the simulated page cache.
 *
 * @return string
 */
function cawp_test_cache_dir(): string {
	return WP_CONTENT_DIR . '/cawp-test-page-cache';
}

/**
 * Cache file of the current request: path, query and theme cookie.
 *
 * @return string
 */
function cawp_test_cache_file(): string {
	$key = ( $_SERVER['REQUEST_URI'] ?? '/' ) . '|' . ( $_COOKIE['cawp_test_theme'] ?? '' );
	return cawp_test_cache_dir() . '/' . md5( (string) $key ) . '.html';
}

if ( isset( $_GET['cawp_test_page_cache'] ) && 'flush' === $_GET['cawp_test_page_cache'] ) {
	add_action(
		'wp_loaded',
		static function (): void {
			if ( ! function_exists( 'cawp_test_authorized' ) || ! cawp_test_authorized() ) {
				return;
			}
			$n = 0;
			foreach ( (array) glob( cawp_test_cache_dir() . '/*.html' ) as $file ) {
				$n += unlink( (string) $file ) ? 1 : 0;
			}
			header( 'Content-Type: application/json' );
			echo wp_json_encode( array( 'flushed' => $n ) );
			exit;
		},
		1
	);
}

$cawp_test_cache_on = isset( $_COOKIE['cawp_test_page_cache'] ) && '1' === $_COOKIE['cawp_test_page_cache']
	&& 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' )
	&& ! isset( $_GET['cawp_test'] ) && ! isset( $_GET['wc-ajax'] )
	&& array() === array_filter( array_keys( $_COOKIE ), static fn( $name ): bool => str_starts_with( (string) $name, 'wordpress_logged_in_' ) );

if ( $cawp_test_cache_on ) {
	$cawp_test_file = cawp_test_cache_file();
	if ( is_readable( $cawp_test_file ) ) {
		// Served like advanced-cache.php serves a page: before WooCommerce and the plugin run.
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Cawp-Test-Cache: HIT' );
		readfile( $cawp_test_file );
		exit;
	}
	header( 'X-Cawp-Test-Cache: MISS' );
	ob_start(
		static function ( string $html ) use ( $cawp_test_file ): string {
			$private = defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE;
			foreach ( headers_list() as $line ) {
				if ( 1 === preg_match( '/^cache-control:.*\b(no-cache|no-store|private)\b/i', $line ) ) {
					$private = true;
				}
			}
			if ( ! $private && 200 === http_response_code() && false !== stripos( $html, '</html>' ) ) {
				if ( ! is_dir( cawp_test_cache_dir() ) ) {
					mkdir( cawp_test_cache_dir(), 0777, true );
				}
				file_put_contents( $cawp_test_file, $html );
			}
			return $html;
		}
	);
}

if ( isset( $_COOKIE['cawp_test_probe'] ) && '1' === $_COOKIE['cawp_test_probe'] ) {
	// A classic script of another plugin, without exclusion attributes: the delay modes hold it back.
	add_action(
		'wp_enqueue_scripts',
		static function (): void {
			wp_register_script( 'cawp-test-other', false, array(), '1', array( 'in_footer' => true ) );
			wp_enqueue_script( 'cawp-test-other' );
			wp_add_inline_script( 'cawp-test-other', 'window.cawpTestOther=1;' );
		}
	);
	add_action(
		'wp',
		static function (): void {
			if ( ! is_admin() && class_exists( 'Infinitnet\\CookielessAnalyticsWP\\Plugin' ) ) {
				\Infinitnet\CookielessAnalyticsWP\Plugin::instance()->page_queue()->push( 'cache_probe', array( 'k' => 'probe' ) );
			}
		}
	);
}

/**
 * Optimizer modes of this request.
 *
 * @return list<string>
 */
function cawp_test_optimizer_modes(): array {
	$raw = isset( $_COOKIE['cawp_test_optimizer'] ) ? (string) $_COOKIE['cawp_test_optimizer'] : '';
	return array_values( array_intersect( explode( ',', $raw ), array( 'defer-all', 'async', 'footer', 'query', 'strip-data', 'delay', 'delay-all' ) ) );
}

/**
 * Whether a script tag holds classic JavaScript (no module, import map, JSON or speculation rules).
 *
 * @param string $open Opening tag.
 * @return bool
 */
function cawp_test_classic_script( string $open ): bool {
	if ( 1 !== preg_match( '/\stype\s*=\s*["\']?([^"\'\s>]+)/i', $open, $m ) ) {
		return true;
	}
	return in_array( strtolower( $m[1] ), array( 'text/javascript', 'application/javascript' ), true );
}

/**
 * Rewrites the finished HTML for the given modes.
 *
 * @param string       $html  Page.
 * @param list<string> $modes Modes.
 * @return string
 */
function cawp_test_optimize( string $html, array $modes ): string {
	$re = '#<script\b([^>]*)>(.*?)</script>#is';
	if ( in_array( 'footer', $modes, true ) && false !== ( $end = stripos( $html, '</head>' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found
		$head  = substr( $html, 0, $end );
		$moved = array();
		$head  = (string) preg_replace_callback(
			$re,
			static function ( array $m ) use ( &$moved ): string {
				if ( ! cawp_test_classic_script( $m[0] ) ) {
					return $m[0];
				}
				$moved[] = $m[0];
				return '';
			},
			$head
		);
		$html  = $head . substr( $html, $end );
		$html  = (string) preg_replace( '#</body>#i', implode( "\n", $moved ) . "\n</body>", $html, 1 );
	}
	$delay = in_array( 'delay-all', $modes, true ) ? 'all' : ( in_array( 'delay', $modes, true ) ? 'respect' : '' );
	$html  = (string) preg_replace_callback(
		$re,
		static function ( array $m ) use ( $modes, $delay ): string {
			$attrs = $m[1];
			$body  = $m[2];
			if ( ! cawp_test_classic_script( '<script' . $attrs . '>' ) ) {
				return $m[0];
			}
			$external = 1 === preg_match( '/\ssrc\s*=/i', $attrs );
			if ( $external && in_array( 'query', $modes, true ) ) {
				$attrs = (string) preg_replace_callback(
					'/\ssrc\s*=\s*(["\'])(.*?)\1/i',
					static fn( array $s ): string => ' src=' . $s[1] . $s[2] . ( str_contains( $s[2], '?' ) ? '&#038;' : '?' ) . 'ver=9.9' . $s[1],
					$attrs
				);
			}
			if ( $external && in_array( 'defer-all', $modes, true ) ) {
				$attrs = (string) preg_replace( '/\sdata-wp-strategy\s*=\s*(["\']).*?\1/i', '', $attrs );
				$attrs = 1 === preg_match( '/\sdefer\b/i', $attrs ) ? $attrs : $attrs . ' defer';
			}
			if ( $external && in_array( 'async', $modes, true ) ) {
				$attrs = (string) preg_replace( '/\sdefer(\s*=\s*(["\'])[^"\']*\2)?/i', ' async', $attrs );
			}
			if ( in_array( 'strip-data', $modes, true ) ) {
				$attrs = (string) preg_replace( '/\sdata-[a-z0-9_-]+(\s*=\s*(["\']).*?\2)?/i', '', $attrs );
			}
			$excluded = 1 === preg_match( '/\sdata-no-optimize\s*=\s*["\']?1/i', $attrs );
			if ( '' !== $delay && ( 'all' === $delay || ! $excluded ) ) {
				$attrs = (string) preg_replace( '/\stype\s*=\s*(["\']).*?\1/i', '', $attrs );
				$attrs = (string) preg_replace( '/\ssrc\s*=/i', ' data-cawp-delayed-src=', $attrs );
				return '<script type="cawp/delayed"' . $attrs . '>' . $body . '</script>';
			}
			return '<script' . $attrs . '>' . $body . '</script>';
		},
		$html
	);
	if ( '' !== $delay ) {
		// The loader of a delay feature: on the first interaction, every delayed script runs in document order.
		$loader = '<script>(function(){var done=false;function run(){if(done)return;done=true;var list=[].slice.call(document.querySelectorAll(\'script[type="cawp/delayed"]\'));'
			. 'function next(){var old=list.shift();if(!old)return;var s=document.createElement("script");for(var i=0;i<old.attributes.length;i++){var a=old.attributes[i];'
			. 'if(a.name==="type")continue;if(a.name==="data-cawp-delayed-src"){s.setAttribute("src",a.value);continue}s.setAttribute(a.name,a.value)}'
			. 'if(s.src){s.async=false;s.onload=s.onerror=next;old.parentNode.replaceChild(s,old)}else{s.text=old.text;old.parentNode.replaceChild(s,old);next()}}next();window.cawpTestDelayedRan=true}'
			. '["pointerdown","keydown","mousemove","touchstart","scroll"].forEach(function(e){window.addEventListener(e,run,{once:true,passive:true})})})();</script>';
		$html   = (string) preg_replace( '#</body>#i', $loader . "\n</body>", $html, 1 );
	}
	return $html;
}

if ( array() !== cawp_test_optimizer_modes() ) {
	add_action(
		'template_redirect',
		static function (): void {
			$modes = cawp_test_optimizer_modes();
			ob_start( static fn( string $html ): string => cawp_test_optimize( $html, $modes ) );
		},
		PHP_INT_MAX
	);
}
