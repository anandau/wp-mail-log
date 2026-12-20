<?php
/**
 * Progress of one copy of the old log (D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Migration;

/**
 * What a migration records at start (scope, cutoff, the highest old ID) and
 * its progress: the cursor (the last old ID dealt with) and the counts of
 * copied, already copied and skipped rows. Stored as the `wml_migration_state`
 * option, not autoloaded.
 */
final class MigrationState {

	public const RUNNING   = 'running';
	public const PAUSED    = 'paused';
	public const DONE      = 'done';
	public const CANCELLED = 'cancelled';

	public const SCOPE_ALL     = 'all';
	public const SCOPE_30_DAYS = '30';
	public const SCOPE_7_DAYS  = '7';

	/**
	 * Failed tries before a row is skipped as `copy_failed`.
	 */
	public const MAX_TRIES = 3;

	/**
	 * Creates a state.
	 *
	 * @param string      $status          One of the status constants.
	 * @param string      $scope           One of the scope constants.
	 * @param string|null $cutoff          Earliest `sent_date` (site-local), null for all.
	 * @param int         $snapshot_max    Highest old ID at start.
	 * @param int         $cursor          Last old ID dealt with.
	 * @param int         $copied          Rows copied.
	 * @param int         $already_copied  Rows that already had a copy.
	 * @param int         $copy_failed     Rows skipped after MAX_TRIES failed inserts.
	 * @param int         $unreadable_date Rows skipped because neither date reads.
	 * @param int         $failing_id      Old ID of the row whose insert last failed, or 0.
	 * @param int         $failing_tries   Failed tries of that row.
	 * @param string      $started_gmt     Start time, UTC.
	 * @param string|null $finished_gmt    End time (done or cancelled), UTC.
	 * @param int|null    $in_scope        Rows in scope, counted when done.
	 */
	public function __construct(
		public string $status,
		public readonly string $scope,
		public readonly ?string $cutoff,
		public readonly int $snapshot_max,
		public int $cursor,
		public int $copied = 0,
		public int $already_copied = 0,
		public int $copy_failed = 0,
		public int $unreadable_date = 0,
		public int $failing_id = 0,
		public int $failing_tries = 0,
		public string $started_gmt = '',
		public ?string $finished_gmt = null,
		public ?int $in_scope = null,
	) {}

	/**
	 * Whether a scope name is valid.
	 *
	 * @param string $scope Scope.
	 */
	public static function valid_scope( string $scope ): bool {
		return in_array( $scope, array( self::SCOPE_ALL, self::SCOPE_30_DAYS, self::SCOPE_7_DAYS ), true );
	}

	/**
	 * Whether the migration can still copy rows (running or paused).
	 */
	public function is_active(): bool {
		return self::RUNNING === $this->status || self::PAUSED === $this->status;
	}

	/**
	 * Rows dealt with: copied, already copied or skipped.
	 */
	public function handled(): int {
		return $this->copied + $this->already_copied + $this->copy_failed + $this->unreadable_date;
	}

	/**
	 * Stored form.
	 *
	 * @return array<string, int|string|null>
	 */
	public function to_array(): array {
		return array(
			'status'          => $this->status,
			'scope'           => $this->scope,
			'cutoff'          => $this->cutoff,
			'snapshot_max'    => $this->snapshot_max,
			'cursor'          => $this->cursor,
			'copied'          => $this->copied,
			'already_copied'  => $this->already_copied,
			'copy_failed'     => $this->copy_failed,
			'unreadable_date' => $this->unreadable_date,
			'failing_id'      => $this->failing_id,
			'failing_tries'   => $this->failing_tries,
			'started_gmt'     => $this->started_gmt,
			'finished_gmt'    => $this->finished_gmt,
			'in_scope'        => $this->in_scope,
		);
	}

	/**
	 * A state from its stored form, or null when it is missing or malformed.
	 *
	 * @param mixed $stored Stored value.
	 */
	public static function from( mixed $stored ): ?self {
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$status = $stored['status'] ?? null;
		$scope  = $stored['scope'] ?? null;
		if ( ! in_array( $status, array( self::RUNNING, self::PAUSED, self::DONE, self::CANCELLED ), true ) || ! is_string( $scope ) || ! self::valid_scope( $scope ) ) {
			return null;
		}
		$ints = array();
		foreach ( array( 'snapshot_max', 'cursor', 'copied', 'already_copied', 'copy_failed', 'unreadable_date', 'failing_id', 'failing_tries' ) as $key ) {
			$value = $stored[ $key ] ?? null;
			if ( ! is_int( $value ) || $value < 0 ) {
				return null;
			}
			$ints[ $key ] = $value;
		}
		$cutoff   = $stored['cutoff'] ?? null;
		$started  = $stored['started_gmt'] ?? '';
		$finished = $stored['finished_gmt'] ?? null;
		$in_scope = $stored['in_scope'] ?? null;
		if ( ( null !== $cutoff && ! is_string( $cutoff ) ) || ( self::SCOPE_ALL === $scope ) !== ( null === $cutoff ) || ! is_string( $started ) || ( null !== $finished && ! is_string( $finished ) ) || ( null !== $in_scope && ! is_int( $in_scope ) ) ) {
			return null;
		}

		return new self( $status, $scope, $cutoff, $ints['snapshot_max'], $ints['cursor'], $ints['copied'], $ints['already_copied'], $ints['copy_failed'], $ints['unreadable_date'], $ints['failing_id'], $ints['failing_tries'], $started, $finished, $in_scope );
	}
}
