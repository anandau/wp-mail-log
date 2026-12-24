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
 * (D35 B), and the rows, counts and size the upgrade screen, migration and
 * CSV download need (D36). Never inserts, updates, deletes, alters or
 * creates: the old table is read-only after the upgrade; only the
 * admin-confirmed delete ({@see LegacyTableRemover}) drops it.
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
	 * Upper bound of a dated scope. `sent_date` is text, so without it a
	 * value such as "yesterday" (letters sort after digits) would compare as
	 * newer than any cutoff; with it only date-shaped text is in a dated scope.
	 */
	private const LAST_DATE = "'9999-12-31 23:59:59'";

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
	 *
	 * @phpstan-impure The table can be dropped or created between two calls.
	 */
	public function exists(): bool {
		$found = $this->quietly( fn() => $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->table() ) ) ) );

		return $found === $this->table();
	}

	/**
	 * Whether the old table exists: true, false, or null when that cannot be
	 * read (exists() takes an error for a missing table).
	 */
	public function presence(): ?bool {
		$found = $this->quietly( fn() => $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->table() ) ) ) );
		if ( '' !== $this->db->last_error ) {
			return null;
		}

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
		$rows                             = $this->results(
			$this->db->prepare(
				'SELECT ' . self::SUMMARY_COLUMNS . " FROM %i e WHERE 1 = 1{$where_sql} ORDER BY e.id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where_sql holds only allowlisted columns, operators and placeholders.
				array_merge( array( $this->table() ), $where_values, array( max( 0, $limit ), max( 0, $offset ) ) )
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
	 * One migration batch (D36): up to $limit full rows with `id` in
	 * ($after, $through] and, for a dated scope, `sent_date >= $cutoff`
	 * (site-local text, compared as text, up to the last DATETIME), oldest first, each with its
	 * identity key computed by MySQL as `legacy_key`. Computing the key in
	 * the same expression as the copied-row check means a copy always matches
	 * the row it came from, whatever the old table's character set.
	 *
	 * @param int         $after   Exclusive lower ID bound (the cursor).
	 * @param int         $through Inclusive upper ID bound (the snapshot).
	 * @param string|null $cutoff  Earliest `sent_date`, or null for every row.
	 * @param int         $limit   Rows to return.
	 * @return list<array<string, string|null>>|null Null when the table is missing or the read fails.
	 */
	public function batch( int $after, int $through, ?string $cutoff, int $limit ): ?array {
		list( $scope_sql, $scope_values ) = self::scope( $cutoff );
		$rows                             = $this->results(
			$this->db->prepare(
				'SELECT e.*, ' . LegacyIdentity::SQL_EXPRESSION . " AS legacy_key FROM %i e WHERE e.id > %d AND e.id <= %d{$scope_sql} ORDER BY e.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $scope_sql is a fixed clause with one %s.
				array_merge( array( $this->table(), $after, $through ), $scope_values, array( max( 0, $limit ) ) )
			)
		);

		return is_array( $rows ) ? self::list( $rows ) : null;
	}

	/**
	 * Number of rows a migration scope covers: `id` in ($after, $through] and
	 * the same date condition as batch(), or null on error.
	 *
	 * @param int         $after   Exclusive lower ID bound.
	 * @param int         $through Inclusive upper ID bound.
	 * @param string|null $cutoff  Earliest `sent_date`, or null.
	 */
	public function count_scope( int $after, int $through, ?string $cutoff ): ?int {
		list( $scope_sql, $scope_values ) = self::scope( $cutoff );
		$total                            = $this->quietly(
			fn() => $this->db->get_var(
				$this->db->prepare(
					"SELECT COUNT(e.id) FROM %i e WHERE e.id > %d AND e.id <= %d{$scope_sql}", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See batch().
					array_merge( array( $this->table(), $after, $through ), $scope_values )
				)
			)
		);

		return is_numeric( $total ) ? (int) $total : null;
	}

	/**
	 * The numbers the upgrade screen shows (D36), or null on error: every row,
	 * rows since each cutoff (site-local text, compared as text), and the
	 * oldest readable `sent_date`.
	 *
	 * @param string $since_7  Cutoff of the last 7 days.
	 * @param string $since_30 Cutoff of the last 30 days.
	 * @return array{total: int, last_7: int, last_30: int, oldest: string|null}|null
	 */
	public function stats( string $since_7, string $since_30 ): ?array {
		$row = $this->quietly(
			fn() => $this->db->get_row(
				$this->db->prepare(
					'SELECT COUNT(e.id) AS total, COUNT(IF(e.sent_date BETWEEN %s AND ' . self::LAST_DATE . ', 1, NULL)) AS last_7, COUNT(IF(e.sent_date BETWEEN %s AND ' . self::LAST_DATE . ", 1, NULL)) AS last_30, MIN(IF(e.sent_date REGEXP '^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$', e.sent_date, NULL)) AS oldest FROM %i e",
					$since_7,
					$since_30,
					$this->table()
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $row ) || ! is_numeric( $row['total'] ?? null ) || ! is_numeric( $row['last_7'] ?? null ) || ! is_numeric( $row['last_30'] ?? null ) ) {
			return null;
		}

		return array(
			'total'   => (int) $row['total'],
			'last_7'  => (int) $row['last_7'],
			'last_30' => (int) $row['last_30'],
			'oldest'  => is_string( $row['oldest'] ?? null ) ? $row['oldest'] : null,
		);
	}

	/**
	 * Approximate size in bytes (data and indexes) from `information_schema`, or null when unknown.
	 */
	public function size_bytes(): ?int {
		$size = $this->quietly(
			fn() => $this->db->get_var(
				$this->db->prepare( 'SELECT data_length + index_length FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name = %s', $this->table() )
			)
		);

		return is_numeric( $size ) ? (int) $size : null;
	}

	/**
	 * Up to $limit full rows with `id` above $after, oldest first, for the CSV download.
	 *
	 * @param int $after Exclusive lower ID bound.
	 * @param int $limit Rows to return.
	 * @return list<array<string, string|null>>|null
	 */
	public function rows_after( int $after, int $limit ): ?array {
		$rows = $this->results( $this->db->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $this->table(), $after, max( 0, $limit ) ) );

		return is_array( $rows ) ? self::list( $rows ) : null;
	}

	/**
	 * The date condition of a migration scope.
	 *
	 * @param string|null $cutoff Earliest `sent_date`, or null.
	 * @return array{0: literal-string, 1: list<string>}
	 */
	private static function scope( ?string $cutoff ): array {
		return null === $cutoff ? array( '', array() ) : array( ' AND e.sent_date BETWEEN %s AND ' . self::LAST_DATE, array( $cutoff ) );
	}

	/**
	 * Rows with string values.
	 *
	 * @param array<mixed> $rows Rows.
	 * @return list<array<string, string|null>>
	 */
	private static function list( array $rows ): array {
		$list = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$list[] = self::strings( $row );
			}
		}

		return $list;
	}

	/**
	 * One batch of matching rows that were not copied, for the CSV export
	 * (Phase 2, 2C), newest first by `id`, below the last ID read. Only the
	 * listed fields are read; with $sizes the byte lengths of the message and
	 * headers come too, and payload() reads one row's content at a time.
	 *
	 * A row counts as copied only when its copy's email ID is at most
	 * $copied_through, the export's boundary for new emails: a row migrated
	 * during the export has a copy above it, so the export still includes the
	 * row itself, and includes it once.
	 *
	 * @param LogQuery $query          Validated query (paging is ignored).
	 * @param int      $before         Only IDs below this one.
	 * @param int      $limit          Rows to return.
	 * @param int|null $copied_through Highest email ID whose copy hides an old row, or null when nothing can have been copied.
	 * @param bool     $sizes          Whether to add `message_bytes` and `headers_bytes`.
	 * @return list<array<string, string|null>>|null Null on a database error.
	 */
	public function export_batch( LogQuery $query, int $before, int $limit, ?int $copied_through, bool $sizes ): ?array {
		list( $where_sql, $where_values ) = $this->where( $query, null !== $copied_through, $copied_through );
		$columns                          = 'e.id, e.to_email, e.subject, e.sent_date' . ( $sizes ? ', LENGTH(e.message) AS message_bytes, LENGTH(e.headers) AS headers_bytes' : '' );
		$rows                             = $this->results(
			$this->db->prepare(
				"SELECT {$columns} FROM %i e WHERE e.id < %d{$where_sql} ORDER BY e.id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $columns is a constant list; $where_sql holds only allowlisted columns, operators and placeholders.
				array_merge( array( $this->table(), $before ), $where_values, array( max( 0, $limit ) ) )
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
	 * One old row's message and headers, for the CSV export. A field not
	 * asked for is not read and comes back empty.
	 *
	 * @param int  $id      Old ID.
	 * @param bool $message Whether to read the message.
	 * @param bool $headers Whether to read the headers.
	 * @return array{message: string, headers: string}|false|null The content, false when the row no longer exists, null on a database error.
	 */
	public function payload( int $id, bool $message = true, bool $headers = true ): array|false|null {
		$columns = ( $message ? 'message' : "'' AS message" ) . ', ' . ( $headers ? 'headers' : "'' AS headers" );
		$rows    = $this->results( $this->db->prepare( "SELECT {$columns} FROM %i WHERE id = %d", $this->table(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $columns is one of four fixed lists.
		$this->db->flush(); // Drops wpdb's copy of the row, so only the caller holds it.
		if ( null === $rows ) {
			return null;
		}
		$row = $rows[0] ?? null;
		if ( ! is_array( $row ) ) {
			return false;
		}

		return array(
			'message' => is_scalar( $row['message'] ?? null ) ? (string) $row['message'] : '',
			'headers' => is_scalar( $row['headers'] ?? null ) ? (string) $row['headers'] : '',
		);
	}

	/**
	 * Conditions after `WHERE 1 = 1`, each starting with ` AND `.
	 *
	 * Dates compare `sent_date` as v1.1.6 does. Text filters compare the stored
	 * columns; the clauses are grouped in one parenthesized expression (D27).
	 *
	 * @param LogQuery $query          Validated query.
	 * @param bool     $copies         Whether to exclude copied rows.
	 * @param int|null $copied_through Only copies with an email ID up to this one count (the CSV export's boundary); null for every copy.
	 * @return array{0: literal-string, 1: list<string>}
	 */
	private function where( LogQuery $query, bool $copies, ?int $copied_through = null ): array {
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
			if ( 'source' === $filter['key'] || 'status' === $filter['key'] ) {
				// Old rows have no source or status: only `old` matches them (D65).
				$clauses[] = ( 'old' === $filter['value'] ) === ( '=' === $filter['operator'] ) ? '( 1 = 1 )' : '( 1 = 0 )';
				continue;
			}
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
		if ( null !== $query->search ) {
			$sql     .= ' AND ( e.to_email LIKE %s OR e.subject LIKE %s )';
			$like     = '%' . $this->db->esc_like( $query->search ) . '%';
			$values[] = $like;
			$values[] = $like;
		}
		if ( $copies ) {
			$sql     .= ' AND ' . $this->not_copied( null !== $copied_through );
			$values[] = $this->emails_table();
			if ( null !== $copied_through ) {
				$values[] = (string) $copied_through;
			}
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
	 * @param bool $bounded Whether only copies up to an email ID count: one more `%d`.
	 * @return literal-string
	 */
	private function not_copied( bool $bounded = false ): string {
		return 'NOT EXISTS ( SELECT /*+ NO_SEMIJOIN() */ 1 FROM %i m WHERE m.legacy_id IS NOT NULL AND m.legacy_id = e.id AND CAST(m.legacy_key AS BINARY) = CAST(' . LegacyIdentity::SQL_EXPRESSION . ' AS BINARY)' . ( $bounded ? ' AND m.email_id <= %d' : '' ) . ' )';
	}

	/**
	 * The email table for the current site.
	 */
	private function emails_table(): string {
		return $this->db->prefix . StoreSchema::EMAILS;
	}

	/**
	 * Rows of a read, or null when it failed.
	 *
	 * `wpdb::get_results()` returns an empty array for a failed query as
	 * well as for no rows, so the error is read from `last_error`, which
	 * every query resets.
	 *
	 * @param string|null $sql Prepared query.
	 * @return array<mixed>|null
	 */
	private function results( ?string $sql ): ?array {
		if ( null === $sql ) {
			return null;
		}

		$rows = $this->quietly(
			function () use ( $sql ): ?array {
				$rows = $this->db->get_results( $sql, ARRAY_A );

				return '' === $this->db->last_error && is_array( $rows ) ? $rows : null;
			}
		);

		return is_array( $rows ) ? $rows : null;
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
