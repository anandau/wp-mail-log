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
 * One prepared INSERT per captured email, and the reads and deletes the v1
 * routes need (D37). Every read and delete takes an upper email ID bound, so
 * an email without a v1 ID is never listed, found or deleted through v1.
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

		return 1 === $inserted && $this->db->insert_id > 0 ? (int) $this->db->insert_id : null;
	}

	/**
	 * Columns a read returns.
	 */
	private const READ_COLUMNS = 'email_id, created_gmt, recipients, subject, message, headers, attachments, embeds';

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
		list( $filter_sql, $filter_values ) = $this->filter_sql( $query );
		$where                              = array(
			$this->table(),
			$max,
			get_gmt_from_date( $query->start_date . ' 00:00:00' ),
			get_gmt_from_date( $query->end_date . ' 23:59:59' ),
		);

		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT ' . self::READ_COLUMNS . " FROM %i WHERE email_id <= %d AND created_gmt >= %s AND created_gmt <= %s{$filter_sql} ORDER BY email_id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $filter_sql holds only allowlisted columns, operators and placeholders.
				array_merge( $where, $filter_values, array( $query->page_size, $query->page_size * $query->page_index ) )
			),
			ARRAY_A
		);

		$total = $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(email_id) FROM %i WHERE email_id <= %d AND created_gmt >= %s AND created_gmt <= %s{$filter_sql}", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See above.
				array_merge( $where, $filter_values )
			)
		);

		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$list[] = self::columns( $row );
			}
		}

		return array(
			'rows'      => $list,
			'total'     => is_scalar( $total ) ? (string) $total : null,
			'row_count' => (int) $this->db->num_rows,
		);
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
	 * @param LogQuery $query Validated query.
	 * @return array{0: literal-string, 1: list<string>}
	 */
	private function filter_sql( LogQuery $query ): array {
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
			if ( 'to_email' !== $filter['key'] ) {
				$column    = 'subject' === $filter['key'] ? 'subject' : 'message';
				$clauses[] = '( ' . $column . ' ' . $operator . ' %s )';
				$values[]  = $like ? '%' . $this->db->esc_like( $filter['value'] ) . '%' : $filter['value'];
				continue;
			}

			$encoded = self::json( $filter['value'] );
			if ( null === $encoded ) {
				$clauses[] = $negated ? '( 1 = 1 )' : '( 1 = 0 )';
				continue;
			}
			$inner     = substr( $encoded, 1, -1 );
			$clauses[] = '( ' . self::RECIPIENTS_AS_SHOWN . ' ' . $operator . ' %s )';
			$values[]  = $like ? '%' . $this->db->esc_like( $inner ) . '%' : $inner;
		}
		if ( array() === $clauses ) {
			return array( '', array() );
		}
		$relation = 'OR' === $query->relation ? ' OR ' : ' AND ';

		return array( ' AND ( ' . implode( $relation, $clauses ) . ' )', $values );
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
