<?php
/**
 * Validated list query for the v1 logs route.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Logs;

/**
 * Parses v1 request parameters with the v1.1.6 semantics, plus the D27 fixes:
 * a bounded page size and a missing pageIndex treated as 0.
 */
final class LogQuery {

	public const MAX_PAGE_SIZE = 100;
	public const KEYS          = array( 'to_email', 'subject', 'message' );
	public const OPERATORS     = array( 'LIKE', 'NOT LIKE', '=', '!=' );

	/**
	 * Creates a query.
	 *
	 * @param string                                                    $start_date Y-m-d, inclusive.
	 * @param string                                                    $end_date   Y-m-d, inclusive.
	 * @param int                                                       $page_size  0–MAX_PAGE_SIZE.
	 * @param int                                                       $page_index Zero-based page.
	 * @param list<array{key: string, operator: string, value: string}> $filters    Allowlisted clauses.
	 * @param 'AND'|'OR'                                                $relation   Clause relation.
	 */
	private function __construct(
		public readonly string $start_date,
		public readonly string $end_date,
		public readonly int $page_size,
		public readonly int $page_index,
		public readonly array $filters,
		public readonly string $relation,
	) {}

	/**
	 * Parses v1 JSON parameters.
	 *
	 * @param array<mixed> $params Request JSON.
	 * @param int          $now    Current Unix time.
	 */
	public static function from_v1( array $params, int $now ): self {
		$relation = $params['filterRelation'] ?? '';
		$filters  = array();
		$raw      = $params['filter'] ?? array();
		foreach ( is_array( $raw ) ? $raw : array() as $clause ) {
			if ( ! is_array( $clause ) ) {
				continue;
			}
			$key      = $clause['key'] ?? '';
			$operator = $clause['operator'] ?? '';
			$value    = $clause['value'] ?? '';
			if ( ! in_array( $key, self::KEYS, true ) || ! in_array( $operator, self::OPERATORS, true ) ) {
				continue;
			}
			$filters[] = array(
				'key'      => $key,
				'operator' => $operator,
				'value'    => is_scalar( $value ) ? (string) $value : '',
			);
		}

		return new self(
			self::date( $params['startDate'] ?? null, $now - 30 * DAY_IN_SECONDS ),
			self::date( $params['endDate'] ?? null, $now ),
			min( self::MAX_PAGE_SIZE, absint( self::scalar( $params['pageSize'] ?? 0 ) ) ),
			absint( self::scalar( $params['pageIndex'] ?? 0 ) ),
			$filters,
			'OR' === $relation ? 'OR' : 'AND'
		);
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
