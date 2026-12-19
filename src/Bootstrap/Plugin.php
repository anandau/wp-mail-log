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
use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Replay\ReplayService;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Rest\V1\LegacyRoutes;
use WPVibes\WPMailLog\Rest\V2\LogRoutes;

/**
 * Wires services with constructor injection and registers their hooks.
 *
 * New email goes only to `wml_emails` (D34); the old `wml_entries` table is
 * never written, altered or created (D35). Not loaded by wp-mail-log.php
 * until checkpoint 1F (cutover); until then only tests construct it.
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
		$this->uploads = $uploads ?? new SiteUploads();
		$this->store   = new StoreRuntime( $db, $plugin_dir, null, $omissions );
		$this->legacy  = new LegacyEntryRepository( $db );
		$this->admin   = new AdminPage( rtrim( $plugin_dir, '/\\' ), plugin_dir_url( rtrim( $plugin_dir, '/\\' ) . '/wp-mail-log.php' ) );
	}

	/**
	 * Registers capture, failure observation and the store's provisioning triggers (D33, D34).
	 */
	public function register_capture(): void {
		$this->store->register();
	}

	/**
	 * Registers the wml/v1 and wml/v2 routes; call on rest_api_init.
	 */
	public function register_rest_routes(): void {
		$mover   = is_callable( $this->upload_mover ) ? $this->upload_mover : null;
		$deleter = new DeleteService( $this->store->emails );
		$replay  = new ReplayService( $this->uploads, $mover );
		( new LegacyRoutes( $this->store->emails, $deleter, $replay, $this->uploads, $this->int_size ) )->register();
		( new LogRoutes( new LogList( $this->store->emails, $this->legacy, $this->store->failures ), $deleter, $this->store->omissions, $this->uploads, $replay ) )->register();
	}

	/**
	 * Registers the runtime's hooks for a normal request: capture and the
	 * admin screen. Unlike v1.1.6, nothing checks or creates the old table on
	 * plugins_loaded (D35).
	 */
	public function register_lifecycle(): void {
		$this->register_capture();
		$this->admin->register();
	}

	/**
	 * Plugin activation: provision the store (D33).
	 */
	public function activate(): void {
		delete_transient( LogList::OLD_TOTAL_CACHE ); // A re-upgrade recounts the old log (D35).
		delete_transient( LogList::NEW_TOTAL_CACHE );
		$this->store->maintenance->activate();
	}

	/**
	 * Plugin deactivation: stop the hourly maintenance event.
	 */
	public function deactivate(): void {
		$this->store->maintenance->deactivate();
	}
}
