<?php
/**
 * Reads and writes `{prefix}wml_emails` (D34, D37).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; the object cache does not apply.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use wpdb;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;

/**
 * One prepared INSERT per captured email, and the reads and deletes of the v1
 * (D37) and v2 (D35, D38) routes. Every v1 read and delete takes an upper
 * email ID bound, so an email without a v1 ID is never listed, found or
 * deleted through v1.
 */
final class EmailRepository {

	/**
	 * SQL for the stored recipient list as v1 shows it (D40).
	 *
	 * Escaped content is masked first, left to right as JSON reads it: each
	 * `\\` becomes CHAR(2), then each `\"` becomes CHAR(1). Compact JSON
	 * never holds those raw control characters, so after masking every `"` is
	 * structural: a space after an opening quote or before a closing quote is
	 * at the edge of a recipient. Three rounds of removing one such space each
	 * trim up to three spaces per side; text inside a recipient, including
	 * spaces next to escaped quotes, is kept. The outer `["` and `"]` are cut,
	 * each `","` becomes ", ", and the masks are restored. `[]` gives ''.
	 * Backslashes come from CHAR(92), so the SQL does not depend on the
	 * NO_BACKSLASH_ESCAPES mode.
	 */
	private const RECIPIENTS_AS_SHOWN = 'REPLACE( REPLACE( REPLACE( SUBSTRING( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( recipients, CONCAT( CHAR(92 USING utf8mb4), CHAR(92 USING utf8mb4) ), CHAR(2 USING utf8mb4) ), CONCAT( CHAR(92 USING utf8mb4), \'"\' ), CHAR(1 USING utf8mb4) ), \'" \', \'"\' ), \' "\', \'"\' ), \'" \', \'"\' ), \' "\', \'"\' ), \'" \', \'"\' ), \' "\', \'"\' ), 3, CHAR_LENGTH( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( recipients, CONCAT( CHAR(92 USING utf8mb4), CHAR(92 USING utf8mb4) ), CHAR(2 USING utf8mb4) ), CONCAT( CHAR(92 USING utf8mb4), \'"\' ), CHAR(1 USING utf8mb4) ), \'" \', \'"\' ), \' "\', \'"\' ), \'" \', \'"\' ), \' "\', \'"\' ), \'" \', \'"\' ), \' "\', \'"\' ) ) - 4 ), \'","\', \', \' ), CHAR(1 USING utf8mb4), CONCAT( CHAR(92 USING utf8mb4), \'"\' ) ), CHAR(2 USING utf8mb4), CONCAT( CHAR(92 USING utf8mb4), CHAR(92 USING utf8mb4) ) )';

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db Connection; its prefix follows switch_to_blog().
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Table name for the current site.
	 */
	public function table(): string {
		return $this->db->prefix . StoreSchema::EMAILS;
	}

	/**
	 * Inserts a captured email.
	 *
	 * @param array{recipients: string, subject: string, message: string, headers: string, attachments: string, embeds: string} $content Content columns.
	 * @param array{type: string, slug: string, confidence: string}                                                             $source  Origin.
	 * @param string                                                                                                            $context Execution context.
	 * @param string                                                                                                            $request Request ID.
	 * @param int                                                                                                               $call    Call number, 0 beyond the range.
	 * @param string                                                                                                            $gmt     Capture time, `Y-m-d H:i:s` UTC.
	 * @return int|null New email_id, or null when the database refused the row.
	 */
	public function insert_captured( array $content, array $source, string $context, string $request, int $call, string $gmt ): ?int {
		$suppress = $this->db->suppress_errors( true );
		try {
			$inserted = $this->db->insert(
				$this->table(),
				array(
					'attempt_uuid'      => wp_generate_uuid4(),
					'origin'            => 'captured',
					'created_gmt'       => $gmt,
					'recipients'        => $content['recipients'],
					'subject'           => $content['subject'],
					'message'           => $content['message'],
					'headers'           => $content['headers'],
					'attachments'       => $content['attachments'],
					'embeds'            => $content['embeds'],
					'source_type'       => $source['type'],
					'source_slug'       => $source['slug'],
					'source_confidence' => $source['confidence'],
					'context'           => $context,
					'request_id'        => $request,
					'call_no'           => $call,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
			);
		} finally {
			$this->db->suppress_errors( $suppress ); // Restored on every exit, including a throwing query filter.
		}

		$email_id = 1 === $inserted && $this->db->insert_id > 0 ? (int) $this->db->insert_id : null;
		if ( null !== $email_id ) {
			ForwardUploads::register( $email_id, $content['attachments'] ); // Kept forward files it names (D64).
		}

		return $email_id;
	}

	/**
	 * Marks a captured email as the test email (Phase 2, D57): `captured`
	 * becomes `test`. Any other row is left as it is.
	 *
	 * @param int $email_id Email ID.
	 * @return bool Whether the row is now marked.
	 */
	public function mark_test( int $email_id ): bool {
		$suppress = $this->db->suppress_errors( true );
		try {
			$updated = $this->db->update(
				$this->table(),
				array( 'origin' => 'test' ),
				array(
					'email_id' => $email_id,
					'origin'   => 'captured',
				),
				array( '%s' ),
				array( '%d', '%s' )
			);
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return 1 === $updated;
	}

	/**
	 * A copy of an old row inserted ({@see self::insert_migrated()}).
	 */
	public const COPIED = 'copied';

	/**
	 * The old row was already copied with the same identity key.
	 */
	public const ALREADY_COPIED = 'already_copied';

	/**
	 * Inserts the copy of an old row (D36): `origin` `migrated`, the D34
	 * defaults for what v1.1.6 did not record, and the row's `legacy_id` and
	 * `legacy_key`. A row whose (`legacy_id`, `legacy_key`) already exists is
	 * left as it is (`ON DUPLICATE KEY UPDATE legacy_id = legacy_id`).
	 *
	 * An inserted row reports one affected row and a new ID; a duplicate
	 * changes nothing and reports none (or one without a new ID when the
	 * connection counts found rows).
	 *
	 * @param array{legacy_id: int, legacy_key: string, created_gmt: string, recipients: string, subject: string, message: string, headers: string, attachments: string} $copy Mapped row.
	 * @return string|null self::COPIED, self::ALREADY_COPIED, or null when the database refused the row.
	 */
	public function insert_migrated( array $copy ): ?string {
		if ( $copy['legacy_id'] < 1 || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $copy['legacy_key'] ) ) {
			return null; // Never a copy without its identity (D35).
		}
		$sql = $this->db->prepare(
			"INSERT INTO %i (attempt_uuid, origin, legacy_id, legacy_key, created_gmt, recipients, subject, message, headers, attachments, embeds, source_type, source_slug, source_confidence, context, request_id, call_no) VALUES (%s, 'migrated', %d, %s, %s, %s, %s, %s, %s, %s, '[]', 'unknown', '', 'low', 'unknown', '', 0) ON DUPLICATE KEY UPDATE legacy_id = legacy_id",
			$this->table(),
			wp_generate_uuid4(),
			$copy['legacy_id'],
			$copy['legacy_key'],
			$copy['created_gmt'],
			$copy['recipients'],
			$copy['subject'],
			$copy['message'],
			$copy['headers'],
			$copy['attachments']
		);
		if ( ! is_string( $sql ) ) {
			return null;
		}
		$suppress = $this->db->suppress_errors( true );
		try {
			$result = $this->db->query( $sql ); // Sets insert_id for this statement (0 when nothing was inserted).
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( false === $result ) {
			return null;
		}

		return 1 === $result && $this->db->insert_id > 0 ? self::COPIED : self::ALREADY_COPIED;
	}

	/**
	 * Columns a v1 read returns.
	 */
	private const READ_COLUMNS = 'email_id, created_gmt, recipients, subject, message, headers, attachments, embeds';

	/**
	 * Columns a v2 list row returns: everything but the body.
	 */
	/**
	 * Fields the CSV export lists, without any content (Phase 2, 2C).
	 */
	private const EXPORT_COLUMNS = 'email_id, created_gmt, origin, recipients, subject, source_type, source_slug, context, request_id, call_no';

	/**
	 * Summary fields.
	 */
	private const SUMMARY_COLUMNS = 'email_id, created_gmt, origin, legacy_id, recipients, subject, headers, attachments, embeds, source_type, source_slug, source_confidence, context, request_id, call_no';

	/**
	 * SUMMARY_COLUMNS of alias `x`, for the deferred join of summaries().
	 */
	private const SUMMARY_COLUMNS_X = 'x.email_id, x.created_gmt, x.origin, x.legacy_id, x.recipients, x.subject, x.headers, x.attachments, x.embeds, x.source_type, x.source_slug, x.source_confidence, x.context, x.request_id, x.call_no';

	/**
	 * Largest request IDs or call numbers looked up in one statement.
	 */
	private const LOOKUP_LIMIT = 200;

	/**
	 * One email by ID, or null when there is none at or below the bound.
	 *
	 * @param int $email_id Email ID.
	 * @param int $max      Largest email ID that may be returned.
	 * @return array<string, mixed>|null
	 */
	public function find( int $email_id, int $max ): ?array {
		if ( $email_id < 1 || $email_id > $max ) {
			return null;
		}
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT ' . self::READ_COLUMNS . ' FROM %i WHERE email_id = %d', $this->table(), $email_id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::columns( $row ) : null;
	}

	/**
	 * A page of emails, newest first, plus the v1 totals.
	 *
	 * The date range is inclusive and in site time, as v1.1.6 compared its
	 * local `sent_date`: from the start date's first second to the end date's
	 * last, converted to UTC bounds on `created_gmt`.
	 *
	 * @param LogQuery $query Validated query.
	 * @param int      $max   Largest email ID that may be listed.
	 * @return array{rows: list<array<string, mixed>>, total: string|null, row_count: int}
	 */
	public function page( LogQuery $query, int $max ): array {
		list( $where_sql, $where_values ) = $this->where( $query, array() );
		$where                            = array_merge( array( $this->table(), $max ), $where_values );

		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT ' . self::READ_COLUMNS . " FROM %i WHERE email_id <= %d{$where_sql} ORDER BY email_id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where_sql holds only allowlisted columns, operators and placeholders.
				array_merge( $where, array( $query->page_size, $query->page_size * $query->page_index ) )
			),
			ARRAY_A
		);

		$total = $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(email_id) FROM %i WHERE email_id <= %d{$where_sql}", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See above.
				$where
			)
		);

		return array(
			'rows'      => self::rows( $rows ),
			'total'     => is_scalar( $total ) ? (string) $total : null,
			'row_count' => (int) $this->db->num_rows,
		);
	}

	/**
	 * Matching emails without their body, newest first by `created_gmt DESC,
	 * email_id DESC`, a total order (D35, round 5 F10).
	 *
	 * Deferred join (1D-2 measurements): the inner query pages over email IDs
	 * only, which the `created_gmt` index covers (InnoDB appends the primary
	 * key), so a deep page scans index entries instead of sorting whole rows,
	 * whatever the table statistics say. Only the page's rows are then read.
	 *
	 * @param LogQuery $query     Validated query.
	 * @param int      $offset    Rows to skip.
	 * @param int      $limit     Rows to return.
	 * @param string[] $requests  Request IDs with a stored failure, used when the query asks for them.
	 * @param int[]    $failed    IDs of emails with the Failed label, used by the failed and logged statuses (D45) and Status conditions (D65).
	 * @param string[] $unmatched Requests with a failure no email of theirs carries: Failure in request (D65).
	 * @return list<array<string, mixed>>
	 *
	 * @phpstan-param list<string> $requests
	 * @phpstan-param list<string> $unmatched
	 */
	public function summaries( LogQuery $query, int $offset, int $limit, array $requests, array $failed = array(), array $unmatched = array() ): array {
		list( $where_sql, $where_values ) = $this->where( $query, $requests, $failed, $unmatched );
		// Near the end of a large table MySQL otherwise reads and sorts every row
		// (1D-2: over 10 s at 1.5 million). Request filters keep their own index,
		// and the Failed status (at most 100 IDs, D45) its primary-key lookups.
		$index = null === $query->request_id && ! $query->with_failure && 'failed' !== $query->status && ! $query->selective_status() ? ' FORCE INDEX (created_gmt)' : '';

		return self::rows(
			self::quietly(
				$this->db,
				fn() => $this->db->get_results(
					$this->db->prepare(
						'SELECT ' . self::SUMMARY_COLUMNS_X . " FROM %i x JOIN ( SELECT email_id FROM %i{$index} WHERE 1 = 1{$where_sql} ORDER BY created_gmt DESC, email_id DESC LIMIT %d OFFSET %d ) p ON p.email_id = x.email_id ORDER BY x.created_gmt DESC, x.email_id DESC", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where_sql holds only allowlisted columns, operators and placeholders.
						array_merge( array( $this->table(), $this->table() ), $where_values, array( max( 0, $limit ), max( 0, $offset ) ) )
					),
					ARRAY_A
				)
			)
		);
	}

	/**
	 * One batch of matching emails for the CSV export (Phase 2, 2C), newest
	 * first in the list's order (`created_gmt DESC, email_id DESC`), up to a
	 * fixed highest ID so emails logged during the export are left out.
	 *
	 * Keyset paging: each batch continues after the last row of the one
	 * before, so a deep batch costs the same as the first and a deleted row
	 * cannot shift later ones. Only the list's fields are read, never the
	 * message, headers or attachments; with $sizes the byte lengths of the
	 * message and headers come too, computed by the database. payload() then
	 * reads one email's content at a time.
	 *
	 * @param LogQuery                      $query     Validated query (paging is ignored).
	 * @param int                           $max_id    Highest email ID to include.
	 * @param array{0: string, 1: int}|null $after     `created_gmt` and `email_id` of the last row read, or null to start.
	 * @param int                           $limit     Rows to return.
	 * @param string[]                      $requests  Request IDs with a stored failure.
	 * @param int[]                         $failed    IDs of emails with the Failed label.
	 * @param bool                          $sizes     Whether to add `message_bytes` and `headers_bytes`.
	 * @param string[]                      $unmatched Requests with a failure no email of theirs carries: Failure in request (D65).
	 * @return list<array<string, mixed>>|null Null on a database error.
	 *
	 * @phpstan-param list<string> $requests
	 * @phpstan-param list<string> $unmatched
	 */
	public function export_batch( LogQuery $query, int $max_id, ?array $after, int $limit, array $requests, array $failed, bool $sizes, array $unmatched = array() ): ?array {
		list( $where_sql, $where_values ) = $this->where( $query, $requests, $failed, $unmatched );
		$columns                          = self::EXPORT_COLUMNS . ( $sizes ? ', LENGTH(message) AS message_bytes, LENGTH(headers) AS headers_bytes' : '' );
		$after_sql                        = '';
		$after_values                     = array();
		if ( null !== $after ) {
			$after_sql    = ' AND ( created_gmt < %s OR ( created_gmt = %s AND email_id < %d ) )';
			$after_values = array( $after[0], $after[0], (string) $after[1] );
		}
		$suppress = $this->db->suppress_errors( true );
		try {
			$rows        = $this->db->get_results(
				$this->db->prepare(
					"SELECT {$columns} FROM %i WHERE email_id <= %d{$after_sql}{$where_sql} ORDER BY created_gmt DESC, email_id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $columns is a constant list; $after_sql and $where_sql hold only allowlisted columns, operators and placeholders.
					array_merge( array( $this->table(), $max_id ), $after_values, $where_values, array( max( 0, $limit ) ) )
				),
				ARRAY_A
			);
			$failed_read = '' !== $this->db->last_error || ! is_array( $rows );
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return $failed_read ? null : self::rows( $rows );
	}

	/**
	 * One email's message and stored headers, for the CSV export. A field
	 * not asked for is not read and comes back empty.
	 *
	 * @param int  $email_id Email ID.
	 * @param bool $message  Whether to read the message.
	 * @param bool $headers  Whether to read the headers.
	 * @return array{message: string, headers: string}|false|null The content, false when the email no longer exists, null on a database error.
	 */
	public function payload( int $email_id, bool $message = true, bool $headers = true ): array|false|null {
		$columns  = ( $message ? 'message' : "'' AS message" ) . ', ' . ( $headers ? 'headers' : "'' AS headers" );
		$suppress = $this->db->suppress_errors( true );
		try {
			$row   = $this->db->get_row( $this->db->prepare( "SELECT {$columns} FROM %i WHERE email_id = %d", $this->table(), $email_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $columns is one of four fixed lists.
			$error = '' !== $this->db->last_error;
			$this->db->flush(); // Drops wpdb's copy of the row, so only the caller holds it.
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( $error ) {
			return null;
		}
		if ( ! is_array( $row ) ) {
			return false;
		}

		return array(
			'message' => is_string( $row['message'] ?? null ) ? $row['message'] : '',
			'headers' => is_string( $row['headers'] ?? null ) ? $row['headers'] : '',
		);
	}

	/**
	 * Whether the email table exists: true, false, or null when that cannot be read.
	 */
	public function presence(): ?bool {
		$suppress = $this->db->suppress_errors( true );
		try {
			$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->table() ) ) );
			$error = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return $error ? null : $found === $this->table();
	}

	/**
	 * The stored attachment paths of these emails by email ID (D64), or null
	 * on a database error.
	 *
	 * @param int[] $ids Email IDs.
	 * @return array<int, list<string>>|null
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function attachment_paths( array $ids ): ?array {
		if ( array() === $ids ) {
			return array();
		}
		$in       = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$suppress = $this->db->suppress_errors( true );
		try {
			$rows  = $this->db->get_results( $this->db->prepare( "SELECT email_id, attachments FROM %i WHERE email_id IN ({$in})", array_merge( array( $this->table() ), array_values( $ids ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %d placeholders.
			$error = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( $error || ! is_array( $rows ) ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_numeric( $row['email_id'] ?? null ) ) {
				continue;
			}
			$items = is_string( $row['attachments'] ?? null ) ? json_decode( $row['attachments'], true ) : null;
			$paths = array();
			foreach ( is_array( $items ) ? $items : array() as $item ) {
				if ( is_array( $item ) && is_string( $item['path'] ?? null ) ) {
					$paths[] = $item['path'];
				}
			}
			$out[ (int) $row['email_id'] ] = $paths;
		}

		return $out;
	}

	/**
	 * The kept-forward folders (D64) named by the first $rows emails logged
	 * after $after, each with the first email naming it; whether those rows
	 * reached the newest email; and the last email ID read. A bounded read
	 * by primary key. Null on a database error.
	 *
	 * @param int $after Email ID to read after.
	 * @param int $rows  Most emails to read.
	 * @return array{owners: array<string, int>, complete: bool, last: int}|null
	 */
	public function forwarded_folders_after( int $after, int $rows ): ?array {
		$suppress = $this->db->suppress_errors( true );
		try {
			$found = $this->db->get_results( $this->db->prepare( 'SELECT email_id, attachments FROM %i WHERE email_id > %d ORDER BY email_id LIMIT %d', $this->table(), $after, $rows ), ARRAY_A );
			$error = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( $error || ! is_array( $found ) ) {
			return null;
		}
		$owners = array();
		$last   = $after;
		foreach ( $found as $row ) {
			$id   = is_numeric( $row['email_id'] ?? null ) ? (int) $row['email_id'] : $last;
			$last = max( $last, $id );
			foreach ( ForwardUploads::tokens_in( array( $row['attachments'] ?? null ) ) as $token ) {
				$owners[ $token ] ??= $id;
			}
		}

		return array(
			'owners'   => $owners,
			'complete' => count( $found ) < $rows,
			'last'     => $last,
		);
	}

	/**
	 * The UUIDs of these emails, by email ID; missing emails are left out.
	 * Null on a database error.
	 *
	 * @param int[] $ids Email IDs.
	 * @return array<int, string>|null
	 */
	public function uuids( array $ids ): ?array {
		if ( array() === $ids ) {
			return array();
		}
		$in       = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$suppress = $this->db->suppress_errors( true );
		try {
			$rows  = $this->db->get_results( $this->db->prepare( "SELECT email_id, attempt_uuid FROM %i WHERE email_id IN ({$in})", array_merge( array( $this->table() ), array_values( $ids ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %d placeholders.
			$error = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( $error || ! is_array( $rows ) ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_numeric( $row['email_id'] ?? null ) && is_string( $row['attempt_uuid'] ?? null ) ) {
				$out[ (int) $row['email_id'] ] = $row['attempt_uuid'];
			}
		}

		return $out;
	}

	/**
	 * The email IDs of these UUIDs; UUIDs with no email are left out. Null
	 * on a database error.
	 *
	 * @param string[] $uuids UUIDs.
	 * @return array<string, int>|null
	 */
	public function ids_by_uuid( array $uuids ): ?array {
		if ( array() === $uuids ) {
			return array();
		}
		$in       = implode( ', ', array_fill( 0, count( $uuids ), '%s' ) );
		$suppress = $this->db->suppress_errors( true );
		try {
			$rows  = $this->db->get_results( $this->db->prepare( "SELECT email_id, attempt_uuid FROM %i WHERE attempt_uuid IN ({$in})", array_merge( array( $this->table() ), array_values( $uuids ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %s placeholders.
			$error = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( $error || ! is_array( $rows ) ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_numeric( $row['email_id'] ?? null ) && is_string( $row['attempt_uuid'] ?? null ) ) {
				$out[ $row['attempt_uuid'] ] = (int) $row['email_id'];
			}
		}

		return $out;
	}

	/**
	 * IDs of the oldest emails logged before a time, oldest first, for the
	 * automatic clean-up (Phase 2, 2D). Read through the `created_gmt` index.
	 *
	 * @param string $cutoff_gmt Only emails with `created_gmt` before this, `Y-m-d H:i:s` UTC.
	 * @param int    $limit      Most IDs.
	 * @return list<int>|null Null on a database error.
	 */
	public function ids_before( string $cutoff_gmt, int $limit ): ?array {
		$suppress = $this->db->suppress_errors( true );
		try {
			$ids   = $this->db->get_col( $this->db->prepare( 'SELECT email_id FROM %i WHERE created_gmt < %s ORDER BY created_gmt ASC, email_id ASC LIMIT %d', $this->table(), $cutoff_gmt, max( 0, $limit ) ) );
			$error = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return $error ? null : array_values( array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) );
	}

	/**
	 * Number of emails logged before a time, or null on a database error.
	 *
	 * @param string $cutoff_gmt `Y-m-d H:i:s` UTC.
	 */
	public function count_before( string $cutoff_gmt ): ?int {
		$count = self::quietly( $this->db, fn() => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(email_id) FROM %i WHERE created_gmt < %s', $this->table(), $cutoff_gmt ) ) );

		return is_numeric( $count ) ? (int) $count : null;
	}

	/**
	 * Number of matching emails, or null on a database error.
	 *
	 * @param LogQuery $query     Validated query.
	 * @param string[] $requests  Request IDs with a stored failure.
	 * @param int[]    $failed    IDs of emails with the Failed label, used by the failed and logged statuses (D45) and Status conditions (D65).
	 * @param string[] $unmatched Requests with a failure no email of theirs carries: Failure in request (D65).
	 *
	 * @phpstan-param list<string> $requests
	 * @phpstan-param list<string> $unmatched
	 */
	public function count( LogQuery $query, array $requests, array $failed = array(), array $unmatched = array() ): ?int {
		list( $where_sql, $where_values ) = $this->where( $query, $requests, $failed, $unmatched );
		$total                            = self::quietly(
			$this->db,
			fn() => $this->db->get_var(
				$this->db->prepare(
					"SELECT COUNT(email_id) FROM %i WHERE 1 = 1{$where_sql}", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See summaries().
					array_merge( array( $this->table() ), $where_values )
				)
			)
		);

		return is_numeric( $total ) ? (int) $total : null;
	}

	/**
	 * One email with every column, or null.
	 *
	 * @param int $email_id Email ID.
	 * @return array<string, mixed>|null
	 */
	public function detail( int $email_id ): ?array {
		if ( $email_id < 1 ) {
			return null;
		}
		$row = self::quietly(
			$this->db,
			fn() => $this->db->get_row(
				$this->db->prepare( 'SELECT ' . self::SUMMARY_COLUMNS . ', message FROM %i WHERE email_id = %d', $this->table(), $email_id ),
				ARRAY_A
			)
		);

		return is_array( $row ) ? self::columns( $row ) : null;
	}

	/**
	 * How many emails each request still has (D38 markers).
	 *
	 * @param string[] $requests Request IDs; '' is ignored.
	 * @return array<string, int> Request ID => emails, for requests with any.
	 *
	 * @phpstan-param list<string> $requests
	 */
	public function request_sizes( array $requests ): array {
		$requests = self::request_ids( $requests );
		if ( array() === $requests ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $requests ), '%s' ) );
		$rows         = self::quietly(
			$this->db,
			fn() => $this->db->get_results(
				$this->db->prepare( "SELECT request_id, COUNT(email_id) AS emails FROM %i WHERE request_id IN ({$placeholders}) GROUP BY request_id", array_merge( array( $this->table() ), $requests ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %s placeholders.
				ARRAY_A
			)
		);
		$out          = array();
		foreach ( self::rows( $rows ) as $row ) {
			$out[ Row::str( $row, 'request_id' ) ] = Row::int( $row, 'emails' );
		}

		return $out;
	}

	/**
	 * The emails of the given requests with one of the given call numbers (D38 labels).
	 *
	 * @param string[] $requests Request IDs; '' is ignored.
	 * @param int[]    $calls    Call numbers; 0 is ignored, because it never identifies a call.
	 * @return array<string, array<int, int>> Request ID => call number => email ID.
	 *
	 * @phpstan-param list<string> $requests
	 * @phpstan-param list<int> $calls
	 */
	public function calls( array $requests, array $calls ): array {
		$requests = self::request_ids( $requests );
		$calls    = array_slice( array_values( array_unique( array_filter( $calls, static fn( int $call ): bool => $call > 0 && $call <= 65535 ) ) ), 0, self::LOOKUP_LIMIT );
		if ( array() === $requests || array() === $calls ) {
			return array();
		}
		$request_marks = implode( ', ', array_fill( 0, count( $requests ), '%s' ) );
		$call_marks    = implode( ', ', array_fill( 0, count( $calls ), '%d' ) );
		$rows          = self::quietly(
			$this->db,
			fn() => $this->db->get_results(
				$this->db->prepare( "SELECT request_id, call_no, email_id FROM %i WHERE request_id IN ({$request_marks}) AND call_no IN ({$call_marks})", array_merge( array( $this->table() ), $requests, $calls ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %s and %d placeholders.
				ARRAY_A
			)
		);
		$out           = array();
		foreach ( self::rows( $rows ) as $row ) {
			$out[ Row::str( $row, 'request_id' ) ][ Row::int( $row, 'call_no' ) ] = Row::int( $row, 'email_id' );
		}

		return $out;
	}

	/**
	 * Highest email ID, 0 when empty, or null on a database error.
	 */
	public function max_id(): ?int {
		$max = self::quietly( $this->db, fn() => $this->db->get_var( $this->db->prepare( 'SELECT COALESCE(MAX(email_id), 0) FROM %i', $this->table() ) ) );

		return is_numeric( $max ) ? (int) $max : null;
	}

	/**
	 * Number of emails and of copied old rows with an ID in ($after, $through],
	 * and of those with an ID above $window, or null on a database error.
	 *
	 * With $after = 0 this is the full count (1D-2 measurements: seconds at
	 * 1.5 million emails on a 128 MB buffer pool): IDs up to $window are read
	 * from the `created_gmt` and `legacy_source` indexes, which both carry the
	 * ID, and the window from the primary key; the total is their sum, so the
	 * window counts are part of the total whatever commits in between.
	 * Above a cached $after it is one short primary-key range.
	 *
	 * @param int $after   Exclusive lower ID bound.
	 * @param int $through Inclusive upper ID bound.
	 * @param int $window  Exclusive lower ID bound of the window counts.
	 * @return array{total: int, copied: int, window_total: int, window_copied: int}|null
	 */
	public function totals( int $after, int $through, int $window ): ?array {
		$window_sql = 'SELECT COUNT(email_id) AS window_total, COUNT(legacy_id) AS window_copied FROM %i WHERE email_id > %d AND email_id <= %d';
		if ( $after > 0 ) {
			$row = self::quietly(
				$this->db,
				fn() => $this->db->get_row( $this->db->prepare( 'SELECT COUNT(email_id) AS total, COUNT(legacy_id) AS copied, COUNT(IF(email_id > %d, 1, NULL)) AS window_total, COUNT(IF(email_id > %d, legacy_id, NULL)) AS window_copied FROM %i WHERE email_id > %d AND email_id <= %d', $window, $window, $this->table(), $after, $through ), ARRAY_A )
			);
		} else {
			$total  = self::quietly( $this->db, fn() => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(email_id) FROM %i FORCE INDEX (created_gmt) WHERE email_id <= %d', $this->table(), $window ) ) );
			$copied = self::quietly( $this->db, fn() => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(email_id) FROM %i FORCE INDEX (legacy_source) WHERE legacy_id IS NOT NULL AND email_id <= %d', $this->table(), $window ) ) );
			$row    = self::quietly( $this->db, fn() => $this->db->get_row( $this->db->prepare( $window_sql, $this->table(), $window, $through ), ARRAY_A ) );
			if ( ! is_numeric( $total ) || ! is_numeric( $copied ) || ! is_array( $row ) || ! is_numeric( $row['window_total'] ?? null ) || ! is_numeric( $row['window_copied'] ?? null ) ) {
				return null;
			}
			$row['total']  = (int) $total + (int) $row['window_total'];
			$row['copied'] = (int) $copied + (int) $row['window_copied'];
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$counts = array();
		foreach ( array( 'total', 'copied', 'window_total', 'window_copied' ) as $key ) {
			if ( ! is_numeric( $row[ $key ] ?? null ) ) {
				return null;
			}
			$counts[ $key ] = (int) $row[ $key ];
		}

		return $counts;
	}

	/**
	 * Distinct sources of the newest emails, for the Source filter's list
	 * (D65); read through the date index, so it costs the same on any size of
	 * log. Null on a database error.
	 *
	 * @param int $limit Newest emails read.
	 * @return list<array{type: string, slug: string}>|null
	 */
	public function recent_sources( int $limit = 2000 ): ?array {
		$rows = self::quietly(
			$this->db,
			fn() => $this->db->get_results( $this->db->prepare( 'SELECT DISTINCT r.source_type, r.source_slug FROM ( SELECT source_type, source_slug FROM %i ORDER BY created_gmt DESC LIMIT %d ) r', $this->table(), max( 1, $limit ) ), ARRAY_A )
		);
		if ( ! is_array( $rows ) ) {
			return null;
		}
		$sources = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && is_string( $row['source_type'] ?? null ) && is_string( $row['source_slug'] ?? null ) ) {
				$sources[] = array(
					'type' => $row['source_type'],
					'slug' => $row['source_slug'],
				);
			}
		}

		return $sources;
	}

	/**
	 * Number of copied old rows (D35: part of the old-log total's fingerprint), or null on a database error.
	 */
	public function copied(): ?int {
		$total = self::quietly( $this->db, fn() => $this->db->get_var( $this->db->prepare( 'SELECT COUNT(email_id) FROM %i WHERE legacy_id IS NOT NULL', $this->table() ) ) );

		return is_numeric( $total ) ? (int) $total : null;
	}

	/**
	 * Deletes emails by ID; the number deleted, or null on a database error.
	 *
	 * @param int[] $ids Email IDs, each 1 to $max.
	 * @param int   $max Largest email ID that may be deleted.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function delete( array $ids, int $max ): ?int {
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = $this->db->prepare( "DELETE FROM %i WHERE email_id <= %d AND email_id IN ({$placeholders})", array_merge( array( $this->table(), $max ), $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %d placeholders.
		if ( null === $sql ) {
			return null;
		}
		$result = $this->db->query( $sql );

		return false === $result ? null : (int) $result;
	}

	/**
	 * Conditions after `WHERE …`, each starting with ` AND `.
	 *
	 * The date range is inclusive and in site time, as v1.1.6 compared its
	 * local `sent_date`, converted to UTC bounds on `created_gmt`.
	 *
	 * @param LogQuery $query     Validated query.
	 * @param string[] $requests  Request IDs with a stored failure.
	 * @param int[]    $failed    IDs of emails with the Failed label, used by the failed and logged statuses (D45) and Status conditions (D65).
	 * @param string[] $unmatched Requests with a failure no email of theirs carries: Failure in request (D65).
	 * @return array{0: literal-string, 1: list<string>}
	 *
	 * @phpstan-param list<string> $requests
	 * @phpstan-param list<string> $unmatched
	 */
	private function where( LogQuery $query, array $requests, array $failed = array(), array $unmatched = array() ): array {
		$sql    = '';
		$values = array();
		if ( null !== $query->start_date ) {
			$sql     .= ' AND created_gmt >= %s';
			$values[] = get_gmt_from_date( $query->start_date . ' 00:00:00' );
		}
		if ( null !== $query->end_date ) {
			$sql     .= ' AND created_gmt <= %s';
			$values[] = get_gmt_from_date( $query->end_date . ' 23:59:59' );
		}
		if ( null !== $query->request_id ) {
			$sql     .= ' AND request_id = %s';
			$values[] = $query->request_id;
		}
		if ( $query->with_failure ) {
			$requests = self::request_ids( $requests );
			if ( array() === $requests ) {
				$sql .= ' AND 1 = 0';
			} else {
				$sql   .= ' AND request_id IN (' . implode( ', ', array_fill( 0, count( $requests ), '%s' ) ) . ')';
				$values = array_merge( $values, $requests );
			}
		}
		$failed = self::email_ids( $failed );
		if ( 'failed' === $query->status || 'logged' === $query->status ) {
			if ( array() === $failed ) {
				$sql .= 'failed' === $query->status ? ' AND 1 = 0' : '';
			} else {
				$sql   .= ( 'failed' === $query->status ? ' AND email_id IN (' : ' AND email_id NOT IN (' ) . implode( ', ', array_fill( 0, count( $failed ), '%d' ) ) . ')';
				$values = array_merge( $values, array_map( 'strval', $failed ) );
			}
		}
		if ( null !== $query->search ) {
			$sql     .= ' AND ( subject LIKE %s';
			$values[] = '%' . $this->db->esc_like( $query->search ) . '%';
			$match    = $this->recipients_like( $query->search );
			if ( null !== $match ) {
				$sql   .= ' OR ' . $match[0];
				$values = array_merge( $values, $match[1] );
			}
			$sql .= ' )';
		}
		list( $filter_sql, $filter_values ) = $this->filter_sql( $query, $unmatched, $failed );

		return array( $sql . $filter_sql, array_merge( $values, $filter_values ) );
	}

	/**
	 * Distinct positive email IDs.
	 *
	 * @param int[] $ids IDs.
	 * @return list<int>
	 */
	private static function email_ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * SQL true when an email's Status badge is $status (D65), as the list
	 * labels it (LogList::marks()): Failed when its call was open at one of
	 * the newest failures, Failure in request when its request has a failure
	 * no email carries, Logged otherwise. New emails are never `old`.
	 *
	 * @param string   $status    `logged`, `failed`, `request` or `old`.
	 * @param string[] $unmatched Requests with a failure no email of theirs carries.
	 * @param int[]    $failed    IDs of emails with the Failed label.
	 * @return array{0: literal-string, 1: list<string>}
	 *
	 * @phpstan-param list<string> $unmatched
	 * @phpstan-param list<int> $failed
	 */
	private static function status_sql( string $status, array $unmatched, array $failed ): array {
		$requests  = self::request_ids( $unmatched );
		$is_failed = array() === $failed ? array( '( 1 = 0 )', array() ) : array( '( email_id IN (' . implode( ', ', array_fill( 0, count( $failed ), '%d' ) ) . ') )', array_map( 'strval', $failed ) );
		$in_failed = array() === $requests ? array( '( 1 = 0 )', array() ) : array( '( request_id IN (' . implode( ', ', array_fill( 0, count( $requests ), '%s' ) ) . ') )', $requests );

		return match ( $status ) {
			'failed'  => array( '( ' . $is_failed[0] . ' )', $is_failed[1] ),
			'request' => array( '( ' . $in_failed[0] . ' AND NOT ' . $is_failed[0] . ' )', array_merge( $in_failed[1], $is_failed[1] ) ),
			'logged'  => array( '( NOT ' . $in_failed[0] . ' AND NOT ' . $is_failed[0] . ' )', array_merge( $in_failed[1], $is_failed[1] ) ),
			default   => array( '( 1 = 0 )', array() ),
		};
	}

	/**
	 * Runs a read with database errors suppressed, so a missing or damaged
	 * table never prints an error; the caller sees null or an empty result.
	 *
	 * @param wpdb              $db   Connection.
	 * @param callable(): mixed $read Read.
	 */
	private static function quietly( wpdb $db, callable $read ): mixed {
		$suppress = $db->suppress_errors( true );
		try {
			return $read();
		} finally {
			$db->suppress_errors( $suppress );
		}
	}

	/**
	 * Distinct non-empty request IDs, at most LOOKUP_LIMIT.
	 *
	 * @param string[] $requests Request IDs.
	 * @return list<string>
	 *
	 * @phpstan-param list<string> $requests
	 */
	private static function request_ids( array $requests ): array {
		return array_slice( array_values( array_unique( array_filter( $requests, static fn( string $id ): bool => '' !== $id ) ) ), 0, self::LOOKUP_LIMIT );
	}

	/**
	 * Rows keyed by column name, skipping anything that is not a row.
	 *
	 * @param mixed $rows Result of get_results( …, ARRAY_A ).
	 * @return list<array<string, mixed>>
	 */
	private static function rows( mixed $rows ): array {
		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$list[] = self::columns( $row );
			}
		}

		return $list;
	}

	/**
	 * Filter clauses grouped in one parenthesized expression (D27).
	 *
	 * `subject` and `message` compare the stored text, the email as it was sent
	 * (D40), not the sanitized text v1 displays: a subject stored as
	 * `Hello <b>World</b>` matches `<b>World`, not `Hello World`.
	 *
	 * `to_email` compares the recipients as v1 displays them: the list joined
	 * with ", ", with up to three spaces around each recipient ignored (core's
	 * string form `a@x, b@x` is stored as `["a@x"," b@x"]`). The value is
	 * compared in its JSON-escaped form, as the list is stored. Other
	 * whitespace around a recipient (tabs, line breaks, more spaces) is
	 * compared as stored.
	 *
	 * Source and Status conditions (D65) compare the stored source and the
	 * Status badge; `old` matches no new email.
	 *
	 * @param LogQuery $query     Validated query.
	 * @param string[] $unmatched Requests with a failure no email of theirs carries.
	 * @param int[]    $failed    IDs of emails with the Failed label.
	 * @return array{0: literal-string, 1: list<string>}
	 *
	 * @phpstan-param list<string> $unmatched
	 * @phpstan-param list<int> $failed
	 */
	private function filter_sql( LogQuery $query, array $unmatched = array(), array $failed = array() ): array {
		$clauses = array();
		$values  = array();
		foreach ( $query->filters as $filter ) {
			$operator = match ( $filter['operator'] ) {
				'LIKE'     => 'LIKE',
				'NOT LIKE' => 'NOT LIKE',
				'!='       => '!=',
				default    => '=',
			};
			$like    = str_contains( $operator, 'LIKE' );
			$negated = str_starts_with( $operator, 'NOT' ) || '!=' === $operator;
			if ( 'status' === $filter['key'] ) {
				list( $match, $match_values ) = self::status_sql( $filter['value'], $unmatched, $failed );
				$clauses[]                    = $negated ? '( NOT ' . $match . ' )' : $match;
				$values                       = array_merge( $values, $match_values );
				continue;
			}
			if ( 'source' === $filter['key'] ) {
				$parts = explode( ':', $filter['value'], 2 );
				if ( 2 !== count( $parts ) ) {
					$clauses[] = $negated ? '( 1 = 1 )' : '( 1 = 0 )';
					continue;
				}
				$clauses[] = ( $negated ? '( NOT ' : '( ' ) . '( source_type = %s AND source_slug = %s ) )';
				$values[]  = $parts[0];
				$values[]  = $parts[1];
				continue;
			}
			if ( 'to_email' !== $filter['key'] ) {
				$column    = 'subject' === $filter['key'] ? 'subject' : 'message';
				$clauses[] = '( ' . $column . ' ' . $operator . ' %s )';
				$values[]  = $like ? '%' . $this->db->esc_like( $filter['value'] ) . '%' : $filter['value'];
				continue;
			}

			if ( $like ) {
				$match = $this->recipients_like( $filter['value'] );
				if ( null === $match ) {
					$clauses[] = $negated ? '( 1 = 1 )' : '( 1 = 0 )';
					continue;
				}
				$clauses[] = $negated ? '( NOT ' . $match[0] . ' )' : $match[0];
				$values    = array_merge( $values, $match[1] );
				continue;
			}

			$match = $this->recipients_equal( $filter['value'] );
			if ( null === $match ) {
				$clauses[] = $negated ? '( 1 = 1 )' : '( 1 = 0 )';
				continue;
			}
			$clauses[] = $negated ? '( NOT ' . $match[0] . ' )' : $match[0];
			$values    = array_merge( $values, $match[1] );
		}
		if ( array() === $clauses ) {
			return array( '', array() );
		}
		$relation = 'OR' === $query->relation ? ' OR ' : ' AND ';

		return array( ' AND ( ' . implode( $relation, $clauses ) . ' )', $values );
	}

	/**
	 * Runs of printable ASCII without space, comma, `"`, `\`, `[` or `]`.
	 *
	 * Inside a recipient, the list as v1 shows it (RECIPIENTS_AS_SHOWN, D40)
	 * keeps the stored, JSON-escaped text. Such a run holds none of the
	 * characters that differ between the two (the brackets, quotes and
	 * separators of the stored JSON, the trimmed spaces, the backslash of an
	 * escape), and under the supported collations none of its characters
	 * equals one of them; only ASCII, as Unicode collations equate fullwidth
	 * `［` and `＂` with `[` and `"` (PR #59 F1). So wherever LIKE finds the run
	 * in the shown list, the same characters are in the stored list.
	 */
	private const SAFE_RUN = '/[\x21\x23-\x2B\x2D-\x5A\x5E-\x7E]+/';

	/**
	 * Most safe runs in one condition: any subset is still a necessary condition.
	 */
	private const MAX_RUNS = 8;

	/**
	 * SQL true when the recipients as v1 shows them (D40) contain $value, or
	 * null when $value cannot be stored (invalid UTF-8).
	 *
	 * RECIPIENTS_AS_SHOWN rebuilds the shown list on every row, about three
	 * times the cost of 1.1.6's plain LIKE on 100,000 emails. A value that is
	 * one safe run (SAFE_RUN) is found in the stored list exactly when it is
	 * found in the shown list, so the full expression is skipped. Any other
	 * value (with a space, say) first needs each of its safe runs in the
	 * stored list, a cheap check that rules out almost every row; the full
	 * expression decides the rest.
	 *
	 * @param string $value Value to find.
	 * @return array{0: literal-string, 1: list<string>}|null
	 */
	private function recipients_like( string $value ): ?array {
		$encoded = self::json( $value );
		if ( null === $encoded ) {
			return null;
		}
		$inner   = substr( $encoded, 1, -1 );
		$pattern = '%' . $this->db->esc_like( $inner ) . '%';
		$runs    = $this->safe_runs( $inner );
		if ( '' === $inner || array( $inner ) === $runs ) {
			return array( '( recipients LIKE %s )', array( $pattern ) );
		}
		if ( array() === $runs ) {
			return array( '( ' . self::RECIPIENTS_AS_SHOWN . ' LIKE %s )', array( $pattern ) );
		}

		return array(
			'( ' . implode( ' AND ', array_fill( 0, count( $runs ), 'recipients LIKE %s' ) ) . ' AND ' . self::RECIPIENTS_AS_SHOWN . ' LIKE %s )',
			array_merge( array_map( fn( string $run ): string => '%' . $this->db->esc_like( $run ) . '%', $runs ), array( $pattern ) ),
		);
	}

	/**
	 * SQL true when the recipients as v1 shows them (D40) equal $value, or
	 * null when $value cannot be stored (invalid UTF-8).
	 *
	 * Equality is looser than LIKE under Unicode collations (`ß` = `ss` but
	 * `ß` does not match LIKE `%ss%`), so the LIKE check on safe runs only
	 * applies to rows whose stored list is ASCII without DEL. There every
	 * character has one weight, so a shown list equal to $value holds each of
	 * its safe runs. Rows with any other character use the full expression.
	 *
	 * @param string $value Value to compare.
	 * @return array{0: literal-string, 1: list<string>}|null
	 */
	private function recipients_equal( string $value ): ?array {
		$encoded = self::json( $value );
		if ( null === $encoded ) {
			return null;
		}
		$inner = substr( $encoded, 1, -1 );
		$runs  = $this->safe_runs( $inner );
		if ( array() === $runs ) {
			return array( '( ' . self::RECIPIENTS_AS_SHOWN . ' = %s )', array( $inner ) );
		}

		return array(
			'( ( LENGTH( recipients ) <> CHAR_LENGTH( recipients ) OR LOCATE( CHAR(127 USING utf8mb4), recipients ) > 0 OR ( ' . implode( ' AND ', array_fill( 0, count( $runs ), 'recipients LIKE %s' ) ) . ' ) ) AND ' . self::RECIPIENTS_AS_SHOWN . ' = %s )',
			array_merge( array_map( fn( string $run ): string => '%' . $this->db->esc_like( $run ) . '%', $runs ), array( $inner ) ),
		);
	}

	/**
	 * The longest distinct safe runs (SAFE_RUN) of $text, at most MAX_RUNS.
	 *
	 * @param string $text JSON-escaped value.
	 * @return list<string>
	 */
	private function safe_runs( string $text ): array {
		preg_match_all( self::SAFE_RUN, $text, $found );
		$runs = array_values( array_unique( $found[0] ) );
		usort( $runs, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		return array_slice( $runs, 0, self::MAX_RUNS );
	}

	/**
	 * A row keyed by column name.
	 *
	 * @param array<mixed> $row Row as wpdb returns it (ARRAY_A).
	 * @return array<string, mixed>
	 */
	private static function columns( array $row ): array {
		$out = array();
		foreach ( $row as $column => $value ) {
			$out[ (string) $column ] = $value;
		}

		return $out;
	}

	/**
	 * JSON text in the form capture stores (D34), or null when the value is not valid UTF-8.
	 *
	 * @param string|list<string> $value Value.
	 */
	private static function json( string|array $value ): ?string {
		try {
			return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must match capture's encoding exactly; wp_json_encode() re-encodes invalid UTF-8.
		} catch ( \JsonException ) {
			return null;
		}
	}
}
