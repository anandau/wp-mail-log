<?php
/**
 * Composition root of the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Bootstrap;

use wpdb;
use WPVibes\WPMailLog\Application\Capture\CaptureService;
use WPVibes\WPMailLog\Application\Capture\InMemoryOmissionRecorder;
use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Application\Replay\ReplayService;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyRowBuilder;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Rest\V1\LegacyRoutes;

/**
 * Wires services with constructor injection and registers their hooks.
 *
 * Not loaded by wp-mail-log.php until checkpoint 1F (cutover); in checkpoint
 * 1B only the parity and decision tests construct it.
 */
final class Plugin {

	/**
	 * Legacy table access.
	 *
	 * @var LegacyEntryRepository
	 */
	private LegacyEntryRepository $repository;

	/**
	 * Wp_mail capture.
	 *
	 * @var CaptureService
	 */
	private CaptureService $capture;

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
	 * @param OmissionRecorder|null                 $omissions    Omission counters (in memory until 1C).
	 * @param (callable(string, string): bool)|null $upload_mover Upload mover for replay, injectable for tests.
	 * @param SiteUploads|null                      $uploads      Current site's uploads, injectable for tests.
	 */
	public function __construct(
		wpdb $db,
		?OmissionRecorder $omissions = null,
		private readonly mixed $upload_mover = null,
		?SiteUploads $uploads = null,
	) {
		$this->uploads    = $uploads ?? new SiteUploads();
		$this->repository = new LegacyEntryRepository( $db );
		$this->capture    = new CaptureService(
			new LegacyRowBuilder( $this->uploads ),
			$this->repository,
			$omissions ?? new InMemoryOmissionRecorder()
		);
	}

	/**
	 * Registers capture on wp_mail at priority 10, as v1.1.6 does.
	 */
	public function register_capture(): void {
		add_filter( 'wp_mail', array( $this->capture, 'on_wp_mail' ), 10 );
	}

	/**
	 * Registers the wml/v1 routes; call on rest_api_init.
	 */
	public function register_rest_routes(): void {
		$mover = is_callable( $this->upload_mover ) ? $this->upload_mover : null;
		( new LegacyRoutes( $this->repository, new ReplayService( $this->repository, $this->uploads, $mover ), $this->uploads ) )->register();
	}

	/**
	 * Registers the legacy table check on plugins_loaded and capture, as the v1.1.6 bootstrap does.
	 */
	public function register_lifecycle(): void {
		add_action( 'plugins_loaded', array( $this->repository, 'ensure_table' ) );
		$this->register_capture();
	}
}
