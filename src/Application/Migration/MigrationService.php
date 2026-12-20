<?php
/**
 * The optional copy of the old log into the email table (D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MigrationRefused carries a fixed reason code; the routes escape the message they show.

namespace WPVibes\WPMailLog\Application\Migration;

use Closure;
use Throwable;
use WPVibes\WPMailLog\Domain\Migration\LegacyRowMapper;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionRow;

/**
 * Copies old rows in batches, started only by a site administrator.
 *
 * - **Start** records the scope, the cutoff (`sent_date` site-local text,
 *   for 7 or 30 days) and the highest old ID; rows written after that (only
 *   after a downgrade) wait for a later migration.
 * - **Runs** take a per-site lock and never wait for it. Each batch selects
 *   up to 500 rows after the cursor, up to the snapshot and in scope, oldest
 *   first, and copies them one at a time in order. The state is saved after
 *   each row dealt with, so an interrupted run resumes at the first unsaved
 *   row; a row copied before the interruption then counts as already copied.
 * - **A failed insert** stops the run with the cursor before that row; the
 *   next run retries it. After MigrationState::MAX_TRIES failures the row is
 *   skipped as `copy_failed`: it stays in the old table and in the list.
 * - **A row with no readable date** is skipped as `unreadable_date`.
 * - **Done** when a batch selects nothing. The rows in scope are then counted
 *   with the same condition, so copied, already copied and skipped can be
 *   checked against them.
 * - **Pause, resume and cancel** are requests (`wml_migration_control`),
 *   each with its own ID, that whoever holds the lock applies: the request
 *   itself when the lock is free, otherwise the running batch before its next
 *   batch. A request is acknowledged only if it is still the stored one, so a
 *   newer request is never lost, and a run is scheduled while one is pending.
 *   Cancelling keeps the rows already copied.
 * - **State changes are saved before they take effect.** If the state cannot
 *   be saved or read, or a run throws, nothing changes and a run is retried
 *   after RETRY_DELAY; the retries stop by themselves once the saved state
 *   shows nothing left to do.
 * - **Runners:** a chained single WP-Cron event, plus `POST
 *   wml/v2/migration/step` while the screen is open.
 *
 * The old table, `wml_db_version` and `wpv_wml_settings` are never written.
 */
final class MigrationService {

	public const STATE_OPTION   = 'wml_migration_state';
	public const CONTROL_OPTION = 'wml_migration_control';
	public const CRON_HOOK      = 'wml_legacy_migration';

	/**
	 * Rows per batch.
	 */
	public const BATCH = 500;

	/**
	 * Longest cron run, in seconds.
	 */
	public const CRON_SECONDS = 20;

	/**
	 * Longest run of one screen step, in seconds, so progress shows often.
	 */
	public const STEP_SECONDS = 5;

	/**
	 * Delay before a run that follows a failure, in seconds.
	 */
	public const RETRY_DELAY = 60;

	/**
	 * Time source in seconds.
	 *
	 * @var Closure(): float
	 */
	private Closure $clock;

	/**
	 * Creates the service.
	 *
	 * @param LegacyEntryRepository   $legacy  Old table, read-only.
	 * @param EmailRepository         $emails  Email table.
	 * @param MigrationLock           $lock    Per-site lock.
	 * @param OptionRow               $state   `wml_migration_state`.
	 * @param OptionRow               $control `wml_migration_control`.
	 * @param LegacyRowMapper         $mapper  Old row to copy.
	 * @param OldLogOverview          $overview Cached screen numbers, cleared when they change.
	 * @param (Closure(): float)|null $clock Time source (tests).
	 */
	public function __construct(
		private readonly LegacyEntryRepository $legacy,
		private readonly EmailRepository $emails,
		private readonly MigrationLock $lock,
		private readonly OptionRow $state,
		private readonly OptionRow $control,
		private readonly LegacyRowMapper $mapper,
		private readonly OldLogOverview $overview,
		?Closure $clock = null,
	) {
		$this->clock = $clock ?? static fn(): float => microtime( true );
	}

	/**
	 * Registers the cron runner.
	 */
	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'run_cron' ) );
	}

	/**
	 * The current migration, or null when none was started (or it was removed with the old log).
	 */
	public function state(): ?MigrationState {
		return MigrationState::from( $this->state->get() );
	}

	/**
	 * The pending pause, resume or cancel request, or null.
	 */
	public function requested(): ?string {
		$request = self::request_of( $this->control->get() );

		return null === $request ? null : $request['status'];
	}

	/**
	 * Starts a migration of a scope.
	 *
	 * @param string $scope One of the MigrationState scope constants.
	 * @param int    $now   Current Unix time.
	 * @throws MigrationRefused When the scope is invalid, the old table is missing, or a migration is running or paused.
	 */
	public function start( string $scope, int $now ): MigrationState {
		if ( ! MigrationState::valid_scope( $scope ) ) {
			throw new MigrationRefused( MigrationRefused::INVALID_SCOPE );
		}
		if ( ! $this->legacy->exists() ) {
			throw new MigrationRefused( MigrationRefused::OLD_LOG_MISSING );
		}
		if ( ! $this->lock->acquire() ) {
			throw new MigrationRefused( $this->lock->failed() ? MigrationRefused::DATABASE_ERROR : MigrationRefused::MIGRATION_RUNNING );
		}
		try {
			$current = $this->state();
			if ( null === $current && $this->state->failed() ) {
				throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
			}
			if ( null !== $current && $current->is_active() ) {
				throw new MigrationRefused( MigrationRefused::MIGRATION_EXISTS );
			}
			$max = $this->legacy->max_id();
			if ( null === $max ) {
				throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
			}
			$cutoff = MigrationState::SCOPE_ALL === $scope ? null : wp_date( 'Y-m-d H:i:s', $now - (int) $scope * DAY_IN_SECONDS );
			$state  = new MigrationState( MigrationState::RUNNING, $scope, false === $cutoff ? null : $cutoff, $max, 0, started_gmt: gmdate( 'Y-m-d H:i:s', $now ) );
			if ( ! $this->control->delete() || ! $this->state->put( $state->to_array() ) ) {
				throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
			}
		} finally {
			$this->lock->release();
		}
		$this->schedule( 0 );

		return $state;
	}

	/**
	 * Cron runner: one run of up to CRON_SECONDS; never throws. After an
	 * unexpected error it schedules a retry, which ends the chain by itself
	 * once there is nothing left to do.
	 */
	public function run_cron(): void {
		try {
			$this->run( self::CRON_SECONDS );
		} catch ( Throwable $e ) {
			unset( $e );
			$this->schedule( self::RETRY_DELAY );
		}
	}

	/**
	 * Copies rows for up to $seconds and returns the stored state. When
	 * another runner holds the lock it returns at once; that runner chains
	 * the next run.
	 *
	 * @param int $seconds Time budget.
	 */
	public function run( int $seconds ): ?MigrationState {
		if ( ! $this->lock->acquire() ) {
			// Another runner holds the lock and chains the next run; after a
			// lock query error no runner is known to, so a retry is scheduled.
			return $this->lock->failed() ? $this->chain( true ) : $this->state();
		}
		$completed = false;
		try {
			$completed = $this->work( $seconds );
		} finally {
			$this->lock->release();
		}

		return $this->chain( ! $completed );
	}

	/**
	 * Requests a pause, resume or cancel. It is applied at once when no
	 * batch is running, otherwise by the runner before its next batch; a run
	 * is scheduled for any request still pending. Returns the stored state.
	 *
	 * @param string $status MigrationState::PAUSED, RUNNING or CANCELLED.
	 * @throws MigrationRefused When no migration is running or paused, or the request cannot be stored.
	 */
	public function request( string $status ): MigrationState {
		$state = $this->state();
		if ( null === $state && $this->state->failed() ) {
			throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
		}
		if ( null === $state || ! $state->is_active() || ! in_array( $status, array( MigrationState::RUNNING, MigrationState::PAUSED, MigrationState::CANCELLED ), true ) ) {
			throw new MigrationRefused( MigrationRefused::NO_MIGRATION );
		}
		if ( ! $this->control->put(
			array(
				'id'     => wp_generate_uuid4(),
				'status' => $status,
			)
		) ) {
			throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
		}
		if ( $this->lock->acquire() ) {
			try {
				$fresh = $this->state();
				if ( null !== $fresh && $fresh->is_active() ) {
					$this->apply_requests( $fresh );
				}
			} finally {
				$this->lock->release();
			}
		}

		return $this->chain( false ) ?? $state;
	}

	/**
	 * One run under the lock; false when it stopped on an error and must be retried.
	 *
	 * @param int $seconds Time budget.
	 */
	private function work( int $seconds ): bool {
		$state = $this->state();
		if ( null === $state ) {
			return ! $this->state->failed();
		}
		if ( ! $state->is_active() ) {
			$this->control->delete(); // A request left over from a migration that has ended.

			return true;
		}
		if ( ! $this->apply_requests( $state ) ) {
			return false;
		}
		$deadline = ( $this->clock )() + $seconds;
		$batches  = 0;
		while ( self::running( $state ) && ( $this->clock )() < $deadline ) {
			if ( $batches > 0 && ! $this->apply_requests( $state ) ) {
				return false;
			}
			if ( ! self::running( $state ) ) {
				return true;
			}
			++$batches;
			$rows = $this->legacy->batch( $state->cursor, $state->snapshot_max, $state->cutoff, self::BATCH );
			if ( null === $rows ) {
				return ! $this->legacy->exists() && $this->end( $state, MigrationState::CANCELLED );
			}
			if ( array() === $rows ) {
				return $this->finish( $state );
			}
			foreach ( $rows as $row ) {
				if ( ( $this->clock )() >= $deadline ) {
					return true;
				}
				if ( ! $this->copy( $state, $row ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Schedules the next run from the stored state and returns that state:
	 * a run while the migration is running or has a pending request, and a
	 * retry when the state, or the request of an active migration, cannot be
	 * read. After a failure, the run waits RETRY_DELAY. Nothing is scheduled
	 * once the saved state is done or cancelled, or paused with no request.
	 *
	 * @param bool $retry Whether the last run stopped on an error.
	 */
	private function chain( bool $retry ): ?MigrationState {
		$state   = $this->state();
		$unknown = null === $state && $this->state->failed();
		$active  = null !== $state && $state->is_active();
		if ( $active ) {
			$request = self::request_of( $this->control->get() );
			$unknown = $this->control->failed();
			$pending = null !== $request;
		} else {
			$pending = false;
		}
		if ( $unknown || $pending || ( null !== $state && MigrationState::RUNNING === $state->status ) ) {
			$this->schedule( $retry || $unknown ? self::RETRY_DELAY : 0 );
		}

		return $state;
	}

	/**
	 * Applies pending requests; the caller holds the lock. A request is
	 * acknowledged only if it is still the stored one, so a newer request
	 * that arrived meanwhile is applied next (or left for the next run).
	 * False when a state change could not be saved; the request stays.
	 *
	 * @param MigrationState $state Current state, updated in place.
	 */
	private function apply_requests( MigrationState $state ): bool {
		for ( $i = 0; $i < 3; $i++ ) {
			$stored = $this->control->get();
			if ( $this->control->failed() ) {
				return false;
			}
			$request = self::request_of( $stored );
			if ( null === $request ) {
				if ( null !== $stored ) {
					$this->control->delete_if( $stored ); // Not a request this version understands.
				}

				return true;
			}
			if ( ! $this->transition( $state, $request['status'] ) ) {
				return false;
			}
			if ( $this->control->delete_if( $stored ) ) {
				return true;
			}
		}

		return true;
	}

	/**
	 * Moves an active migration to a requested status, saved before it takes
	 * effect; false when it could not be saved (nothing changes).
	 *
	 * @param MigrationState $state  State.
	 * @param string         $status Requested status.
	 */
	private function transition( MigrationState $state, string $status ): bool {
		if ( ! $state->is_active() ) {
			return true;
		}
		if ( MigrationState::CANCELLED === $status ) {
			return $this->end( $state, MigrationState::CANCELLED );
		}
		if ( $status === $state->status ) {
			return true;
		}
		$previous      = $state->status;
		$state->status = $status;
		if ( $this->state->put( $state->to_array() ) ) {
			return true;
		}
		$state->status = $previous;

		return false;
	}

	/**
	 * Whether the migration is running (requests change the status in place).
	 *
	 * @param MigrationState $state State.
	 */
	private static function running( MigrationState $state ): bool {
		return MigrationState::RUNNING === $state->status;
	}

	/**
	 * A stored control request, or null when there is none or it is malformed.
	 *
	 * @param mixed $stored Stored value.
	 * @return array{id: string, status: string}|null
	 */
	private static function request_of( mixed $stored ): ?array {
		if ( ! is_array( $stored ) || ! is_string( $stored['id'] ?? null ) || '' === $stored['id'] ) {
			return null;
		}
		$status = $stored['status'] ?? null;

		return in_array( $status, array( MigrationState::RUNNING, MigrationState::PAUSED, MigrationState::CANCELLED ), true )
			? array(
				'id'     => $stored['id'],
				'status' => $status,
			)
			: null;
	}

	/**
	 * Copies or skips one row and saves the state; false when the run must stop.
	 *
	 * @param MigrationState             $state State, updated in place.
	 * @param array<string, string|null> $row   Old row with `legacy_key`.
	 */
	private function copy( MigrationState $state, array $row ): bool {
		$id     = (int) ( $row['id'] ?? 0 );
		$mapped = $this->mapper->map( $row );
		if ( LegacyRowMapper::UNREADABLE_DATE === $mapped ) {
			++$state->unreadable_date;

			return $this->advance( $state, $id );
		}
		$result = is_array( $mapped ) ? $this->emails->insert_migrated( $mapped ) : null;
		if ( null === $result ) {
			$tries = $state->failing_id === $id ? $state->failing_tries + 1 : 1;
			if ( $tries >= MigrationState::MAX_TRIES ) {
				++$state->copy_failed;

				return $this->advance( $state, $id );
			}
			$state->failing_id    = $id;
			$state->failing_tries = $tries;
			$this->state->put( $state->to_array() );

			return false;
		}
		if ( EmailRepository::COPIED === $result ) {
			++$state->copied;
		} else {
			++$state->already_copied;
		}

		return $this->advance( $state, $id );
	}

	/**
	 * Moves the cursor past a row and saves the state; false when it cannot be saved.
	 *
	 * A failed save stops the run: the next run reloads the saved state and
	 * deals with the row again (it then counts as already copied).
	 *
	 * @param MigrationState $state State.
	 * @param int            $id    Old ID dealt with.
	 */
	private function advance( MigrationState $state, int $id ): bool {
		$state->cursor        = $id;
		$state->failing_id    = 0;
		$state->failing_tries = 0;

		return $this->state->put( $state->to_array() );
	}

	/**
	 * Marks the migration done after counting the rows in scope; false when
	 * they cannot be counted or the state cannot be saved.
	 *
	 * @param MigrationState $state State.
	 */
	private function finish( MigrationState $state ): bool {
		$in_scope = $this->legacy->count_scope( 0, $state->snapshot_max, $state->cutoff );

		return null !== $in_scope && $this->end( $state, MigrationState::DONE, $in_scope );
	}

	/**
	 * Ends the migration as done or cancelled. The new state is saved first;
	 * only then does it take effect and the scheduled run is cleared. False
	 * when it could not be saved (nothing changes).
	 *
	 * @param MigrationState $state    State.
	 * @param string         $status   MigrationState::DONE or CANCELLED.
	 * @param int|null       $in_scope Rows in scope, when done.
	 */
	private function end( MigrationState $state, string $status, ?int $in_scope = null ): bool {
		$previous            = array( $state->status, $state->finished_gmt, $state->in_scope );
		$state->status       = $status;
		$state->finished_gmt = gmdate( 'Y-m-d H:i:s' );
		$state->in_scope     = $in_scope ?? $state->in_scope;
		if ( ! $this->state->put( $state->to_array() ) ) {
			list( $state->status, $state->finished_gmt, $state->in_scope ) = $previous;

			return false;
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		$this->overview->forget();

		return true;
	}

	/**
	 * Schedules a run when a migration is running (after reactivation).
	 */
	public function reschedule(): void {
		$state = $this->state();
		if ( null !== $state && MigrationState::RUNNING === $state->status ) {
			$this->schedule( 0 );
		}
	}

	/**
	 * Schedules the next cron run unless one is already scheduled.
	 *
	 * @param int $delay Seconds from now.
	 */
	private function schedule( int $delay ): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
		}
	}
}
