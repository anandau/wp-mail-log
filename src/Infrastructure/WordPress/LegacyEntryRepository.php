<?php
/**
 * Read-only access to the legacy `{prefix}wml_entries` table (D35).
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
 * Reads legacy rows with prepared SQL, for the old log that 1D lists after
 * the new emails. Never inserts, updates, deletes, alters or creates: the old
 * table is read-only after the upgrade, and only the admin-started copy and
 * delete of 1G (D36) change it.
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
	 * One row by ID, with `files` and a formatted `sent_date`, as v1.1.6 reads it.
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
