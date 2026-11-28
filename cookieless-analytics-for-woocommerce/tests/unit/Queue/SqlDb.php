<?php
/**
 * A `wpdb` stand-in: records statements, or runs them on a MariaDB socket.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Queue;

/**
 * Implements the `wpdb` methods the outbox and the lock store call (`prepare`, `query`, `get_results`, `get_var`, `insert_id`,
 * `prefix`). Without a connection it records the SQL and answers from a script; with a mysqli connection it runs
 * the SQL, so the outbox statements can be checked on a real MariaDB (CAWP_TEST_MYSQL_SOCKET).
 */
final class SqlDb {

	public string $prefix = 'wp_';

	/** Options table, for the lock store. */
	public string $options = 'wp_options';

	public int $insert_id = 0;

	/** @var list<string> */
	public array $queries = array();

	/** @var list<mixed> Answers of query(), get_var() and get_results() in order, when not connected. */
	public array $answers = array();

	public function __construct( private ?\mysqli $link = null ) {
	}

	/**
	 * `wpdb::prepare()` for `%d` and `%s`.
	 */
	public function prepare( string $query, mixed ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[ds]/',
			function ( array $m ) use ( &$i, $args ): string {
				$value = $args[ $i++ ] ?? null;
				if ( '%d' === $m[0] ) {
					return (string) (int) $value;
				}
				$text = (string) $value;
				return "'" . ( null === $this->link ? addslashes( $text ) : $this->link->real_escape_string( $text ) ) . "'";
			},
			$query
		);
	}

	public function query( string $sql ): int|bool {
		$this->queries[] = $sql;
		if ( null === $this->link ) {
			return array_shift( $this->answers ) ?? 1;
		}
		$result = $this->link->query( $sql );
		if ( false === $result ) {
			throw new \RuntimeException( $this->link->error . ' in ' . $sql );
		}
		$this->insert_id = (int) $this->link->insert_id;
		return $this->link->affected_rows;
	}

	public function get_results( string $sql, string $output = 'OBJECT' ): array {
		$this->queries[] = $sql;
		if ( null === $this->link ) {
			return (array) ( array_shift( $this->answers ) ?? array() );
		}
		$result = $this->link->query( $sql );
		if ( ! $result instanceof \mysqli_result ) {
			throw new \RuntimeException( $this->link->error . ' in ' . $sql );
		}
		return $result->fetch_all( MYSQLI_ASSOC );
	}

	public function get_var( string $sql ): ?string {
		$this->queries[] = $sql;
		if ( null === $this->link ) {
			$answer = array_shift( $this->answers );
			return null === $answer ? null : (string) $answer;
		}
		$result = $this->link->query( $sql );
		if ( ! $result instanceof \mysqli_result ) {
			throw new \RuntimeException( $this->link->error . ' in ' . $sql );
		}
		$row = $result->fetch_row();
		return null === $row || null === $row[0] ? null : (string) $row[0];
	}

	public function last(): string {
		return $this->queries[ count( $this->queries ) - 1 ] ?? '';
	}
}
