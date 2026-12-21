<?php
/**
 * When the store is provisioned and maintained (D33 A).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use Throwable;

/**
 * Provisions on activation, on `init` of the first request whose autoloaded
 * version option is not current (so an update is picked up by any request),
 * on `admin_init` under the same check, and from an hourly event scheduled
 * once provisioning succeeds. The hourly run also re-verifies the tables,
 * prunes old failures and removes resend history rows whose two emails are
 * both gone (2F). Never on the wp_mail path; never throws.
 */
final class StoreMaintenance {

	/**
	 * Hourly event.
	 */
	public const CRON_HOOK = 'wml_store_maintenance';

	/**
	 * Creates the maintenance.
	 *
	 * @param StoreProvisioner $provisioner Tables.
	 * @param FailureStore     $failures    Failure table.
	 * @param ReplayStore|null $replays     Resend history.
	 */
	public function __construct(
		private readonly StoreProvisioner $provisioner,
		private readonly FailureStore $failures,
		private readonly ?ReplayStore $replays = null,
	) {}

	/**
	 * Registers the triggers (the activation hook is registered by the main file at cutover).
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'provision_if_needed' ), 1 );
		add_action( 'admin_init', array( $this, 'provision_if_needed' ) );
		add_action( self::CRON_HOOK, array( $this, 'run' ) );
	}

	/**
	 * Activation: provision now.
	 */
	public function activate(): void {
		$this->provision();
	}

	/**
	 * Deactivation: stop the hourly event.
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Provisions when the recorded version is not current; costs no query otherwise.
	 */
	public function provision_if_needed(): void {
		if ( ! $this->provisioner->is_recorded() ) {
			$this->provision();
		}
	}

	/**
	 * Hourly run: re-verify (and recreate a missing table), then prune
	 * failures and one batch of orphaned history once.
	 */
	public function run(): void {
		try {
			if ( ! $this->provisioner->is_ready() ) {
				$this->provisioner->provision( time() );
				$this->provisioner->forget();
			}
			if ( $this->provisioner->is_ready() ) {
				$this->failures->prune( FailureStore::PRUNE_ON_MAINTENANCE );
				$this->replays?->prune();
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Provisions and schedules the hourly event once the store is ready.
	 */
	private function provision(): void {
		try {
			$result = $this->provisioner->provision( time() );
			if ( $result->is_ready() && false === wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}
}
