<?php
/**
 * Composition root of the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Bootstrap;

use wpdb;
use WPVibes\WPMailLog\Admin\AdminPage;
use WPVibes\WPMailLog\Admin\OldLogNotice;
use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Application\Diagnostics\TestEmailService;
use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Migration\MigrationService;
use WPVibes\WPMailLog\Application\Migration\OldLogOverview;
use WPVibes\WPMailLog\Application\Replay\ReplayHistory;
use WPVibes\WPMailLog\Application\Replay\ReplayService;
use WPVibes\WPMailLog\Application\Retention\RetentionService;
use WPVibes\WPMailLog\Domain\Migration\LegacyRowMapper;
use WPVibes\WPMailLog\Infrastructure\WordPress\ForwardUploads;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyTableRemover;
use WPVibes\WPMailLog\Infrastructure\WordPress\LogCsv;
use WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock;
use WPVibes\WPMailLog\Infrastructure\WordPress\OldLogCsv;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionRow;
use WPVibes\WPMailLog\Infrastructure\WordPress\ReplayStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\SettingsStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreMaintenance;
use WPVibes\WPMailLog\Rest\V1\LegacyRoutes;
use WPVibes\WPMailLog\Rest\V2\LogRoutes;
use WPVibes\WPMailLog\Rest\V2\MigrationRoutes;
use WPVibes\WPMailLog\Rest\V2\SettingsRoutes;
use WPVibes\WPMailLog\Rest\V2\TestEmailRoutes;

/**
 * Wires services with constructor injection and registers their hooks.
 *
 * New email goes only to `wml_emails` (D34); the old `wml_entries` table is
 * never written, altered or created (D35). Its rows are copied, and the
 * table dropped, only when an administrator chooses so on the upgrade
 * screen (D36). wp-mail-log.php constructs it once per request (1F cutover).
 */
final class Plugin {

	/**
	 * Primary store: provisioning, capture, failure observation.
	 *
	 * @var StoreRuntime
	 */
	public readonly StoreRuntime $store;

	/**
	 * Current site's uploads, resolved per call.
	 *
	 * @var SiteUploads
	 */
	private SiteUploads $uploads;

	/**
	 * Old table, read-only (D35).
	 *
	 * @var LegacyEntryRepository
	 */
	private LegacyEntryRepository $legacy;

	/**
	 * The email log admin screen (1E).
	 *
	 * @var AdminPage
	 */
	private AdminPage $admin;

	/**
	 * Optional copy of the old log (D36).
	 *
	 * @var MigrationService
	 */
	public readonly MigrationService $migration;

	/**
	 * Old-log numbers for the upgrade screen (D36).
	 *
	 * @var OldLogOverview
	 */
	private OldLogOverview $overview;

	/**
	 * Confirmed delete of the old table (D36).
	 *
	 * @var LegacyTableRemover
	 */
	private LegacyTableRemover $remover;

	/**
	 * CSV download of the old log (D36 B).
	 *
	 * @var OldLogCsv
	 */
	private OldLogCsv $csv;

	/**
	 * Notice linking to the old-log screen (D36).
	 *
	 * @var OldLogNotice
	 */
	private OldLogNotice $notice;

	/**
	 * CSV export of the email log (Phase 2, 2C).
	 *
	 * @var LogCsv
	 */
	private LogCsv $log_csv;

	/**
	 * Stored settings (Phase 2).
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Automatic clean-up (Phase 2, 2D).
	 *
	 * @var RetentionService
	 */
	private RetentionService $retention;

	/**
	 * Database connection, for the test email's rate-limit lock.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Creates the runtime.
	 *
	 * @param wpdb                                  $db           Database connection; its prefix follows switch_to_blog().
	 * @param string                                $plugin_dir   This plugin's directory, excluded from source attribution.
	 * @param OmissionRecorder|null                 $omissions    Omission counter; the wml_capture_omissions option by default.
	 * @param (callable(string, string): bool)|null $upload_mover Upload mover for replay, injectable for tests.
	 * @param SiteUploads|null                      $uploads      Current site's uploads, injectable for tests.
	 * @param int                                   $int_size     PHP_INT_SIZE, injectable for tests (D37).
	 */
	public function __construct(
		wpdb $db,
		string $plugin_dir,
		?OmissionRecorder $omissions = null,
		private readonly mixed $upload_mover = null,
		?SiteUploads $uploads = null,
		private readonly int $int_size = PHP_INT_SIZE,
	) {
		$this->db      = $db;
		$this->uploads = $uploads ?? new SiteUploads();
		$this->store   = new StoreRuntime( $db, $plugin_dir, null, $omissions );
		$this->legacy  = new LegacyEntryRepository( $db );
		$this->admin   = new AdminPage( rtrim( $plugin_dir, '/\\' ), plugin_dir_url( rtrim( $plugin_dir, '/\\' ) . '/wp-mail-log.php' ), fn(): bool => $this->legacy->exists() || $this->remover->cleanup_pending() );

		$lock            = new MigrationLock( $db );
		$state           = new OptionRow( $db, MigrationService::STATE_OPTION );
		$control         = new OptionRow( $db, MigrationService::CONTROL_OPTION );
		$this->overview  = new OldLogOverview( $this->legacy, $this->store->emails );
		$this->migration = new MigrationService( $this->legacy, $this->store->emails, $lock, $state, $control, new LegacyRowMapper( wp_timezone() ), $this->overview );
		$this->remover   = new LegacyTableRemover( $db, $this->legacy, $lock, $state, $control, $this->overview );
		$this->csv       = new OldLogCsv( $this->legacy );
		$this->log_csv   = new LogCsv( new LogList( $this->store->emails, $this->legacy, $this->store->failures ) );
		$this->notice    = new OldLogNotice( $this->overview, $this->remover );
		$this->settings  = new SettingsStore( $db );
		$this->retention = new RetentionService( $this->settings, $this->store->emails, new DeleteService( $this->store->emails, new ReplayStore( $db ), $this->forwarded() ), $db );
	}

	/**
	 * Registers capture, failure observation and the store's provisioning triggers (D33, D34).
	 */
	public function register_capture(): void {
		$this->store->register();
		// The hourly run also checks kept forward files left noted (D64).
		$forwarded = $this->forwarded();
		add_action(
			StoreMaintenance::CRON_HOOK,
			static function () use ( $forwarded ): void {
				$forwarded->sweep();
			},
			20
		);
	}

	/**
	 * Files kept with forwarded emails (D64), each kept while an email names it.
	 */
	private function forwarded(): ForwardUploads {
		return new ForwardUploads( $this->store->emails, is_callable( $this->upload_mover ) ? $this->upload_mover : null );
	}

	/**
	 * Registers the wml/v1 and wml/v2 routes; call on rest_api_init.
	 */
	public function register_rest_routes(): void {
		$mover   = is_callable( $this->upload_mover ) ? $this->upload_mover : null;
		$replays = new ReplayStore( $this->db );
		$deleter = new DeleteService( $this->store->emails, $replays, $this->forwarded() );
		$replay  = new ReplayService( $this->uploads, $mover, new ReplayHistory( $this->store->tag, $this->store->emails, $replays ), $this->forwarded() );
		( new LegacyRoutes( $this->store->emails, $deleter, $replay, $this->uploads, $this->int_size ) )->register();
		$logs = new LogRoutes( new LogList( $this->store->emails, $this->legacy, $this->store->failures ), $deleter, $this->store->omissions, $this->uploads, $replay, new ReplayHistory( $this->store->tag, $this->store->emails, $replays ) );
		$logs->register();
		( new MigrationRoutes( $this->migration, $this->overview, $this->remover, $logs ) )->register();
		( new TestEmailRoutes( new TestEmailService( $this->store->tag, $this->store->emails, $this->db ), $logs ) )->register();
		( new SettingsRoutes( $this->settings, $this->retention, $logs ) )->register();
	}

	/**
	 * Registers the runtime's hooks for a normal request: capture and the
	 * admin screen. Unlike v1.1.6, nothing checks or creates the old table on
	 * plugins_loaded (D35).
	 */
	public function register_lifecycle(): void {
		$this->register_capture();
		$this->admin->register();
		$this->migration->register();
		$this->csv->register();
		$this->log_csv->register();
		$this->notice->register();
		$this->retention->register();
	}

	/**
	 * Plugin activation: provision the store (D33).
	 */
	public function activate(): void {
		delete_transient( LogList::OLD_TOTAL_CACHE ); // A re-upgrade recounts the old log (D35).
		delete_transient( LogList::NEW_TOTAL_CACHE );
		$this->overview->forget();
		$this->store->maintenance->activate();
		$this->migration->reschedule();
		$this->retention->schedule(); // A re-activated site with retention on resumes its daily clean-up.
	}

	/**
	 * Plugin deactivation: stop the hourly maintenance, migration and clean-up events.
	 */
	public function deactivate(): void {
		$this->store->maintenance->deactivate();
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$this->retention->unschedule();
	}
}
