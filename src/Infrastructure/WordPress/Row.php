<?php
/**
 * Typed access to database row values (ported from the Phase 0B-2 proof).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

/**
 * Reads one column of a wpdb row (an array of mixed values) as the scalar
 * type the schema guarantees, treating anything else as empty.
 */
final class Row {

	/**
	 * Column value as a string ('' for missing or non-scalar values).
	 *
	 * @param array<mixed> $row    Row.
	 * @param string       $column Column name.
	 */
	public static function str( array $row, string $column ): string {
		$value = $row[ $column ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Column value as a string, or null when SQL NULL.
	 *
	 * @param array<mixed> $row    Row.
	 * @param string       $column Column name.
	 */
	public static function nullable_str( array $row, string $column ): ?string {
		return null === ( $row[ $column ] ?? null ) ? null : self::str( $row, $column );
	}

	/**
	 * Column value as an integer (0 for missing or non-numeric values).
	 *
	 * @param array<mixed> $row    Row.
	 * @param string       $column Column name.
	 */
	public static function int( array $row, string $column ): int {
		$value = $row[ $column ] ?? 0;

		return is_numeric( $value ) ? (int) $value : 0;
	}
}
