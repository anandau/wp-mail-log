<?php
/**
 * The rebuilt runtime under characterization (Phase 1B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

use WPVibes\WPMailLog\Application\Capture\InMemoryOmissionRecorder;
use WPVibes\WPMailLog\Bootstrap\Plugin;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;

/**
 * Builds the src/ runtime for one test. Uploads are copied instead of moved,
 * because move_uploaded_file() only accepts real HTTP uploads.
 */
final class CandidateRuntime implements Runtime {

	/**
	 * Omission counters of this runtime.
	 *
	 * @var InMemoryOmissionRecorder
	 */
	public InMemoryOmissionRecorder $omissions;

	/**
	 * The runtime.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Creates the runtime for the current site.
	 *
	 * @param SiteUploads|null $uploads Uploads service, for filesystem doubles.
	 */
	public function __construct( ?SiteUploads $uploads = null ) {
		global $wpdb;
		$this->omissions = new InMemoryOmissionRecorder();
		$this->plugin    = new Plugin(
			$wpdb,
			$this->omissions,
			static fn( string $from, string $to ): bool => is_file( $from ) && copy( $from, $to ),
			$uploads
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'candidate';
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot_capture(): void {
		$this->plugin->register_capture();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_REST_Server $server REST server for this test.
	 */
	public function boot_rest( \WP_REST_Server $server ): void {
		unset( $server );
		$this->plugin->register_rest_routes();
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot_admin(): void {
		$this->plugin->register_lifecycle();
	}
}
