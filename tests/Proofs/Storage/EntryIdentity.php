<?php
/**
 * Identity keys for legacy entries (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Proofs\Storage;

/**
 * Derives identity keys from the bytes actually stored in a legacy row.
 *
 * Legacy rows are never updated after insert, so a key over immutable stored
 * fields detects a reused or restored ID: the new row has different values and
 * therefore a different key. Two tiers:
 * - entry_key: id, to_email, subject, sent_date, captured_gmt. Cheap enough to
 *   compare inside the list JOIN (SQL_EXPRESSION computes the same value).
 * - content_hash: message and headers, checked before showing detail or
 *   linking a retry, where the full row is read anyway.
 */
final class EntryIdentity {

	/**
	 * Field separator: ASCII unit separator, never present in legacy values.
	 */
	private const SEPARATOR = "\x1f";

	/**
	 * SQL expression equal to entry_key() for alias `e`.
	 */
	public const SQL_EXPRESSION = 'SHA2(CONCAT_WS(CHAR(31), e.id, e.to_email, e.subject, e.sent_date, e.captured_gmt), 256)';

	/**
	 * Identity key over the immutable list fields of a stored legacy row.
	 *
	 * @param array<mixed> $row Legacy row as stored (wpdb ARRAY_A row).
	 */
	public static function entry_key( array $row ): string {
		return hash(
			'sha256',
			implode(
				self::SEPARATOR,
				array(
					Row::str( $row, 'id' ),
					Row::str( $row, 'to_email' ),
					Row::str( $row, 'subject' ),
					Row::str( $row, 'sent_date' ),
					Row::str( $row, 'captured_gmt' ),
				)
			)
		);
	}

	/**
	 * Hash of the stored message body and headers.
	 *
	 * @param array<mixed> $row Legacy row as stored (wpdb ARRAY_A row).
	 */
	public static function content_hash( array $row ): string {
		return hash( 'sha256', Row::str( $row, 'message' ) . self::SEPARATOR . Row::str( $row, 'headers' ) );
	}
}
