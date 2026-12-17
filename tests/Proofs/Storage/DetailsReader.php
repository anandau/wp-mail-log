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
 * Reads legacy entries with the details row whose full identity key matches.
 *
 * A details row joins only when entry_id and the full identity key
 * (EntryIdentity, all stored columns) match the current legacy row, in the list
 * and in the detail view (D15 B), so a reused ID shows "not_tracked" instead of
 * another email's outcome. Without verified companion storage, or if the
 * companion query fails (for example the table vanished after readiness was
 * cached), readiness is invalidated and legacy rows are returned as
 * "not_tracked": legacy logs are never hidden.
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

		if ( $this->provisioner->is_ready() ) {
			$rows = $this->query_rows( $this->joined_page_sql( $limit, $offset ) );
			if ( null !== $rows ) {
				return $rows;
			}
			// The companion query failed: stop trusting readiness and fall back once.
			$this->provisioner->forget();
		}

		return $this->query_rows( $this->legacy_page_sql( $limit, $offset ) ) ?? array();
	}

	/**
	 * Reads one entry with its details after verifying full identity.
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

		$suppress = $this->db->suppress_errors( true );
		$details  = $this->db->get_results(
			$this->db->prepare( 'SELECT * FROM %i WHERE entry_id = %d ORDER BY detail_id DESC', $this->provisioner->table(), $id ),
			ARRAY_A
		);
		$failed   = '' !== $this->db->last_error;
		$this->db->suppress_errors( $suppress );

		if ( $failed || ! is_array( $details ) ) {
			$this->provisioner->forget();
			return $missing;
		}
		if ( array() === $details ) {
			return $missing;
		}

		$key = EntryIdentity::key( $row );
		foreach ( $details as $detail ) {
			if ( hash_equals( Row::str( $detail, 'entry_key' ), $key ) ) {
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

	/**
	 * Deferred join: page through legacy IDs first, then verify details for that
	 * page only, so deep offsets do not evaluate the identity check for every
	 * skipped row.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Offset.
	 */
	private function joined_page_sql( int $limit, int $offset ): string {
		$legacy = $this->db->prefix . 'wml_entries';

		return (string) $this->db->prepare(
			'SELECT e.id, e.subject, COALESCE(d.status, %s) AS status FROM (SELECT id FROM %i ORDER BY id DESC LIMIT %d OFFSET %d) p JOIN %i e ON e.id = p.id LEFT JOIN %i d ON d.detail_id = (SELECT MAX(x.detail_id) FROM %i x WHERE x.entry_id = e.id AND x.entry_key = ' . EntryIdentity::SQL_EXPRESSION . ') ORDER BY e.id DESC',
			'not_tracked',
			$legacy,
			$limit,
			$offset,
			$legacy,
			$this->provisioner->table(),
			$this->provisioner->table()
		);
	}

	/**
	 * Legacy-only page.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Offset.
	 */
	private function legacy_page_sql( int $limit, int $offset ): string {
		return (string) $this->db->prepare(
			'SELECT e.id, e.subject, %s AS status FROM %i e ORDER BY e.id DESC LIMIT %d OFFSET %d',
			'not_tracked',
			$this->db->prefix . 'wml_entries',
			$limit,
			$offset
		);
	}

	/**
	 * Runs a page query; null when the query itself failed.
	 *
	 * @param string $sql Prepared query.
	 * @return list<array{id: int, subject: string, status: string}>|null
	 */
	private function query_rows( string $sql ): ?array {
		if ( '' === $sql ) {
			return null;
		}
		$suppress = $this->db->suppress_errors( true );
		$results  = $this->db->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the *_sql() helpers.
		$failed   = '' !== $this->db->last_error;
		$this->db->suppress_errors( $suppress );
		if ( $failed || ! is_array( $results ) ) {
			return null;
		}

		$rows = array();
		foreach ( $results as $row ) {
			$rows[] = array(
				'id'      => Row::int( $row, 'id' ),
				'subject' => Row::str( $row, 'subject' ),
				'status'  => Row::str( $row, 'status' ),
			);
		}

		return $rows;
	}
}
