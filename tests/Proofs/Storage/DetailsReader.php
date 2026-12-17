<?php
/**
 * Prototype read path joining legacy rows with verified details (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Proofs\Storage;

use wpdb;

/**
 * Reads legacy entries with the details row whose identity key matches.
 *
 * A details row joins only when both entry_id and entry_key match the
 * current legacy row, so a reused ID shows "not_tracked" instead of another
 * email's outcome. Without verified companion storage, every entry is
 * "not_tracked" and the query is legacy-only.
 */
final class DetailsReader {

	/**
	 * Creates a reader.
	 *
	 * @param wpdb        $db          Database connection.
	 * @param Provisioner $provisioner Readiness source.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly Provisioner $provisioner,
	) {}

	/**
	 * Lists entries, newest first, with their verified status.
	 *
	 * @param int $limit  Page size (1–100).
	 * @param int $offset Offset.
	 * @return list<array{id: int, subject: string, status: string}>
	 */
	public function page( int $limit, int $offset ): array {
		$limit  = max( 1, min( 100, $limit ) );
		$offset = max( 0, $offset );
		$legacy = $this->db->prefix . 'wml_entries';

		if ( $this->provisioner->is_ready() ) {
			// Deferred join: page through legacy IDs first, then verify details for
			// that page only, so deep offsets do not evaluate the identity check
			// for every skipped row.
			$sql = $this->db->prepare(
				'SELECT e.id, e.subject, COALESCE(d.status, %s) AS status FROM (SELECT id FROM %i ORDER BY id DESC LIMIT %d OFFSET %d) p JOIN %i e ON e.id = p.id LEFT JOIN %i d ON d.detail_id = (SELECT MAX(x.detail_id) FROM %i x WHERE x.entry_id = e.id AND x.entry_key = ' . EntryIdentity::SQL_EXPRESSION . ') ORDER BY e.id DESC',
				'not_tracked',
				$legacy,
				$limit,
				$offset,
				$legacy,
				$this->provisioner->table(),
				$this->provisioner->table()
			);
		} else {
			$sql = $this->db->prepare(
				'SELECT e.id, e.subject, %s AS status FROM %i e ORDER BY e.id DESC LIMIT %d OFFSET %d',
				'not_tracked',
				$legacy,
				$limit,
				$offset
			);
		}

		$rows = array();
		foreach ( (array) $this->db->get_results( $sql, ARRAY_A ) as $row ) {
			$rows[] = array(
				'id'      => Row::int( $row, 'id' ),
				'subject' => Row::str( $row, 'subject' ),
				'status'  => Row::str( $row, 'status' ),
			);
		}

		return $rows;
	}

	/**
	 * Reads one entry with its details after verifying both identity tiers.
	 *
	 * @param int $id Legacy entry ID.
	 * @return array{found: bool, status: string, identity: string, attempt_uuid: string|null, error_code: string|null}
	 */
	public function entry( int $id ): array {
		$missing = array(
			'found'        => false,
			'status'       => 'not_tracked',
			'identity'     => 'none',
			'attempt_uuid' => null,
			'error_code'   => null,
		);

		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->db->prefix . 'wml_entries', $id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return $missing;
		}
		$missing['found'] = true;

		if ( ! $this->provisioner->is_ready() ) {
			return $missing;
		}

		$details = $this->db->get_results(
			$this->db->prepare( 'SELECT * FROM %i WHERE entry_id = %d ORDER BY detail_id DESC', $this->provisioner->table(), $id ),
			ARRAY_A
		);
		if ( array() === $details || ! is_array( $details ) ) {
			return $missing;
		}

		$key  = EntryIdentity::entry_key( $row );
		$hash = EntryIdentity::content_hash( $row );
		foreach ( $details as $detail ) {
			if ( hash_equals( Row::str( $detail, 'entry_key' ), $key ) && hash_equals( Row::str( $detail, 'content_hash' ), $hash ) ) {
				return array(
					'found'        => true,
					'status'       => Row::str( $detail, 'status' ),
					'identity'     => 'verified',
					'attempt_uuid' => Row::str( $detail, 'attempt_uuid' ),
					'error_code'   => Row::nullable_str( $detail, 'error_code' ),
				);
			}
		}

		// Details exist for this ID but belong to a different (deleted or replaced) email.
		$missing['identity'] = 'mismatch';

		return $missing;
	}
}
