<?php
/**
 * Storage of the outbox.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

/**
 * Rows of the outbox. `Outbox` stores them in the site's `{prefix}cawp_outbox` table; unit tests use a fake in
 * memory with the same rules: (order id, operation, reference) is unique, and an insert that meets an existing
 * row writes nothing.
 */
interface OutboxStore {

	/**
	 * Inserts a row unless a row with the same order, operation and reference exists.
	 *
	 * @param Row $row New row; its id is set on success.
	 * @return bool True when the row was inserted.
	 */
	public function insert( Row $row ): bool;

	/**
	 * Writes every column of an existing row.
	 *
	 * @param Row $row Row with an id.
	 */
	public function update( Row $row ): void;

	/**
	 * Moves an existing row from one of the given states to a new state in one statement, so two requests cannot
	 * both move it.
	 *
	 * @param int      $id    Row id.
	 * @param string[] $from  States the row must be in.
	 * @param string   $to    New state.
	 * @param int      $now   Current time: the new `updated` and `next_at`.
	 * @param string   $error Error code to record; empty keeps the current one.
	 * @param bool     $reset Whether attempts and the last error are reset (a reopened row).
	 * @return bool True when the row moved.
	 */
	public function move( int $id, array $from, string $to, int $now, string $error = '', bool $reset = false ): bool;

	/**
	 * Every row of an order.
	 *
	 * @param int $order_id Order id.
	 * @return list<Row>
	 */
	public function for_order( int $order_id ): array;

	/**
	 * Due rows whose next send time has come, oldest first.
	 *
	 * @param int $now   Current time.
	 * @param int $limit Most rows.
	 * @return list<Row>
	 */
	public function due( int $now, int $limit ): array;

	/**
	 * Earliest next send time of a due row.
	 *
	 * @return int|null Null when no row is due.
	 */
	public function next_due_at(): ?int;

	/**
	 * Rows per state.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array;

	/**
	 * Creation time of the oldest due row. Held rows are left out: a sale held for an order that is not paid yet is
	 * no delay of the queue.
	 *
	 * @return int|null
	 */
	public function oldest_waiting(): ?int;

	/**
	 * Puts failed rows back in the queue: due now, attempts and error reset, created now (the 7 day limit starts
	 * again).
	 *
	 * @param int $now Current time.
	 * @return int Rows moved.
	 */
	public function retry_failed( int $now ): int;

	/**
	 * Deletes rows of a state last changed before a time.
	 *
	 * @param string $state  State.
	 * @param int    $before Time.
	 * @return int Rows deleted.
	 */
	public function purge( string $state, int $before ): int;

	/**
	 * Removes session ids reported before a time.
	 *
	 * @param int $before Time.
	 * @return int Rows changed.
	 */
	public function expire_sids( int $before ): int;

	/**
	 * Report time of the oldest session id still held by a row.
	 *
	 * @return int|null Null when no row holds a session id.
	 */
	public function oldest_sid_at(): ?int;

	/**
	 * Skipped rows with a reason.
	 *
	 * @param string $reason Skip reason (`last_error`).
	 * @return int
	 */
	public function count_skipped( string $reason ): int;

	/**
	 * Marks held rows created before a time as skipped.
	 *
	 * @param int $before Time.
	 * @param int $now    Current time.
	 * @return int Rows changed.
	 */
	public function skip_held( int $before, int $now ): int;
}
