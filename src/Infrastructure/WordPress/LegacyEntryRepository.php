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
use WPVibes\WPMailLog\Domain\Storage\LegacyIdentity;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use wpdb;

/**
 * Reads the old rows that were not copied, for the old part of the v2 list
 * (D35 B). Never inserts, updates, deletes, alters or creates: the old table
 * is read-only after the upgrade, and only the admin-started copy and delete
 * of 1G (D36) change it.
 *
 * An old row counts as copied only when `wml_emails` has its `legacy_id` and
 * the same identity key, recomputed from the row as it is now
 * ({@see LegacyIdentity}). Callers pass `$copies = false` when no row has been
 * copied, which skips that check. Every read returns null when the table is
 * missing or the query fails, and never prints a database error.
 */
final class LegacyEntryRepository {

	/**
	 * Columns of a list row: everything but the body.
	 */
	private const SUMMARY_COLUMNS = 'e.id, e.to_email, e.subject, e.headers, e.attachments, e.sent_date, e.captured_gmt, e.attachments_file';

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
	 * Whether the old table exists.
	 */
	public function exists(): bool {
		$found = $this->quietly( fn() => $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->table() ) ) ) );

		return $found === $this->table();
	}

	/**
	 * Highest old ID (part of the old-log total's fingerprint), 0 when empty, or null on error.
	 */
	public function max_id(): ?int {
		$max = $this->quietly( fn() => $this->db->get_var( $this->db->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', $this->table() ) ) );

		return is_numeric( $max ) ? (int) $max : null;
	}

	/**
	 * Matching rows that were not copied, without the body, newest first by `id`.
	 *
	 * @param LogQuery $query  Validated query (dates, text filters).
	 * @param int      $offset Rows to skip.
	 * @param int      $limit  Rows to return.
	 * @param bool     $copies Whether any old row may have been copied.
	 * @return list<array<string, string|null>>|null
	 */
	public function uncopied( LogQuery $query, int $offset, int $limit, bool $copies ): ?array {
		list( $where_sql, $where_values ) = $this->where( $query, $copies );
		$rows                             = $this->quietly(
			fn() => $this->db->get_results(
				$this->db->prepare(
					'SELECT ' . self::SUMMARY_COLUMNS . " FROM %i e WHERE 1 = 1{$where_sql} ORDER BY e.id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where_sql holds only allowlisted columns, operators and placeholders.
					array_merge( array( $this->table() ), $where_values, array( max( 0, $limit ), max( 0, $offset ) ) )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $rows ) ) {
			return null;
		}

		$list = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$list[] = self::strings( $row );
			}
		}

		return $list;
	}

	/**
	 * Number of matching rows that were not copied, or null on error.
	 *
	 * @param LogQuery $query  Validated query.
	 * @param bool     $copies Whether any old row may have been copied.
	 */
	public function count_uncopied( LogQuery $query, bool $copies ): ?int {
		list( $where_sql, $where_values ) = $this->where( $query, $copies );
		$total                            = $this->quietly(
			fn() => $this->db->get_var(
				$this->db->prepare(
					"SELECT COUNT(e.id) FROM %i e WHERE 1 = 1{$where_sql}", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See uncopied().
					array_merge( array( $this->table() ), $where_values )
				)
			)
		);

		return is_numeric( $total ) ? (int) $total : null;
	}

	/**
	 * One row with its body, unless it was copied; null when there is none.
	 *
	 * @param int  $id     Old ID.
	 * @param bool $copies Whether any old row may have been copied.
	 * @return array<string, string|null>|null
	 */
	public function find_uncopied( int $id, bool $copies ): ?array {
		if ( $id < 1 ) {
			return null;
		}
		$anti = $copies ? ' AND ' . $this->not_copied() : '';
		$args = $copies ? array( $this->table(), $id, $this->emails_table() ) : array( $this->table(), $id );
		$row  = $this->quietly(
			fn() => $this->db->get_row(
				$this->db->prepare( 'SELECT ' . self::SUMMARY_COLUMNS . ", e.message FROM %i e WHERE e.id = %d{$anti}", $args ), // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $anti is a fixed clause with one %i.
				ARRAY_A
			)
		);

		return is_array( $row ) ? self::strings( $row ) : null;
	}

	/**
	 * Conditions after `WHERE 1 = 1`, each starting with ` AND `.
	 *
	 * Dates compare `sent_date` as v1.1.6 does. Text filters compare the stored
	 * columns; the clauses are grouped in one parenthesized expression (D27).
	 *
	 * @param LogQuery $query  Validated query.
	 * @param bool     $copies Whether to exclude copied rows.
	 * @return array{0: literal-string, 1: list<string>}
	 */
	private function where( LogQuery $query, bool $copies ): array {
		$sql    = '';
		$values = array();
		if ( null !== $query->start_date ) {
			$sql     .= " AND DATE_FORMAT(e.sent_date, GET_FORMAT(DATE, 'JIS')) >= %s";
			$values[] = $query->start_date;
		}
		if ( null !== $query->end_date ) {
			$sql     .= " AND DATE_FORMAT(e.sent_date, GET_FORMAT(DATE, 'JIS')) <= %s";
			$values[] = $query->end_date;
		}

		$clauses = array();
		foreach ( $query->filters as $filter ) {
			$column = match ( $filter['key'] ) {
				'to_email' => 'e.to_email',
				'subject'  => 'e.subject',
				default    => 'e.message',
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
		if ( array() !== $clauses ) {
			$sql .= ' AND ( ' . implode( 'OR' === $query->relation ? ' OR ' : ' AND ', $clauses ) . ' )';
		}
		if ( $copies ) {
			$sql     .= ' AND ' . $this->not_copied();
			$values[] = $this->emails_table();
		}

		return array( $sql, $values );
	}

	/**
	 * The copied-row exclusion for alias `e`, with one `%i` for the email table.
	 *
	 * Compared as bytes, so the old and new tables' collations never conflict;
	 * keys are lowercase hex either way.
	 *
	 * The check runs per old row as one `legacy_source` lookup (1D-2
	 * measurements). `NO_SEMIJOIN` stops MySQL 8 from turning it into an
	 * anti-join that materializes every copied key for each page: at 500,000
	 * copies that cost 0.5–0.75 s even for the first page, against under 1 ms
	 * per row lookup. Servers without optimizer hints read it as a comment.
	 * `IS NOT NULL` keeps any materialization to copied rows.
	 *
	 * @return literal-string
	 */
	private function not_copied(): string {
		return 'NOT EXISTS ( SELECT /*+ NO_SEMIJOIN() */ 1 FROM %i m WHERE m.legacy_id IS NOT NULL AND m.legacy_id = e.id AND CAST(m.legacy_key AS BINARY) = CAST(' . LegacyIdentity::SQL_EXPRESSION . ' AS BINARY) )';
	}

	/**
	 * The email table for the current site.
	 */
	private function emails_table(): string {
		return $this->db->prefix . StoreSchema::EMAILS;
	}

	/**
	 * Runs a read with database errors suppressed.
	 *
	 * @param callable(): mixed $read Read.
	 */
	private function quietly( callable $read ): mixed {
		$suppress = $this->db->suppress_errors( true );
		try {
			return $read();
		} finally {
			$this->db->suppress_errors( $suppress );
		}
	}

	/**
	 * A row with string values (null for SQL NULL).
	 *
	 * @param array<mixed> $row Row.
	 * @return array<string, string|null>
	 */
	private static function strings( array $row ): array {
		$out = array();
		foreach ( $row as $key => $value ) {
			$out[ (string) $key ] = is_scalar( $value ) ? (string) $value : null;
		}

		return $out;
	}
}
