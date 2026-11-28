<?php
/**
 * Outbox in memory with the table's rules.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

use Infinitnet\CookielessAnalyticsWP\Woo\Queue\OutboxStore;
use Infinitnet\CookielessAnalyticsWP\Woo\Queue\Row;

/**
 * Rows are stored as copies, like a database: a caller's Row object never changes the stored row until update().
 * The unique key (order id, operation, reference) is enforced.
 */
final class ArrayOutbox implements OutboxStore {

	/** @var array<int, Row> */
	public array $rows = array();

	private int $next = 1;

	public int $inserts = 0;

	public function insert( Row $row ): bool {
		foreach ( $this->rows as $stored ) {
			if ( $stored->order_id === $row->order_id && $stored->op === $row->op && $stored->ref === $row->ref ) {
				return false;
			}
		}
		$row->id                = $this->next++;
		$this->rows[ $row->id ] = clone $row;
		++$this->inserts;
		return true;
	}

	public function update( Row $row ): void {
		if ( isset( $this->rows[ $row->id ] ) ) {
			$this->rows[ $row->id ] = clone $row;
		}
	}

	public function move( int $id, array $from, string $to, int $now, string $error = '', bool $reset = false ): bool {
		$row = $this->rows[ $id ] ?? null;
		if ( null === $row || ! in_array( $row->state, $from, true ) ) {
			return false;
		}
		$row->state   = $to;
		$row->next_at = $now;
		$row->updated = $now;
		if ( $reset ) {
			$row->attempts   = 0;
			$row->last_error = '';
		} elseif ( '' !== $error ) {
			$row->last_error = $error;
		}
		return true;
	}

	public function for_order( int $order_id ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( $row->order_id === $order_id ) {
				$out[] = clone $row;
			}
		}
		return $out;
	}

	public function due( int $now, int $limit ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( Row::DUE === $row->state && $row->next_at <= $now ) {
				$out[] = clone $row;
			}
		}
		usort( $out, static fn( Row $a, Row $b ): int => array( $a->next_at, $a->id ) <=> array( $b->next_at, $b->id ) );
		return array_slice( $out, 0, $limit );
	}

	public function next_due_at(): ?int {
		$times = array();
		foreach ( $this->rows as $row ) {
			if ( Row::DUE === $row->state ) {
				$times[] = $row->next_at;
			}
		}
		return array() === $times ? null : min( $times );
	}

	public function counts(): array {
		$out = array_fill_keys( Row::STATES, 0 );
		foreach ( $this->rows as $row ) {
			++$out[ $row->state ];
		}
		return $out;
	}

	public function oldest_waiting(): ?int {
		$times = array();
		foreach ( $this->rows as $row ) {
			if ( Row::DUE === $row->state ) {
				$times[] = $row->created;
			}
		}
		return array() === $times ? null : min( $times );
	}

	public function retry_failed( int $now ): int {
		$moved = 0;
		foreach ( $this->rows as $row ) {
			if ( Row::FAILED === $row->state ) {
				$row->state      = Row::DUE;
				$row->attempts   = 0;
				$row->last_error = '';
				$row->next_at    = $now;
				$row->created    = $now;
				$row->updated    = $now;
				++$moved;
			}
		}
		return $moved;
	}

	public function purge( string $state, int $before ): int {
		$done = 0;
		foreach ( $this->rows as $id => $row ) {
			if ( $row->state === $state && $row->updated < $before ) {
				unset( $this->rows[ $id ] );
				++$done;
			}
		}
		return $done;
	}

	public function expire_sids( int $before ): int {
		$done = 0;
		foreach ( $this->rows as $row ) {
			if ( null !== $row->sid && ( null === $row->sid_at || $row->sid_at < $before ) ) {
				$row->sid    = null;
				$row->sid_at = null;
				++$done;
			}
		}
		return $done;
	}

	public function count_skipped( string $reason ): int {
		$n = 0;
		foreach ( $this->rows as $row ) {
			if ( Row::SKIPPED === $row->state && $reason === $row->last_error ) {
				++$n;
			}
		}
		return $n;
	}

	public function oldest_sid_at(): ?int {
		$times = array();
		foreach ( $this->rows as $row ) {
			if ( null !== $row->sid && null !== $row->sid_at ) {
				$times[] = $row->sid_at;
			}
		}
		return array() === $times ? null : min( $times );
	}

	public function skip_held( int $before, int $now ): int {
		$done = 0;
		foreach ( $this->rows as $row ) {
			if ( Row::HELD === $row->state && $row->created < $before ) {
				$row->state      = Row::SKIPPED;
				$row->last_error = 'expired';
				$row->sid        = null;
				$row->sid_at     = null;
				$row->updated    = $now;
				++$done;
			}
		}
		return $done;
	}

	/**
	 * The stored row of an order and operation.
	 */
	public function get( int $order_id, string $op, string $ref = '' ): ?Row {
		foreach ( $this->rows as $row ) {
			if ( $row->order_id === $order_id && $row->op === $op && $row->ref === $ref ) {
				return $row;
			}
		}
		return null;
	}
}
