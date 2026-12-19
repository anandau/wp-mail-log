<?php
/**
 * Composition root of the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Bootstrap;

use wpdb;
use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Application\Replay\ReplayService;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Rest\V1\LegacyRoutes;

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
	}

	/**
	 * Registers capture, failure observation and the store's provisioning triggers (D33, D34).
	 */
	public function register_capture(): void {
		$this->store->register();
	}

	/**
	 * Registers the wml/v1 routes; call on rest_api_init.
	 */
	public function register_rest_routes(): void {
		$mover = is_callable( $this->upload_mover ) ? $this->upload_mover : null;
		( new LegacyRoutes( $this->store->emails, new ReplayService( $this->uploads, $mover ), $this->uploads, $this->int_size ) )->register();
	}

	/**
	 * Registers the runtime's hooks for a normal request. Unlike v1.1.6, nothing
	 * checks or creates the old table on plugins_loaded (D35).
	 */
	public function register_lifecycle(): void {
		$this->register_capture();
	}

	/**
	 * Plugin activation: provision the store (D33).
	 */
	public function activate(): void {
		$this->store->maintenance->activate();
	}

	/**
	 * Plugin deactivation: stop the hourly maintenance event.
	 */
	public function deactivate(): void {
		$this->store->maintenance->deactivate();
	}
}
