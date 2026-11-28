<?php
/**
 * In memory SessionStore with a separate storage, like the visitor record.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Page;

use Infinitnet\CookielessAnalyticsWP\Woo\Page\SessionStore;

/**
 * `$data` is this request's copy, `$stored` the saved record. commit() (or save(), the same) merges the keys this
 * request changed into the stored record, as TransientStore does; a test changes `$stored` directly to play a
 * concurrent request.
 */
final class ArraySession implements SessionStore {

	/** @var array<string, mixed> This request's copy. */
	public array $data = array();

	/** @var array<string, mixed> Stored record. */
	public array $stored = array();

	/** @var int Calls of commit() that wrote. */
	public int $commits = 0;

	/** @var int Calls of fresh(). */
	public int $fresh_reads = 0;

	/** @var array<string, true> Keys changed since the last commit. */
	private array $changed = array();

	public function __construct( public bool $exists = true, array $stored = array() ) {
		$this->stored = $stored;
		$this->data   = $stored;
	}

	public function exists(): bool {
		return $this->exists;
	}

	public function get( string $key ): mixed {
		return $this->data[ $key ] ?? null;
	}

	public function set( string $key, mixed $value ): void {
		if ( null === $value ) {
			unset( $this->data[ $key ] );
		} else {
			$this->data[ $key ] = $value;
		}
		$this->changed[ $key ] = true;
	}

	public function fresh( string $key ): mixed {
		++$this->fresh_reads;
		return $this->exists ? ( $this->stored[ $key ] ?? null ) : null;
	}

	public function commit(): void {
		if ( array() === $this->changed || ! $this->exists ) {
			return;
		}
		foreach ( array_keys( $this->changed ) as $key ) {
			if ( array_key_exists( $key, $this->data ) ) {
				$this->stored[ $key ] = $this->data[ $key ];
			} else {
				unset( $this->stored[ $key ] );
			}
		}
		$this->changed = array();
		++$this->commits;
	}

	/**
	 * The end of a request.
	 */
	public function save(): void {
		$this->commit();
	}
}
