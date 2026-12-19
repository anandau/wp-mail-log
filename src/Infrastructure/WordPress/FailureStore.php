<?php
/**
 * Observed mail failures in `{prefix}wml_mail_failures` (D32, D38).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; the object cache does not apply.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use wpdb;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;

/**
 * Stores a code, a time, the request ID and the open call only: never a
 * message, address or host. Reads return the newest 100; older rows are
 * pruned in bounded batches, taking the cutoff from actual rows.
 */
final class FailureStore {

	/**
	 * Rows shown, and kept after pruning.
	 */
	public const KEEP = 100;

	/**
	 * Prune limit after each insert (on the mail path).
	 */
	public const PRUNE_ON_INSERT = 100;

	/**
	 * Prune limit per maintenance run.
	 */
	public const PRUNE_ON_MAINTENANCE = 1000;

	/**
	 * Codes that may be stored.
	 */
	public const CODES = array( 'phpmailer_0', 'phpmailer_1', 'phpmailer_2', 'wp_mail_failed', 'other' );

	/**
	 * Creates the store.
	 *
	 * @param wpdb $db Connection; its prefix follows switch_to_blog().
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Table name for the current site.
	 */
	public function table(): string {
		return $this->db->prefix . StoreSchema::FAILURES;
	}

	/**
	 * Inserts one failure, then prunes once with the mail-path limit.
	 *
	 * @param string $code      One of CODES; anything else is stored as `other`.
	 * @param string $gmt       Failure time, `Y-m-d H:i:s` UTC.
	 * @param string $request   Request ID.
	 * @param int    $open_call Call in progress, or 0.
	 * @return bool Whether the row was stored.
	 */
	public function record( string $code, string $gmt, string $request, int $open_call ): bool {
		$suppress = $this->db->suppress_errors( true );
		try {
			$stored = 1 === $this->db->insert(
				$this->table(),
				array(
					'failure_code' => in_array( $code, self::CODES, true ) ? $code : 'other',
					'failed_gmt'   => $gmt,
					'request_id'   => $request,
					'open_call'    => max( 0, min( 65535, $open_call ) ),
				),
				array( '%s', '%s', '%s', '%d' )
			);
			if ( $stored ) {
				$this->prune( self::PRUNE_ON_INSERT );
			}
		} finally {
			$this->db->suppress_errors( $suppress ); // Restored on every exit, including a throwing insert or prune.
		}

		return $stored;
	}

	/**
	 * Deletes up to $limit rows older than the 100th newest row.
	 *
	 * @param int $limit Maximum rows to delete.
	 * @return int Rows deleted (0 on error).
	 */
	public function prune( int $limit ): int {
		$table = $this->table();
		$sql   = $this->db->prepare(
			'DELETE FROM %i WHERE failure_id < (SELECT cutoff FROM (SELECT failure_id AS cutoff FROM %i ORDER BY failure_id DESC LIMIT 1 OFFSET %d) AS newest) ORDER BY failure_id LIMIT %d',
			$table,
			$table,
			self::KEEP - 1,
			max( 0, $limit )
		);
		if ( null === $sql ) {
			return 0;
		}
		$deleted = $this->db->query( $sql );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * The newest failures, newest first.
	 *
	 * @return list<array{failure_id: int, failure_code: string, failed_gmt: string, request_id: string, open_call: int}>
	 */
	public function newest(): array {
		$suppress = $this->db->suppress_errors( true ); // A missing table reads as no failures, without printing an error.
		try {
			$rows = $this->db->get_results(
				$this->db->prepare( 'SELECT failure_id, failure_code, failed_gmt, request_id, open_call FROM %i ORDER BY failure_id DESC LIMIT %d', $this->table(), self::KEEP ),
				ARRAY_A
			);
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out[] = array(
				'failure_id'   => Row::int( $row, 'failure_id' ),
				'failure_code' => Row::str( $row, 'failure_code' ),
				'failed_gmt'   => Row::str( $row, 'failed_gmt' ),
				'request_id'   => Row::str( $row, 'request_id' ),
				'open_call'    => Row::int( $row, 'open_call' ),
			);
		}

		return $out;
	}
}
