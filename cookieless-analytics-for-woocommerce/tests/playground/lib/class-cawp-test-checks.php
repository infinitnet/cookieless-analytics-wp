<?php
/**
 * Result collector of the Playground PHP suites.
 *
 * Every check ends as `pass`, `fail` or `pending`. Pending means the code under test is not merged yet; it always
 * carries a reason, so nothing is skipped silently. The runner turns each result into one test of its own.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

/**
 * Collects the results of one suite.
 */
final class Cawp_Test_Checks {

	/**
	 * Results in order.
	 *
	 * @var list<array{name: string, status: string, detail: string}>
	 */
	public array $results = array();

	/**
	 * Records a condition.
	 *
	 * @param string $name   Check name.
	 * @param bool   $cond   Whether it holds.
	 * @param mixed  $detail Shown on failure.
	 * @return bool The condition.
	 */
	public function ok( string $name, bool $cond, mixed $detail = '' ): bool {
		$this->results[] = array(
			'name'   => $name,
			'status' => $cond ? 'pass' : 'fail',
			'detail' => $cond ? '' : self::text( $detail ),
		);
		return $cond;
	}

	/**
	 * Strict equality.
	 *
	 * @param string $name     Check name.
	 * @param mixed  $expected Expected value.
	 * @param mixed  $actual   Actual value.
	 * @return bool
	 */
	public function same( string $name, mixed $expected, mixed $actual ): bool {
		return $this->ok( $name, $expected === $actual, 'expected ' . self::text( $expected ) . ', got ' . self::text( $actual ) );
	}

	/**
	 * Substring present.
	 *
	 * @param string $name     Check name.
	 * @param string $haystack Text.
	 * @param string $needle   Expected part.
	 * @return bool
	 */
	public function contains( string $name, string $haystack, string $needle ): bool {
		return $this->ok( $name, str_contains( $haystack, $needle ), 'missing ' . self::text( $needle ) . ' in ' . self::text( substr( $haystack, 0, 600 ) ) );
	}

	/**
	 * Substring absent.
	 *
	 * @param string $name     Check name.
	 * @param string $haystack Text.
	 * @param string $needle   Forbidden part.
	 * @return bool
	 */
	public function not_contains( string $name, string $haystack, string $needle ): bool {
		return $this->ok( $name, ! str_contains( $haystack, $needle ), 'unexpected ' . self::text( $needle ) );
	}

	/**
	 * A check that cannot run yet.
	 *
	 * @param string $name   Check name.
	 * @param string $reason Why, naming the lane or milestone that brings the code.
	 */
	public function pending( string $name, string $reason ): void {
		$this->results[] = array(
			'name'   => $name,
			'status' => 'pending',
			'detail' => $reason,
		);
	}

	/**
	 * Whether any check failed.
	 *
	 * @return bool
	 */
	public function failed(): bool {
		foreach ( $this->results as $r ) {
			if ( 'fail' === $r['status'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Short text form of a value.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( mixed $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		$json = wp_json_encode( $value );
		return false === $json ? gettype( $value ) : $json;
	}
}
