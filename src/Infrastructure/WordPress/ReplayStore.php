<?php
/**
 * Resend and forward history rows (Phase 2, 2F, D56).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use wpdb;

/**
 * `{prefix}wml_replays`: one row per resend or forward, linking the original
 * email to the new one by `attempt_uuid`. Every read and write suppresses
 * and reports its own errors, so history never breaks a resend or a delete.
 */
final class ReplayStore {

	/**
	 * Rows removed per maintenance run.
	 */
	public const PRUNE_BATCH = 500;

	/**
	 * Creates the store.
	 *
	 * @param wpdb $db Connection; its prefix follows switch_to_blog().
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Records one resend or forward; true when stored.
	 *
	 * @param string      $original Original email's UUID.
	 * @param string|null $copy     New email's UUID, or null when it was not logged.
	 * @param string      $kind     `resend` or `forward`.
	 * @param int         $user     User ID.
	 * @param string      $gmt      `Y-m-d H:i:s` UTC.
	 */
	public function record( string $original, ?string $copy, string $kind, int $user, string $gmt ): bool {
		$suppress = $this->db->suppress_errors( true );
		try {
			$inserted = $this->db->insert(
				$this->table(),
				array(
					'original_uuid' => $original,
					'new_uuid'      => $copy,
					'kind'          => $kind,
					'user_id'       => max( 0, $user ),
					'replayed_gmt'  => $gmt,
				),
				array( '%s', '%s', '%s', '%d', '%s' ) // wpdb writes NULL for a null value.
			);
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return 1 === $inserted;
	}

	/**
	 * Resends and forwards of an email, oldest first, or null on a database error.
	 *
	 * @param string $uuid The email's UUID.
	 * @return list<array{new_uuid: string|null, kind: string, user_id: int, replayed_gmt: string}>|null
	 */
	public function from( string $uuid ): ?array {
		return $this->rows( $uuid );
	}

	/**
	 * The resend or forward that produced an email, or null when none (or on error).
	 *
	 * @param string $uuid The email's UUID.
	 * @return array{original_uuid: string, kind: string, user_id: int, replayed_gmt: string}|null
	 */
	public function origin( string $uuid ): ?array {
		$suppress = $this->db->suppress_errors( true );
		try {
			$row = $this->db->get_row( $this->db->prepare( 'SELECT original_uuid, kind, user_id, replayed_gmt FROM %i WHERE new_uuid = %s ORDER BY replay_id ASC LIMIT 1', $this->table(), $uuid ), ARRAY_A );
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( ! is_array( $row ) || ! is_string( $row['original_uuid'] ?? null ) ) {
			return null;
		}

		return array(
			'original_uuid' => $row['original_uuid'],
			'kind'          => is_string( $row['kind'] ?? null ) ? $row['kind'] : '',
			'user_id'       => is_numeric( $row['user_id'] ?? null ) ? (int) $row['user_id'] : 0,
			'replayed_gmt'  => is_string( $row['replayed_gmt'] ?? null ) ? $row['replayed_gmt'] : '',
		);
	}

	/**
	 * Deletes every row naming one of these UUIDs at either end; the number
	 * deleted, or null on a database error.
	 *
	 * @param string[] $uuids UUIDs of deleted emails.
	 */
	public function forget( array $uuids ): ?int {
		if ( array() === $uuids ) {
			return 0;
		}
		$in       = implode( ', ', array_fill( 0, count( $uuids ), '%s' ) );
		$suppress = $this->db->suppress_errors( true );
		try {
			$sql    = $this->db->prepare( "DELETE FROM %i WHERE original_uuid IN ({$in}) OR new_uuid IN ({$in})", array_merge( array( $this->table() ), array_values( $uuids ), array_values( $uuids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %s placeholders.
			$result = is_string( $sql ) ? $this->db->query( $sql ) : false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return false === $result ? null : (int) $result;
	}

	/**
	 * Deletes up to PRUNE_BATCH rows whose two ends no longer exist (such
	 * as emails deleted by 2.0.0-beta.3, which does not know this table); the
	 * number deleted, or null on a database error.
	 */
	public function prune(): ?int {
		$emails   = $this->db->prefix . StoreSchema::EMAILS;
		$suppress = $this->db->suppress_errors( true );
		try {
			$ids = $this->db->get_col(
				$this->db->prepare(
					'SELECT r.replay_id FROM %i r WHERE NOT EXISTS ( SELECT 1 FROM %i o WHERE o.attempt_uuid = r.original_uuid ) AND ( r.new_uuid IS NULL OR NOT EXISTS ( SELECT 1 FROM %i n WHERE n.attempt_uuid = r.new_uuid ) ) ORDER BY r.replay_id LIMIT %d',
					$this->table(),
					$emails,
					$emails,
					self::PRUNE_BATCH
				)
			);
			if ( '' !== $this->db->last_error ) {
				return null;
			}
			$ids = array_values( array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) );
			if ( array() === $ids ) {
				return 0;
			}
			$in     = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$sql    = $this->db->prepare( "DELETE FROM %i WHERE replay_id IN ({$in})", array_merge( array( $this->table() ), $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %d placeholders.
			$result = is_string( $sql ) ? $this->db->query( $sql ) : false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return false === $result ? null : (int) $result;
	}

	/**
	 * The rows of one original email, oldest first, at most 200.
	 *
	 * @param string $uuid UUID.
	 * @return list<array{new_uuid: string|null, kind: string, user_id: int, replayed_gmt: string}>|null
	 */
	private function rows( string $uuid ): ?array {
		$suppress = $this->db->suppress_errors( true );
		try {
			$rows  = $this->db->get_results( $this->db->prepare( 'SELECT new_uuid, kind, user_id, replayed_gmt FROM %i WHERE original_uuid = %s ORDER BY replay_id ASC LIMIT 200', $this->table(), $uuid ), ARRAY_A );
			$error = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		if ( $error || ! is_array( $rows ) ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'new_uuid'     => is_string( $row['new_uuid'] ?? null ) ? $row['new_uuid'] : null,
				'kind'         => is_string( $row['kind'] ?? null ) ? $row['kind'] : '',
				'user_id'      => is_numeric( $row['user_id'] ?? null ) ? (int) $row['user_id'] : 0,
				'replayed_gmt' => is_string( $row['replayed_gmt'] ?? null ) ? $row['replayed_gmt'] : '',
			);
		}

		return $out;
	}

	/**
	 * The history table for the current site.
	 */
	private function table(): string {
		return $this->db->prefix . StoreSchema::REPLAYS;
	}
}
