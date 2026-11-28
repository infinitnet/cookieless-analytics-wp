<?php
/**
 * Lock store in memory.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes;

use Infinitnet\CookielessAnalyticsWP\Support\LockStore;

final class ArrayLockStore implements LockStore {

	/** @var array<string, string> */
	public array $rows = array();

	public function add( string $name, string $value ): bool {
		if ( isset( $this->rows[ $name ] ) ) {
			return false;
		}
		$this->rows[ $name ] = $value;
		return true;
	}

	public function replace( string $name, string $expected, string $value ): bool {
		if ( ( $this->rows[ $name ] ?? null ) !== $expected ) {
			return false;
		}
		$this->rows[ $name ] = $value;
		return true;
	}

	public function remove( string $name, string $expected ): bool {
		if ( ( $this->rows[ $name ] ?? null ) !== $expected ) {
			return false;
		}
		unset( $this->rows[ $name ] );
		return true;
	}

	public function read( string $name ): ?string {
		return $this->rows[ $name ] ?? null;
	}
}
