<?php
/**
 * Automatic clean-up of old emails (Phase 2, 2D).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Retention;

use Throwable;
use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionRow;
use WPVibes\WPMailLog\Infrastructure\WordPress\SettingsStore;
use wpdb;

/**
 * Deletes emails older than the chosen number of days from `wml_emails`
 * (D52 A). Off until an administrator chooses a number of days; the old
 * table is never touched, and failure records keep their own cap.
 *
 * A daily WP-Cron event runs while retention is on. Each run deletes in
 * batches of BATCH, oldest first through the `created_gmt` index, within
 * BUDGET seconds; when emails remain, a follow-up run is scheduled a minute
 * later. A named lock keeps two runs from overlapping. Before every batch
 * the run reads the setting from the database, not the object cache, so an
 * administrator switching it off or keeping emails longer in another
 * request stops the run before its next batch; a setting that cannot be
 * read stops it too. Each run's outcome is kept in STATE for the Settings
 * screen. Never throws.
 */
final class RetentionService {

	/**
	 * The daily event.
	 */
	public const CRON_HOOK = 'wml_retention';

	/**
	 * Argument of a follow-up run, which keeps it apart from the daily event.
	 */
	public const CONTINUE = 'continue';

	/**
	 * Option holding the last run's outcome (not autoloaded).
	 */
	public const STATE = 'wml_retention_state';

	/**
	 * Emails deleted per batch.
	 */
	public const BATCH = 500;

	/**
	 * Seconds one run may spend.
	 */
	public const BUDGET = 20;

	/**
	 * Clock, for tests.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Creates the service.
	 *
	 * @param SettingsStore   $settings Stored settings.
	 * @param EmailRepository $emails   Email table.
	 * @param DeleteService   $deleter  The one delete path, which also clears the list's cached totals.
	 * @param wpdb            $db       Connection for the run lock.
	 * @param callable|null   $clock    Current Unix time; time() when null.
	 *
	 * @phpstan-param (callable(): int)|null $clock
	 */
	public function __construct(
		private readonly SettingsStore $settings,
		private readonly EmailRepository $emails,
		private readonly DeleteService $deleter,
		private readonly wpdb $db,
		?callable $clock = null,
	) {
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Registers the event's callback.
	 */
	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'on_cron' ) );
	}

	/**
	 * The event's callback: one run.
	 *
	 * @param string $mode CONTINUE for a follow-up run; '' for the daily event.
	 */
	public function on_cron( string $mode = '' ): void {
		$this->run( $mode );
	}

	/**
	 * Schedules the daily event while retention is on and removes every
	 * scheduled run while it is off.
	 */
	public function schedule(): void {
		if ( 0 === $this->settings->retention_days() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_clear_scheduled_hook( self::CRON_HOOK, array( self::CONTINUE ) );

			return;
		}
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( ( $this->clock )() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Removes every scheduled run (plugin deactivation).
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::CRON_HOOK, array( self::CONTINUE ) );
	}

	/**
	 * One run: deletes old emails until none remain, the budget is spent or
	 * retention is switched off.
	 *
	 * @param string $mode CONTINUE for a follow-up run; '' for the daily event.
	 * @return int|null Emails deleted, or null when the run did not happen (off, or another run holds the lock).
	 */
	public function run( string $mode = '' ): ?int {
		unset( $mode );
		$days = $this->policy();
		if ( 0 === $days ) {
			$this->unschedule();

			return null;
		}
		if ( null === $days ) {
			return null; // Unreadable: delete nothing; the next daily run tries again.
		}
		$lock = new MigrationLock( $this->db, 'ret' );
		if ( ! $lock->acquire() ) {
			return null;
		}

		$started  = ( $this->clock )();
		$cutoff   = self::cutoff( $started, $days );
		$deleted  = 0;
		$complete = false;
		$error    = false;
		try {
			while ( ( $this->clock )() - $started < self::BUDGET ) {
				$current = $this->policy();
				if ( null === $current ) {
					$error = true;
					break;
				}
				if ( $current !== $days ) {
					break; // Changed or switched off during the run.
				}
				$ids = $this->emails->ids_before( $cutoff, self::BATCH );
				if ( null === $ids ) {
					$error = true;
					break;
				}
				if ( array() === $ids ) {
					$complete = true;
					break;
				}
				$count = $this->deleter->delete( $ids, PHP_INT_MAX );
				if ( null === $count ) {
					$error = true;
					break;
				}
				$deleted += $count;
			}
		} catch ( Throwable $e ) {
			unset( $e );
			$error = true;
		} finally {
			$lock->release();
		}

		update_option(
			self::STATE,
			array(
				'ran'      => $started,
				'deleted'  => $deleted,
				'complete' => $complete,
				'error'    => $error,
			),
			false
		);
		if ( ! $complete && ! $error && $this->policy() === $days && false === wp_next_scheduled( self::CRON_HOOK, array( self::CONTINUE ) ) ) {
			wp_schedule_single_event( ( $this->clock )() + MINUTE_IN_SECONDS, self::CRON_HOOK, array( self::CONTINUE ) );
		}

		return $deleted;
	}

	/**
	 * The retention as stored now, read from the database past any object
	 * cache, or null when it cannot be read.
	 */
	private function policy(): ?int {
		$row   = new OptionRow( $this->db, SettingsStore::OPTION );
		$value = $row->get();

		return $row->failed() ? null : SettingsStore::retention_in( $value );
	}

	/**
	 * How many emails a retention of $days would delete now, or null on a
	 * database error.
	 *
	 * @param int $days Days, 1 or more.
	 */
	public function preview( int $days ): ?int {
		return $this->emails->count_before( self::cutoff( ( $this->clock )(), $days ) );
	}

	/**
	 * The last run's outcome, or null before the first run.
	 *
	 * @return array{ran: int, deleted: int, complete: bool, error: bool}|null
	 */
	public function last_run(): ?array {
		$state = get_option( self::STATE, null );
		if ( ! is_array( $state ) || ! is_int( $state['ran'] ?? null ) ) {
			return null;
		}

		return array(
			'ran'      => $state['ran'],
			'deleted'  => is_int( $state['deleted'] ?? null ) ? $state['deleted'] : 0,
			'complete' => true === ( $state['complete'] ?? null ),
			'error'    => true === ( $state['error'] ?? null ),
		);
	}

	/**
	 * When the next run is due, as a Unix time, or null when none is scheduled.
	 */
	public function next_run(): ?int {
		$times = array_filter( array( wp_next_scheduled( self::CRON_HOOK ), wp_next_scheduled( self::CRON_HOOK, array( self::CONTINUE ) ) ), 'is_int' );

		return array() === $times ? null : min( $times );
	}

	/**
	 * Emails logged before this UTC time are deleted.
	 *
	 * @param int $now  Unix time.
	 * @param int $days Days.
	 */
	public static function cutoff( int $now, int $days ): string {
		return gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
	}
}
