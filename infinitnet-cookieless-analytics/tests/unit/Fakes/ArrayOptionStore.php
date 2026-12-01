<?php
/**
 * Option store in memory.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes;

use Infinitnet\CookielessAnalyticsWP\Support\OptionStore;

final class ArrayOptionStore implements OptionStore {

	/** @var array<string, mixed> */
	public array $values = array();

	/** @var array<string, bool> */
	public array $autoload = array();

	public function get( string $name, mixed $fallback = null ): mixed {
		return array_key_exists( $name, $this->values ) ? $this->values[ $name ] : $fallback;
	}

	public function set( string $name, mixed $value, bool $autoload ): bool {
		$this->values[ $name ]   = $value;
		$this->autoload[ $name ] = $autoload;
		return true;
	}

	public function delete( string $name ): void {
		unset( $this->values[ $name ], $this->autoload[ $name ] );
	}
}
