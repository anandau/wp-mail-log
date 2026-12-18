<?php
/**
 * Data access for the legacy `{prefix}wml_entries` table.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom legacy table; the object cache does not apply.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Domain\Capture\LegacySchema;
use wpdb;

/**
 * Reads, writes and deletes legacy rows with prepared SQL. Never alters the table.
 */
final class LegacyEntryRepository {

	/**
	 * Creates a repository.
	 *
	 * @param wpdb $db Database connection for the current site.
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Legacy table name for the current site.
	 */
	public function table(): string {
		return $this->db->prefix . LegacySchema::TABLE_SUFFIX;
	}

	/**
	 * Creates the table when the stored version differs and the table is
	 * missing, like v1.1.6 on plugins_loaded, but without dbDelta
	 * (ARCHITECTURE §3):
	 * - an existing table is never altered, and its version option is left as it is;
	 * - the version is set to 1.1 only after the new table's columns are verified;
	 * - a failed or unverifiable creation leaves the option unchanged.
	 */
	public function ensure_table(): void {
		if ( get_option( LegacySchema::VERSION_OPTION ) === LegacySchema::VERSION || $this->table_exists() ) {
			return;
		}

		$suppress = $this->db->suppress_errors( true );
		try {
			$this->db->query( sprintf( LegacySchema::CREATE_TABLE, $this->table(), $this->db->collate ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed DDL; the table name comes from the site prefix.
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		if ( $this->table_exists() && $this->schema_matches() ) {
			update_option( LegacySchema::VERSION_OPTION, LegacySchema::VERSION );
		}
	}

	/**
	 * Whether the legacy table exists for the current site (reads the database each call).
	 *
	 * @phpstan-impure
	 */
	private function table_exists(): bool {
		return $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->table() ) ) ) === $this->table();
	}

	/**
	 * Whether the table has exactly the v1.1.6 columns and types, in order.
	 */
	private function schema_matches(): bool {
		$columns = $this->db->get_results( $this->db->prepare( 'SHOW COLUMNS FROM %i', $this->table() ), ARRAY_A );
		$actual  = array();
		foreach ( is_array( $columns ) ? $columns : array() as $column ) {
			$field = $column['Field'] ?? null;
			$type  = $column['Type'] ?? null;
			if ( is_string( $field ) && is_string( $type ) ) {
				$actual[ $field ] = (string) preg_replace( '/^int\(\d+\)/', 'int', strtolower( $type ) );
			}
		}

		return LegacySchema::COLUMNS === $actual;
	}

	/**
	 * Inserts a row and returns its ID, or null when the insert failed.
	 *
	 * @param array<string, string> $row Legacy columns including timestamps.
	 */
	public function insert( array $row ): ?int {
		$suppress = $this->db->suppress_errors( true );
		try {
			$result = $this->db->insert( $this->table(), $row, array_fill( 0, count( $row ), '%s' ) );
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return ( 1 === $result && $this->db->insert_id > 0 ) ? (int) $this->db->insert_id : null;
	}

	/**
	 * One row by ID, with `files` and a formatted `sent_date`, as v1.1.6 reads it for replay.
	 *
	 * @param int $id Row ID.
	 * @return array<string, string|null>|null
	 */
	public function find( int $id ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT id, to_email, subject, message, headers, attachments, DATE_FORMAT(sent_date, '%%Y/%%m/%%d %%H:%%i:%%S') AS sent_date, attachments_file AS files FROM %i WHERE id = %d",
				$this->table(),
				$id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}

		$out = array();
		foreach ( $row as $key => $value ) {
			$out[ (string) $key ] = is_scalar( $value ) ? (string) $value : null;
		}

		return $out;
	}

	/**
	 * A page of rows plus the v1 totals.
	 *
	 * @param LogQuery $query Validated query.
	 * @return array{rows: list<array<string, string|null>>, total: string|null, row_count: int}
	 */
	public function page( LogQuery $query ): array {
		list( $filter_sql, $filter_values ) = $this->filter_sql( $query );

		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT DISTINCT id, to_email, subject, message, headers, attachments, DATE_FORMAT(sent_date, '%%Y/%%m/%%d %%H:%%i:%%S') AS sent_date, attachments_file AS files FROM %i WHERE DATE_FORMAT(sent_date, GET_FORMAT(DATE, 'JIS')) >= %s AND DATE_FORMAT(sent_date, GET_FORMAT(DATE, 'JIS')) <= %s{$filter_sql} ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $filter_sql holds only allowlisted columns, operators and placeholders.
				array_merge( array( $this->table(), $query->start_date, $query->end_date ), $filter_values, array( $query->page_size, $query->page_size * $query->page_index ) )
			),
			ARRAY_A
		);

		$total = $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(id) FROM %i WHERE DATE_FORMAT(sent_date, GET_FORMAT(DATE, 'JIS')) >= %s AND DATE_FORMAT(sent_date, GET_FORMAT(DATE, 'JIS')) <= %s{$filter_sql}", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See above.
				array_merge( array( $this->table(), $query->start_date, $query->end_date ), $filter_values )
			)
		);

		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item = array();
			foreach ( (array) $row as $key => $value ) {
				$item[ (string) $key ] = is_scalar( $value ) ? (string) $value : null;
			}
			$list[] = $item;
		}

		return array(
			'rows'      => $list,
			'total'     => is_scalar( $total ) ? (string) $total : null,
			'row_count' => (int) $this->db->num_rows,
		);
	}

	/**
	 * Deletes rows by ID; the number deleted, or null on a database error.
	 *
	 * @param int[] $ids Positive IDs.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function delete( array $ids ): ?int {
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = $this->db->prepare( "DELETE FROM %i WHERE id IN ({$placeholders})", array_merge( array( $this->table() ), $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %d placeholders.
		if ( null === $sql ) {
			return null;
		}
		$result = $this->db->query( $sql );

		return false === $result ? null : (int) $result;
	}

	/**
	 * Filter clauses grouped in one parenthesized expression (D27: an OR clause
	 * can no longer escape the date range).
	 *
	 * @param LogQuery $query Validated query.
	 * @return array{0: literal-string, 1: list<string>}
	 */
	private function filter_sql( LogQuery $query ): array {
		$clauses = array();
		$values  = array();
		foreach ( $query->filters as $filter ) {
			$column = match ( $filter['key'] ) {
				'to_email' => 'to_email',
				'subject'  => 'subject',
				default    => 'message',
			};
			$operator = match ( $filter['operator'] ) {
				'LIKE'     => 'LIKE',
				'NOT LIKE' => 'NOT LIKE',
				'!='       => '!=',
				default    => '=',
			};
			$clauses[] = '( ' . $column . ' ' . $operator . ' %s )';
			$values[]  = str_contains( $operator, 'LIKE' ) ? '%' . $this->db->esc_like( $filter['value'] ) . '%' : $filter['value'];
		}
		if ( array() === $clauses ) {
			return array( '', array() );
		}
		$relation = 'OR' === $query->relation ? ' OR ' : ' AND ';

		return array( ' AND ( ' . implode( $relation, $clauses ) . ' )', $values );
	}
}
