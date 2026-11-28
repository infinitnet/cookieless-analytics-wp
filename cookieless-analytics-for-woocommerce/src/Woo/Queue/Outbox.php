<?php
/**
 * The outbox table.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Queue;

/**
 * Rows in `{prefix}cawp_outbox` (one table per site), through `$wpdb`. Every write is one statement: the insert
 * relies on the unique key (order id, operation, reference) and `INSERT IGNORE`, so two requests that fire the
 * same hook store one row; a state change names the states it may start from, so two runners cannot both take
 * a row. Reads bypass every cache: other processes write this table.
 *
 * Direct queries are the point of this class: the table is the plugin's own and no WordPress API covers it.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
 */
final class Outbox implements OutboxStore {

	/**
	 * Database handle with the `wpdb` methods used here.
	 *
	 * @var object
	 */
	private object $db;

	/**
	 * Table name with prefix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Constructor.
	 *
	 * @param object|null $db Database handle; the global `$wpdb` when null.
	 */
	public function __construct( ?object $db = null ) {
		if ( null === $db ) {
			global $wpdb;
			$db = $wpdb;
		}
		$this->db    = $db;
		$this->table = Schema::table( (string) $db->prefix );
	}

	/**
	 * Inserts a row unless it exists.
	 *
	 * @param Row $row Row.
	 * @return bool
	 */
	public function insert( Row $row ): bool {
		$sql  = "INSERT IGNORE INTO {$this->table} (order_id, op, ref, event_ts, sid, sid_at, flags, state, attempts, next_at, last_error, meta, created, updated) VALUES (%d, %s, %s, %d, " . ( null === $row->sid ? 'NULL' : '%s' ) . ', ' . ( null === $row->sid_at ? 'NULL' : '%d' ) . ', %d, %s, %d, %d, %s, %s, %d, %d)';
		$args = array( $row->order_id, $row->op, $row->ref, $row->event_ts );
		if ( null !== $row->sid ) {
			$args[] = $row->sid;
		}
		if ( null !== $row->sid_at ) {
			$args[] = $row->sid_at;
		}
		array_push( $args, $row->flags, $row->state, $row->attempts, $row->next_at, $row->last_error, $row->meta, $row->created, $row->updated );
		$done = $this->db->query( $this->db->prepare( $sql, ...$args ) );
		if ( 1 !== $done ) {
			return false;
		}
		$row->id = (int) $this->db->insert_id;
		return true;
	}

	/**
	 * Writes a row.
	 *
	 * @param Row $row Row.
	 */
	public function update( Row $row ): void {
		$sql  = "UPDATE {$this->table} SET event_ts = %d, sid = " . ( null === $row->sid ? 'NULL' : '%s' ) . ', sid_at = ' . ( null === $row->sid_at ? 'NULL' : '%d' ) . ', flags = %d, state = %s, attempts = %d, next_at = %d, last_error = %s, meta = %s, created = %d, updated = %d WHERE id = %d';
		$args = array( $row->event_ts );
		if ( null !== $row->sid ) {
			$args[] = $row->sid;
		}
		if ( null !== $row->sid_at ) {
			$args[] = $row->sid_at;
		}
		array_push( $args, $row->flags, $row->state, $row->attempts, $row->next_at, $row->last_error, $row->meta, $row->created, $row->updated, $row->id );
		$this->db->query( $this->db->prepare( $sql, ...$args ) );
	}

	/**
	 * Moves a row between states.
	 *
	 * @param int      $id    Row id.
	 * @param string[] $from  Allowed current states.
	 * @param string   $to    New state.
	 * @param int      $now   Current time.
	 * @param string   $error Error code; empty keeps the current one.
	 * @param bool     $reset Whether attempts and error are reset.
	 * @return bool
	 */
	public function move( int $id, array $from, string $to, int $now, string $error = '', bool $reset = false ): bool {
		$from = array_values( array_intersect( $from, Row::STATES ) );
		if ( array() === $from || ! in_array( $to, Row::STATES, true ) ) {
			return false;
		}
		$marks = implode( ', ', array_fill( 0, count( $from ), '%s' ) );
		$set   = 'state = %s, next_at = %d, updated = %d';
		$args  = array( $to, $now, $now );
		if ( $reset ) {
			$set .= ", attempts = 0, last_error = ''";
		} elseif ( '' !== $error ) {
			$set   .= ', last_error = %s';
			$args[] = $error;
		}
		$args[] = $id;
		$done   = $this->db->query( $this->db->prepare( "UPDATE {$this->table} SET {$set} WHERE id = %d AND state IN ({$marks})", ...array_merge( $args, $from ) ) );
		return 1 === $done;
	}

	/**
	 * Rows of an order.
	 *
	 * @param int $order_id Order id.
	 * @return list<Row>
	 */
	public function for_order( int $order_id ): array {
		return $this->rows( $this->db->prepare( "SELECT * FROM {$this->table} WHERE order_id = %d ORDER BY id", $order_id ) );
	}

	/**
	 * Due rows.
	 *
	 * @param int $now   Current time.
	 * @param int $limit Most rows.
	 * @return list<Row>
	 */
	public function due( int $now, int $limit ): array {
		return $this->rows( $this->db->prepare( "SELECT * FROM {$this->table} WHERE state = %s AND next_at <= %d ORDER BY next_at, id LIMIT %d", Row::DUE, $now, max( 1, $limit ) ) );
	}

	/**
	 * Earliest due time.
	 *
	 * @return int|null
	 */
	public function next_due_at(): ?int {
		$value = $this->db->get_var( $this->db->prepare( "SELECT MIN(next_at) FROM {$this->table} WHERE state = %s", Row::DUE ) );
		return null === $value ? null : (int) $value;
	}

	/**
	 * Rows per state.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$out = array_fill_keys( Row::STATES, 0 );
		foreach ( (array) $this->db->get_results( "SELECT state, COUNT(*) AS n FROM {$this->table} GROUP BY state", 'ARRAY_A' ) as $record ) {
			$state = (string) ( $record['state'] ?? '' );
			if ( isset( $out[ $state ] ) ) {
				$out[ $state ] = (int) $record['n'];
			}
		}
		return $out;
	}

	/**
	 * Oldest waiting row.
	 *
	 * @return int|null
	 */
	public function oldest_waiting(): ?int {
		$value = $this->db->get_var( $this->db->prepare( "SELECT MIN(created) FROM {$this->table} WHERE state = %s", Row::DUE ) );
		return null === $value ? null : (int) $value;
	}

	/**
	 * Failed rows back to due.
	 *
	 * @param int $now Current time.
	 * @return int
	 */
	public function retry_failed( int $now ): int {
		return (int) $this->db->query( $this->db->prepare( "UPDATE {$this->table} SET state = %s, attempts = 0, last_error = '', next_at = %d, created = %d, updated = %d WHERE state = %s", Row::DUE, $now, $now, $now, Row::FAILED ) );
	}

	/**
	 * Deletes old rows of a state.
	 *
	 * @param string $state  State.
	 * @param int    $before Time.
	 * @return int
	 */
	public function purge( string $state, int $before ): int {
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM {$this->table} WHERE state = %s AND updated < %d", $state, $before ) );
	}

	/**
	 * Removes old session ids.
	 *
	 * @param int $before Time.
	 * @return int
	 */
	public function expire_sids( int $before ): int {
		return (int) $this->db->query( $this->db->prepare( "UPDATE {$this->table} SET sid = NULL, sid_at = NULL WHERE sid IS NOT NULL AND (sid_at IS NULL OR sid_at < %d)", $before ) );
	}

	/**
	 * Report time of the oldest session id still held by a row.
	 *
	 * @return int|null
	 */
	public function oldest_sid_at(): ?int {
		$value = $this->db->get_var( "SELECT MIN(sid_at) FROM {$this->table} WHERE sid IS NOT NULL" );
		return null === $value ? null : (int) $value;
	}

	/**
	 * Skipped rows with a reason.
	 *
	 * @param string $reason Skip reason.
	 * @return int
	 */
	public function count_skipped( string $reason ): int {
		return (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE state = %s AND last_error = %s", Row::SKIPPED, $reason ) );
	}

	/**
	 * Skips old held rows.
	 *
	 * @param int $before Time.
	 * @param int $now    Current time.
	 * @return int
	 */
	public function skip_held( int $before, int $now ): int {
		return (int) $this->db->query( $this->db->prepare( "UPDATE {$this->table} SET state = %s, last_error = %s, sid = NULL, sid_at = NULL, updated = %d WHERE state = %s AND created < %d", Row::SKIPPED, 'expired', $now, Row::HELD, $before ) );
	}

	/**
	 * Runs a prepared select and builds rows.
	 *
	 * @param string $sql Prepared query.
	 * @return list<Row>
	 */
	private function rows( string $sql ): array {
		$out = array();
		foreach ( (array) $this->db->get_results( $sql, 'ARRAY_A' ) as $record ) {
			if ( is_array( $record ) ) {
				$out[] = Row::from_record( $record );
			}
		}
		return $out;
	}
}
