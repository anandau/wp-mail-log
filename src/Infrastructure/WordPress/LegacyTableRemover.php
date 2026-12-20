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
 */
final class LegacyTableRemover {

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
	 * Drops the old table of the current site.
	 *
	 * @throws MigrationRefused When the delete is not allowed or the table could not be dropped.
	 */
	public function remove(): void {
		if ( '' === $this->db->prefix ) {
			throw new MigrationRefused( MigrationRefused::INVALID_PREFIX );
		}
		if ( ! $this->lock->acquire() ) {
			throw new MigrationRefused( MigrationRefused::MIGRATION_RUNNING );
		}
		try {
			$state = MigrationState::from( $this->state->get() );
			if ( null !== $state && MigrationState::RUNNING === $state->status ) {
				throw new MigrationRefused( MigrationRefused::MIGRATION_RUNNING );
			}
			if ( ! $this->legacy->exists() ) {
				throw new MigrationRefused( MigrationRefused::OLD_LOG_MISSING );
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
				throw new MigrationRefused( MigrationRefused::DROP_FAILED );
			}
			delete_option( LegacySchema::VERSION_OPTION );
			$this->state->delete();
			$this->control->delete();
			wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
			$this->overview->forget();
			delete_transient( LogList::OLD_TOTAL_CACHE );
		} finally {
			$this->lock->release();
		}
	}
}
