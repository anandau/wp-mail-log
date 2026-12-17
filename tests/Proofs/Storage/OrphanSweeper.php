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
 * Runs only when explicitly invoked and never touches legacy rows. Work per
 * call is bounded: it examines at most $limit details rows after a cursor
 * (primary-key range scan plus one legacy lookup each) and returns the next
 * cursor, so a large table with no orphans is still processed in small steps.
 * Deletion re-checks orphan status in the same statement, so a legacy row
 * restored between selection and deletion keeps its details.
 */
final class OrphanSweeper {

	/**
	 * Creates a sweeper.
	 *
	 * @param wpdb          $db          Database connection.
	 * @param Provisioner   $provisioner Readiness source.
	 * @param callable|null $between     Test-only hook run between selection and deletion.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly Provisioner $provisioner,
		private $between = null,
	) {}

	/**
	 * Examines up to $limit details rows with detail_id greater than $after and
	 * deletes the orphans among them.
	 *
	 * @param int $limit Batch size (1–1000).
	 * @param int $after Cursor: last detail_id examined by the previous call (0 to start).
	 * @return array{examined: int, deleted: int, next: int} next is 0 when the table is exhausted.
	 */
	public function sweep( int $limit, int $after = 0 ): array {
		$done = array(
			'examined' => 0,
			'deleted'  => 0,
			'next'     => 0,
		);
		if ( ! $this->provisioner->is_ready() ) {
			return $done;
		}
		$limit  = max( 1, min( 1000, $limit ) );
		$table  = $this->provisioner->table();
		$legacy = $this->db->prefix . 'wml_entries';

		$batch = $this->db->get_results(
			$this->db->prepare(
				'SELECT b.detail_id, e.id IS NULL AS orphan FROM (SELECT detail_id, entry_id, entry_key FROM %i WHERE detail_id > %d ORDER BY detail_id LIMIT %d) b LEFT JOIN %i e ON e.id = b.entry_id AND b.entry_key = ' . EntryIdentity::SQL_EXPRESSION . ' ORDER BY b.detail_id',
				$table,
				max( 0, $after ),
				$limit,
				$legacy
			),
			ARRAY_A
		);
		if ( ! is_array( $batch ) || array() === $batch ) {
			return $done;
		}

		$orphans = array();
		$last    = 0;
		foreach ( $batch as $row ) {
			$last = Row::int( $row, 'detail_id' );
			if ( 1 === Row::int( $row, 'orphan' ) ) {
				$orphans[] = $last;
			}
		}

		if ( null !== $this->between ) {
			( $this->between )();
		}

		$deleted = 0;
		if ( array() !== $orphans ) {
			$placeholders = implode( ',', array_fill( 0, count( $orphans ), '%d' ) );
			$sql          = $this->db->prepare(
				// Multi-table DELETE re-checks orphan status at deletion time.
				'DELETE d FROM %i d LEFT JOIN %i e ON e.id = d.entry_id AND d.entry_key = ' . EntryIdentity::SQL_EXPRESSION . " WHERE e.id IS NULL AND d.detail_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder list built above.
				array_merge( array( $table, $legacy ), $orphans )
			);
			$deleted = null === $sql ? 0 : (int) $this->db->query( $sql );
		}

		return array(
			'examined' => count( $batch ),
			'deleted'  => $deleted,
			'next'     => count( $batch ) < $limit ? 0 : $last,
		);
	}
}
