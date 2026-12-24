<?php
/**
 * Validated list query for the v1 and v2 logs routes.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Logs;

/**
 * Parses v1 request parameters with the v1.1.6 semantics, plus the D27 fixes:
 * a bounded page size and a missing pageIndex treated as 0. v2 parameters are
 * validated by the route schema; v2 dates are optional, and v2 adds the
 * request and "requests with a failure" filters (D38), a quick search over
 * To and Subject, a status (D45), and Source and Status conditions (D65).
 *
 * A Source condition's value is `type:slug` as stored (`core:wordpress`,
 * `plugin:woocommerce`, `unknown:`), or `old` for old-table rows. A Status
 * condition's value is the badge the list shows: `logged`, `failed`,
 * `request` (Failure in request) or `old`. Both take only `=` and `!=`.
 */
final class LogQuery {

	public const MAX_PAGE_SIZE = 100;
	public const KEYS          = array( 'to_email', 'subject', 'message' );
	public const V2_KEYS       = array( 'to_email', 'subject', 'message', 'source', 'status' );
	public const STATUS_VALUES = array( 'logged', 'failed', 'request', 'old' );
	public const SOURCE_TYPES  = array( 'core', 'plugin', 'mu-plugin', 'theme', 'unknown' );
	public const OPERATORS     = array( 'LIKE', 'NOT LIKE', '=', '!=' );
	public const STATUSES      = array( 'all', 'logged', 'failed', 'old' );
	public const SEARCH_MAX    = 200;

	/**
	 * Creates a query.
	 *
	 * @param string|null                                               $start_date   Y-m-d site time, inclusive; null for no lower bound (v2 only).
	 * @param string|null                                               $end_date     Y-m-d site time, inclusive; null for no upper bound (v2 only).
	 * @param int                                                       $page_size    0–MAX_PAGE_SIZE.
	 * @param int                                                       $page_index   Zero-based page.
	 * @param list<array{key: string, operator: string, value: string}> $filters      Allowlisted clauses.
	 * @param 'AND'|'OR'                                                $relation     Clause relation.
	 * @param string|null                                               $request_id   Only emails from this request (v2, D38).
	 * @param bool                                                      $with_failure Only emails from requests with a stored failure (v2, D38).
	 * @param string|null                                               $search       Text that To or Subject must contain, AND-ed with the rest (v2, D45).
	 * @param 'all'|'logged'|'failed'|'old'                             $status       Which rows (v2, D45): every row; new emails without the Failed label; new emails with it; old rows only.
	 */
	private function __construct(
		public readonly ?string $start_date,
		public readonly ?string $end_date,
		public readonly int $page_size,
		public readonly int $page_index,
		public readonly array $filters,
		public readonly string $relation,
		public readonly ?string $request_id = null,
		public readonly bool $with_failure = false,
		public readonly ?string $search = null,
		public readonly string $status = 'all',
	) {}

	/**
	 * Parses v2 parameters that the route schema has already type-checked.
	 *
	 * @param array<mixed> $params Request parameters.
	 */
	public static function from_v2( array $params ): self {
		$per_page = absint( self::scalar( $params['per_page'] ?? 20 ) );
		$page     = max( 1, absint( self::scalar( $params['page'] ?? 1 ) ) );
		$request  = self::scalar( $params['request'] ?? '' );
		$search   = trim( self::scalar( $params['search'] ?? '' ) );
		$status   = self::scalar( $params['status'] ?? 'all' );

		return new self(
			self::v2_date( $params['start_date'] ?? null ),
			self::v2_date( $params['end_date'] ?? null ),
			max( 1, min( self::MAX_PAGE_SIZE, $per_page ) ),
			$page - 1,
			self::filters( $params['filter'] ?? array(), self::V2_KEYS ),
			'OR' === ( $params['relation'] ?? '' ) ? 'OR' : 'AND',
			1 === preg_match( '/^[0-9a-f]{32}$/D', $request ) ? $request : null,
			in_array( $params['with_failure'] ?? false, array( true, 1, '1', 'true' ), true ),
			'' === $search ? null : mb_substr( $search, 0, self::SEARCH_MAX ),
			in_array( $status, self::STATUSES, true ) ? $status : 'all'
		);
	}

	/**
	 * Whether the query narrows the list beyond paging.
	 */
	public function narrowed(): bool {
		return null !== $this->start_date || null !== $this->end_date || array() !== $this->filters || null !== $this->request_id || $this->with_failure || null !== $this->search || 'all' !== $this->status;
	}

	/**
	 * Whether the query needs the IDs of emails with the Failed label: the
	 * failed and logged statuses (D45) and any Status condition (D65).
	 */
	public function uses_failures(): bool {
		return in_array( $this->status, array( 'failed', 'logged' ), true ) || in_array( 'status', array_column( $this->filters, 'key' ), true );
	}

	/**
	 * Whether every match must be a Failed or Failure-in-request email (D65):
	 * few rows, found by key rather than by walking the date index.
	 */
	public function selective_status(): bool {
		if ( 'AND' !== $this->relation ) {
			return false;
		}
		foreach ( $this->filters as $filter ) {
			if ( 'status' === $filter['key'] && '=' === $filter['operator'] && in_array( $filter['value'], array( 'failed', 'request' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether new emails can match: every status but "old" (D45).
	 */
	public function includes_new(): bool {
		return 'old' !== $this->status;
	}

	/**
	 * Whether old log rows can match: they have no request ID and never a failure (D38).
	 */
	public function includes_old_log(): bool {
		return null === $this->request_id && ! $this->with_failure && in_array( $this->status, array( 'all', 'old' ), true );
	}

	/**
	 * A v2 date: a valid Y-m-d, or null.
	 *
	 * @param mixed $value Parameter.
	 */
	private static function v2_date( mixed $value ): ?string {
		$text = self::scalar( $value );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return null;
		}

		return $text;
	}

	/**
	 * Parses v1 JSON parameters.
	 *
	 * @param array<mixed> $params Request JSON.
	 * @param int          $now    Current Unix time.
	 */
	public static function from_v1( array $params, int $now ): self {
		$relation = $params['filterRelation'] ?? '';

		return new self(
			self::date( $params['startDate'] ?? null, $now - 30 * DAY_IN_SECONDS ),
			self::date( $params['endDate'] ?? null, $now ),
			min( self::MAX_PAGE_SIZE, absint( self::scalar( $params['pageSize'] ?? 0 ) ) ),
			absint( self::scalar( $params['pageIndex'] ?? 0 ) ),
			self::filters( $params['filter'] ?? array() ),
			'OR' === $relation ? 'OR' : 'AND'
		);
	}

	/**
	 * Allowlisted filter clauses; anything else is dropped.
	 *
	 * @param mixed    $raw  Filter parameter.
	 * @param string[] $keys Allowed keys: v1 has only the text fields.
	 * @return list<array{key: string, operator: string, value: string}>
	 */
	private static function filters( mixed $raw, array $keys = self::KEYS ): array {
		$filters = array();
		foreach ( is_array( $raw ) ? $raw : array() as $clause ) {
			if ( ! is_array( $clause ) ) {
				continue;
			}
			$key      = $clause['key'] ?? '';
			$operator = $clause['operator'] ?? '';
			$value    = $clause['value'] ?? '';
			if ( ! in_array( $key, $keys, true ) || ! in_array( $operator, self::OPERATORS, true ) ) {
				continue;
			}
			$value = is_scalar( $value ) ? (string) $value : '';
			if ( in_array( $key, array( 'source', 'status' ), true ) && ( ! in_array( $operator, array( '=', '!=' ), true ) || ! self::listed( $key, $value ) ) ) {
				continue;
			}
			$filters[] = array(
				'key'      => $key,
				'operator' => $operator,
				'value'    => $value,
			);
		}

		return $filters;
	}

	/**
	 * Whether a Source or Status condition's value is one the list can show.
	 *
	 * @param string $key   `source` or `status`.
	 * @param string $value Value.
	 */
	private static function listed( string $key, string $value ): bool {
		if ( 'status' === $key ) {
			return in_array( $value, self::STATUS_VALUES, true );
		}
		return 'old' === $value || self::valid_source( $value );
	}

	/**
	 * Whether a value is a stored source, `type:slug` (D65).
	 *
	 * @param string $value Value.
	 */
	public static function valid_source( string $value ): bool {
		$parts = explode( ':', $value, 2 );

		return 2 === count( $parts ) && in_array( $parts[0], self::SOURCE_TYPES, true ) && strlen( $parts[1] ) <= 100 && ( 'unknown' === $parts[0] ? '' === $parts[1] : 1 === preg_match( '/^[a-z0-9_\-]+$/D', $parts[1] ) );
	}

	/**
	 * A date parameter as Y-m-d, defaulting when empty (v1.1.6 semantics).
	 *
	 * @param mixed $value    Parameter.
	 * @param int   $fallback Unix time used when the parameter is empty.
	 */
	private static function date( mixed $value, int $fallback ): string {
		if ( null === $value || '' === $value || false === $value || 0 === $value || '0' === $value || array() === $value ) {
			return gmdate( 'Y-m-d', $fallback );
		}

		return gmdate( 'Y-m-d', (int) strtotime( sanitize_text_field( self::scalar( $value ) ) ) );
	}

	/**
	 * String form of a scalar parameter.
	 *
	 * @param mixed $value Parameter.
	 */
	private static function scalar( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
