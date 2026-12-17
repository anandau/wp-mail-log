<?php
/**
 * Identity key for legacy entries (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Proofs\Storage;

/**
 * Derives one identity key from every stored column of a legacy row.
 *
 * Legacy rows are never updated after insert, so any difference in any stored
 * byte means a different email (for example an ID reused after deletion or a
 * restore). Each column is length-framed ("N" for NULL, otherwise
 * "S<bytes>:<value>"), so moving bytes between adjacent columns changes the
 * key. SQL_EXPRESSION computes the same value in MySQL for alias `e`, so the
 * list JOIN verifies full identity for every page row (D15 B).
 *
 * A byte-identical row (for example a restore of the same backup) has the same
 * key by design: it is the same record.
 */
final class EntryIdentity {

	/**
	 * Legacy columns covered by the key, in order.
	 */
	public const COLUMNS = array( 'id', 'to_email', 'subject', 'message', 'headers', 'attachments', 'sent_date', 'captured_gmt', 'attachments_file' );

	/**
	 * SQL expression equal to key() for alias `e`.
	 */
	public const SQL_EXPRESSION = "SHA2(CONCAT(IF(e.id IS NULL, 'N', CONCAT('S', LENGTH(e.id), ':', e.id)), IF(e.to_email IS NULL, 'N', CONCAT('S', LENGTH(e.to_email), ':', e.to_email)), IF(e.subject IS NULL, 'N', CONCAT('S', LENGTH(e.subject), ':', e.subject)), IF(e.message IS NULL, 'N', CONCAT('S', LENGTH(e.message), ':', e.message)), IF(e.headers IS NULL, 'N', CONCAT('S', LENGTH(e.headers), ':', e.headers)), IF(e.attachments IS NULL, 'N', CONCAT('S', LENGTH(e.attachments), ':', e.attachments)), IF(e.sent_date IS NULL, 'N', CONCAT('S', LENGTH(e.sent_date), ':', e.sent_date)), IF(e.captured_gmt IS NULL, 'N', CONCAT('S', LENGTH(e.captured_gmt), ':', e.captured_gmt)), IF(e.attachments_file IS NULL, 'N', CONCAT('S', LENGTH(e.attachments_file), ':', e.attachments_file))), 256)";

	/**
	 * Identity key over all stored columns of a legacy row.
	 *
	 * @param array<mixed> $row Legacy row as stored (wpdb ARRAY_A row).
	 */
	public static function key( array $row ): string {
		$framed = '';
		foreach ( self::COLUMNS as $column ) {
			$value   = Row::nullable_str( $row, $column );
			$framed .= null === $value ? 'N' : 'S' . strlen( $value ) . ':' . $value;
		}

		return hash( 'sha256', $framed );
	}
}
