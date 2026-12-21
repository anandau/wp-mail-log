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
	 * History rows examined per maintenance run.
	 */
	public const PRUNE_BATCH = 500;

	/**
	 * Where the next maintenance run starts (a replay ID), per site.
	 */
	public const PRUNE_CURSOR = 'wml_replay_prune_cursor';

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
	 * Examines the next PRUNE_BATCH history rows after a per-site cursor
	 * (by primary key, wrapping to the start after the last row) and
	 * deletes those whose two ends no longer exist, such as emails deleted by
	 * 2.0.0-beta.3, which does not know this table. Each run reads at most
	 * PRUNE_BATCH history rows and looks up at most twice that many UUIDs by
	 * their unique key, however large the table; successive runs visit every
	 * row. Rows with one end still logged are kept: they read as "deleted".
	 *
	 * @return array{examined: int, deleted: int}|null Null on a database error (the cursor stays).
	 */
	public function prune(): ?array {
		$after    = get_option( self::PRUNE_CURSOR, 0 );
		$after    = is_numeric( $after ) ? max( 0, (int) $after ) : 0;
		$suppress = $this->db->suppress_errors( true );
		try {
			$rows = $this->db->get_results( $this->db->prepare( 'SELECT replay_id, original_uuid, new_uuid FROM %i WHERE replay_id > %d ORDER BY replay_id LIMIT %d', $this->table(), $after, self::PRUNE_BATCH ), ARRAY_A );
			if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
				return null;
			}
			$uuids = array();
			foreach ( $rows as $row ) {
				foreach ( array( $row['original_uuid'] ?? null, $row['new_uuid'] ?? null ) as $uuid ) {
					if ( is_string( $uuid ) ) {
						$uuids[ $uuid ] = true;
					}
				}
			}
			$live = $this->live( array_keys( $uuids ) );
			if ( null === $live ) {
				return null;
			}
			$ids  = array();
			$last = $after;
			foreach ( $rows as $row ) {
				$id       = is_numeric( $row['replay_id'] ?? null ) ? (int) $row['replay_id'] : 0;
				$original = $row['original_uuid'] ?? null;
				$copy     = $row['new_uuid'] ?? null;
				$last     = max( $last, $id );
				if ( $id > 0 && ! ( is_string( $original ) && isset( $live[ $original ] ) ) && ! ( is_string( $copy ) && isset( $live[ $copy ] ) ) ) {
					$ids[] = $id;
				}
			}
			$deleted = 0;
			if ( array() !== $ids ) {
				$in     = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
				$sql    = $this->db->prepare( "DELETE FROM %i WHERE replay_id IN ({$in})", array_merge( array( $this->table() ), $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %d placeholders.
				$result = is_string( $sql ) ? $this->db->query( $sql ) : false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				if ( false === $result ) {
					return null;
				}
				$deleted = (int) $result;
			}
		} finally {
			$this->db->suppress_errors( $suppress );
		}
		// A short window reached the end: start again from the beginning next time.
		update_option( self::PRUNE_CURSOR, count( $rows ) < self::PRUNE_BATCH ? 0 : $last, false );

		return array(
			'examined' => count( $rows ),
			'deleted'  => $deleted,
		);
	}

	/**
	 * Which of these UUIDs belong to a logged email, as a set; null on error.
	 *
	 * @param array<int|string> $uuids UUIDs.
	 * @return array<string, true>|null
	 */
	private function live( array $uuids ): ?array {
		if ( array() === $uuids ) {
			return array();
		}
		$uuids = array_map( 'strval', $uuids );
		$in    = implode( ', ', array_fill( 0, count( $uuids ), '%s' ) );
		$found = $this->db->get_col( $this->db->prepare( "SELECT attempt_uuid FROM %i WHERE attempt_uuid IN ({$in})", array_merge( array( $this->db->prefix . StoreSchema::EMAILS ), $uuids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only %s placeholders.
		if ( '' !== $this->db->last_error ) {
			return null;
		}
		$out = array();
		foreach ( $found as $uuid ) {
			if ( is_string( $uuid ) ) {
				$out[ $uuid ] = true;
			}
		}

		return $out;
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
