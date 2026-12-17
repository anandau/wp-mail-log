<?php
/**
 * Prototype write path for legacy rows plus companion details (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Proofs\Storage;

use wpdb;

/**
 * Writes one attempt as a legacy-format row and, when the companion table is
 * verified ready, a details row keyed by the new legacy ID and its identity key.
 *
 * - The legacy row is the source of truth and is written first in the exact
 *   v1.1.6 format, so a downgraded plugin still lists it.
 * - Details are attached only to an ID returned by this call's own successful
 *   insert, never to a previous insert ID.
 * - Identity keys are computed from the row as read back, i.e. the stored bytes.
 * - Outcome updates use the attempt UUID, never "last inserted ID".
 * - Nothing here throws; storage failures are returned to the caller.
 */
final class AttemptWriter {

	/**
	 * Creates a writer.
	 *
	 * @param wpdb        $db          Database connection.
	 * @param Provisioner $provisioner Readiness source for the companion table.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly Provisioner $provisioner,
	) {}

	/**
	 * Writes the legacy row and, if storage is ready, a pending details row.
	 *
	 * @param array<string, string> $legacy_row   Values for the v1.1.6 columns (to_email, subject, message, headers, attachments, sent_date, captured_gmt, attachments_file).
	 * @param string                $attempt_uuid Request-local attempt UUID.
	 * @param string                $captured_gmt Capture time in UTC (Y-m-d H:i:s).
	 * @param array<string, string> $source       Optional source_type, source_slug, source_confidence, context.
	 * @return array{legacy_id: int, details: bool, reason: string}
	 */
	public function record( array $legacy_row, string $attempt_uuid, string $captured_gmt, array $source = array() ): array {
		$legacy_table = $this->db->prefix . 'wml_entries';

		$suppress = $this->db->suppress_errors( true );
		$inserted = $this->db->insert( $legacy_table, $legacy_row );
		$this->db->suppress_errors( $suppress );

		$id = (int) $this->db->insert_id;
		if ( 1 !== $inserted || $id <= 0 ) {
			return array(
				'legacy_id' => 0,
				'details'   => false,
				'reason'    => 'legacy_insert_failed',
			);
		}

		if ( ! $this->provisioner->is_ready() ) {
			return array(
				'legacy_id' => $id,
				'details'   => false,
				'reason'    => 'details_not_ready',
			);
		}

		$stored = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $legacy_table, $id ),
			ARRAY_A
		);
		if ( ! is_array( $stored ) ) {
			return array(
				'legacy_id' => $id,
				'details'   => false,
				'reason'    => 'legacy_row_unreadable',
			);
		}

		$suppress = $this->db->suppress_errors( true );
		$written  = $this->db->insert(
			$this->provisioner->table(),
			array(
				'entry_id'          => $id,
				'entry_key'         => EntryIdentity::entry_key( $stored ),
				'content_hash'      => EntryIdentity::content_hash( $stored ),
				'attempt_uuid'      => $attempt_uuid,
				'status'            => 'pending',
				'captured_gmt'      => $captured_gmt,
				'source_type'       => $source['source_type'] ?? null,
				'source_slug'       => $source['source_slug'] ?? null,
				'source_confidence' => $source['source_confidence'] ?? null,
				'context'           => $source['context'] ?? null,
			)
		);
		$this->db->suppress_errors( $suppress );

		return array(
			'legacy_id' => $id,
			'details'   => 1 === $written,
			'reason'    => 1 === $written ? '' : 'details_insert_failed',
		);
	}

	/**
	 * Records a terminal outcome for a pending attempt, matched by UUID only.
	 *
	 * @param string      $attempt_uuid  Attempt UUID.
	 * @param string      $status        sent|failed|externally_handled|unknown.
	 * @param string      $reason        Machine-readable reason.
	 * @param string|null $error_code    Bounded error code.
	 * @param string|null $error_message Redacted, bounded error message.
	 * @param string      $completed_gmt Completion time in UTC.
	 * @param int         $duration_ms   Measured duration in milliseconds.
	 * @return bool Whether exactly one pending attempt was updated.
	 */
	public function complete( string $attempt_uuid, string $status, string $reason, ?string $error_code, ?string $error_message, string $completed_gmt, int $duration_ms ): bool {
		if ( ! $this->provisioner->is_ready() ) {
			return false;
		}

		$sql = $this->db->prepare(
			'UPDATE %i SET status = %s, status_reason = %s, error_code = %s, error_message = %s, completed_gmt = %s, duration_ms = %d WHERE attempt_uuid = %s AND status = %s',
			$this->provisioner->table(),
			$status,
			$reason,
			$error_code,
			null === $error_message ? null : mb_substr( $error_message, 0, 255 ),
			$completed_gmt,
			max( 0, $duration_ms ),
			$attempt_uuid,
			'pending'
		);
		if ( null === $sql ) {
			return false;
		}

		$suppress = $this->db->suppress_errors( true );
		$updated  = $this->db->query( $sql );
		$this->db->suppress_errors( $suppress );

		return 1 === $updated;
	}
}
