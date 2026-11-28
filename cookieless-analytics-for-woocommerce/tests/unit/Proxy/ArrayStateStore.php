<?php
/**
 * State store in an array, with the lifetimes it was given.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Proxy;

use Infinitnet\CookielessAnalyticsWP\Proxy\StateStore;

final class ArrayStateStore implements StateStore {

	/** @var array<string, mixed> */
	public array $values = array();

	/** @var array<string, int> */
	public array $ttl = array();

	public int $writes = 0;

	/** @var array<string, float> Expiry times, kept only with a clock. */
	public array $expires = array();

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $clock Current time; with it, values expire after their lifetime like transients.
	 */
	public function __construct( private ?\Closure $clock = null ) {
	}

	public function get( string $key ): mixed {
		if ( null !== $this->clock && isset( $this->expires[ $key ] ) && ( $this->clock )() >= $this->expires[ $key ] ) {
			$this->delete( $key );
		}
		return $this->values[ $key ] ?? null;
	}

	public function set( string $key, mixed $value, int $ttl ): void {
		$this->values[ $key ] = $value;
		$this->ttl[ $key ]    = $ttl;
		if ( null !== $this->clock ) {
			$this->expires[ $key ] = ( $this->clock )() + $ttl;
		}
		++$this->writes;
	}

	public function delete( string $key ): void {
		unset( $this->values[ $key ], $this->ttl[ $key ], $this->expires[ $key ] );
	}
}
