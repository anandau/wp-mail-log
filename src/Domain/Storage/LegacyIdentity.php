<?php
/**
 * Identity key of an old log row (D35).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Storage;

/**
 * The key proven in 0B-2 (`tests/Proofs/Storage/EntryIdentity.php`): SHA-256
 * hex over the nine stored legacy columns in table order, each framed as `N`
 * when NULL, otherwise `S<bytes>:<value>`. A copied row stores it in
 * `wml_emails.legacy_key`; an old row counts as copied only when a row with its
 * `legacy_id` and this key, recomputed from the row as it is now, exists.
 */
final class LegacyIdentity {

	/**
	 * Columns covered, in order.
	 */
	public const COLUMNS = array( 'id', 'to_email', 'subject', 'message', 'headers', 'attachments', 'sent_date', 'captured_gmt', 'attachments_file' );

	/**
	 * The same key in MySQL, for an old-table row with alias `e`.
	 */
	public const SQL_EXPRESSION = "SHA2(CONCAT(IF(e.id IS NULL, 'N', CONCAT('S', LENGTH(e.id), ':', e.id)), IF(e.to_email IS NULL, 'N', CONCAT('S', LENGTH(e.to_email), ':', e.to_email)), IF(e.subject IS NULL, 'N', CONCAT('S', LENGTH(e.subject), ':', e.subject)), IF(e.message IS NULL, 'N', CONCAT('S', LENGTH(e.message), ':', e.message)), IF(e.headers IS NULL, 'N', CONCAT('S', LENGTH(e.headers), ':', e.headers)), IF(e.attachments IS NULL, 'N', CONCAT('S', LENGTH(e.attachments), ':', e.attachments)), IF(e.sent_date IS NULL, 'N', CONCAT('S', LENGTH(e.sent_date), ':', e.sent_date)), IF(e.captured_gmt IS NULL, 'N', CONCAT('S', LENGTH(e.captured_gmt), ':', e.captured_gmt)), IF(e.attachments_file IS NULL, 'N', CONCAT('S', LENGTH(e.attachments_file), ':', e.attachments_file))), 256)";

	/**
	 * The key of a row as stored.
	 *
	 * @param array<mixed> $row Row (wpdb ARRAY_A); a missing or SQL NULL column is framed as `N`.
	 */
	public static function key( array $row ): string {
		$framed = '';
		foreach ( self::COLUMNS as $column ) {
			$value = $row[ $column ] ?? null;
			if ( null === $value ) {
				$framed .= 'N';
				continue;
			}
			$text    = is_scalar( $value ) ? (string) $value : '';
			$framed .= 'S' . strlen( $text ) . ':' . $text;
		}

		return hash( 'sha256', $framed );
	}
}
