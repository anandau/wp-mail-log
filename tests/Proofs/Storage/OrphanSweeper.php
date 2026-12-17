<?php
/**
 * Bounded orphan cleanup prototype (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Proofs\Storage;

use wpdb;

/**
 * Removes details whose legacy row is gone or no longer has the same identity.
 *
 * Runs only when explicitly invoked, in bounded batches, and never touches
 * legacy rows. An orphan is a details row with no legacy row matching both
 * entry_id and entry_key (for example after a deletion made by the downgraded
 * v1.1.6 plugin, or an ID reused after a restore).
 */
final class OrphanSweeper {

	/**
	 * Creates a sweeper.
	 *
	 * @param wpdb        $db          Database connection.
	 * @param Provisioner $provisioner Readiness source.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly Provisioner $provisioner,
	) {}

	/**
	 * Deletes up to $limit orphaned details rows.
	 *
	 * @param int $limit Batch size (1–1000).
	 * @return int Number of details rows deleted.
	 */
	public function sweep( int $limit ): int {
		if ( ! $this->provisioner->is_ready() ) {
			return 0;
		}

		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT d.detail_id FROM %i d LEFT JOIN %i e ON e.id = d.entry_id AND d.entry_key = ' . EntryIdentity::SQL_EXPRESSION . ' WHERE e.id IS NULL ORDER BY d.detail_id LIMIT %d',
				$this->provisioner->table(),
				$this->db->prefix . 'wml_entries',
				max( 1, min( 1000, $limit ) )
			)
		);
		$ids = array_map( 'intval', $ids );
		if ( array() === $ids ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$sql = $this->db->prepare(
			"DELETE FROM %i WHERE detail_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder list built above.
			array_merge( array( $this->provisioner->table() ), $ids )
		);

		return null === $sql ? 0 : (int) $this->db->query( $sql );
	}
}
