<?php
/**
 * Deletes the old log after the administrator confirms it (D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The one admin-confirmed DROP of the old table (D36).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MigrationRefused carries a fixed reason code; the routes escape the message they show.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use wpdb;
use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Migration\MigrationRefused;
use WPVibes\WPMailLog\Application\Migration\MigrationService;
use WPVibes\WPMailLog\Application\Migration\OldLogOverview;
use WPVibes\WPMailLog\Domain\Capture\LegacySchema;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;

/**
 * Runs `DROP TABLE IF EXISTS` on exactly `{prefix}wml_entries` of the current
 * site, then deletes `wml_db_version` so that v1.1.6, if the site goes back to
 * it, creates a new, empty table and keeps logging. `wpv_wml_settings` is kept.
 *
 * Only an administrator's confirmed request on the upgrade screen calls it
 * (REST, `manage_options`, nonce); never cron, upgrade or activation. Refused
 * while a migration is running (or a runner holds the lock), with an empty
 * table prefix, or when the table is missing. When the database user cannot
 * drop tables, nothing changes.
 *
 * The confirmed delete is recorded (`wml_old_log_removal`) before the DROP
 * and cleared only after every clean-up step is verified. If a step fails
 * after the DROP, the delete is reported as unfinished (CLEANUP_FAILED) and a
 * repeated request, finding the table gone and the record present, finishes
 * the clean-up. Without the record, a missing table is refused as before.
 */
final class LegacyTableRemover {

	public const REMOVAL_OPTION = 'wml_old_log_removal';

	/**
	 * Creates the remover.
	 *
	 * @param wpdb                  $db       Connection; its prefix follows switch_to_blog().
	 * @param LegacyEntryRepository $legacy   Old table.
	 * @param MigrationLock         $lock     Per-site migration lock.
	 * @param OptionRow             $state    `wml_migration_state`.
	 * @param OptionRow             $control  `wml_migration_control`.
	 * @param OldLogOverview        $overview Cached screen numbers.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly LegacyEntryRepository $legacy,
		private readonly MigrationLock $lock,
		private readonly OptionRow $state,
		private readonly OptionRow $control,
		private readonly OldLogOverview $overview,
	) {}

	/**
	 * Drops the old table of the current site, or finishes the clean-up of
	 * an earlier confirmed delete.
	 *
	 * @throws MigrationRefused When the delete is not allowed, the table could not be dropped, or the clean-up is unfinished.
	 */
	public function remove(): void {
		if ( '' === $this->db->prefix ) {
			throw new MigrationRefused( MigrationRefused::INVALID_PREFIX );
		}
		if ( ! $this->lock->acquire() ) {
			throw new MigrationRefused( $this->lock->failed() ? MigrationRefused::DATABASE_ERROR : MigrationRefused::MIGRATION_RUNNING );
		}
		try {
			$removal = new OptionRow( $this->db, self::REMOVAL_OPTION );
			if ( ! $this->legacy->exists() ) {
				$pending = $removal->get();
				if ( $removal->failed() ) {
					throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
				}
				if ( null === $pending ) {
					throw new MigrationRefused( MigrationRefused::OLD_LOG_MISSING );
				}
				$this->clean_up( $removal );

				return;
			}
			$state = MigrationState::from( $this->state->get() );
			if ( null === $state && $this->state->failed() ) {
				throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
			}
			if ( null !== $state && MigrationState::RUNNING === $state->status ) {
				throw new MigrationRefused( MigrationRefused::MIGRATION_RUNNING );
			}
			if ( ! $removal->put( gmdate( 'Y-m-d H:i:s' ) ) ) {
				throw new MigrationRefused( MigrationRefused::DATABASE_ERROR );
			}
			$table    = $this->db->prefix . LegacySchema::TABLE_SUFFIX;
			$suppress = $this->db->suppress_errors( true );
			try {
				$sql     = $this->db->prepare( 'DROP TABLE IF EXISTS %i', $table );
				$dropped = is_string( $sql ) ? $this->db->query( $sql ) : false;
			} finally {
				$this->db->suppress_errors( $suppress );
			}
			if ( false === $dropped || $this->legacy->exists() ) {
				$removal->delete(); // Nothing was dropped; a later missing table is not this delete.
				throw new MigrationRefused( MigrationRefused::DROP_FAILED );
			}
			$this->clean_up( $removal );
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * Whether a confirmed delete dropped the table but did not finish its
	 * clean-up (the screen then offers to finish it).
	 */
	public function cleanup_pending(): bool {
		$removal = new OptionRow( $this->db, self::REMOVAL_OPTION );

		return null !== $removal->get() && ! $this->legacy->exists();
	}

	/**
	 * After the DROP: deletes `wml_db_version` and the migration options,
	 * verifies each, then clears the record of the delete.
	 *
	 * @param OptionRow $removal `wml_old_log_removal`.
	 * @throws MigrationRefused When a step fails; the record stays so a retry finishes it.
	 */
	private function clean_up( OptionRow $removal ): void {
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$this->overview->forget();
		delete_transient( LogList::OLD_TOTAL_CACHE );

		$version = new OptionRow( $this->db, LegacySchema::VERSION_OPTION );
		$ok      = $version->delete() && $this->state->delete() && $this->control->delete();
		wp_cache_delete( 'alloptions', 'options' ); // wml_db_version is autoloaded by v1.1.6.
		foreach ( array( $version, $this->state, $this->control ) as $option ) {
			$ok = $ok && null === $option->get() && ! $option->failed();
		}
		if ( ! $ok || ! $removal->delete() ) {
			throw new MigrationRefused( MigrationRefused::CLEANUP_FAILED );
		}
	}
}
