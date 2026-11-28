<?php
/**
 * Orders in memory.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderSnapshot;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\OrderStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Orders\ReportedState;

/**
 * Reported states are kept as their meta arrays, so every read builds a fresh object like the order meta does.
 */
final class ArrayOrderStore implements OrderStore {

	/** @var array<int, OrderSnapshot> */
	public array $orders = array();

	/** @var array<int, array<string, mixed>> */
	public array $meta = array();

	public int $saves = 0;

	public function put( OrderSnapshot $order ): void {
		$this->orders[ $order->id ] = $order;
	}

	public function change( int $id, array $changes ): void {
		$this->orders[ $id ] = $this->orders[ $id ]->with( $changes );
	}

	public function remove( int $id ): void {
		unset( $this->orders[ $id ], $this->meta[ $id ] );
	}

	public function snapshot( int $order_id ): ?OrderSnapshot {
		return $this->orders[ $order_id ] ?? null;
	}

	public function reported( int $order_id ): ReportedState {
		return ReportedState::from_meta( $this->meta[ $order_id ] ?? null );
	}

	/**
	 * Order ids whose objection was stored.
	 *
	 * @var array<int, true>
	 */
	public array $objected = array();

	/**
	 * Stores an objection on an order, as the order meta does.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	public function save_objected( int $order_id ): bool {
		if ( ! isset( $this->orders[ $order_id ] ) ) {
			return false;
		}
		$this->objected[ $order_id ] = true;
		$this->orders[ $order_id ]   = $this->orders[ $order_id ]->with( array( 'objected' => true ) );
		return true;
	}

	public function save_reported( int $order_id, ReportedState $state ): bool {
		if ( ! isset( $this->orders[ $order_id ] ) ) {
			return false;
		}
		$this->meta[ $order_id ] = $state->to_meta();
		++$this->saves;
		return true;
	}
}
