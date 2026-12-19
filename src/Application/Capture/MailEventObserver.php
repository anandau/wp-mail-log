<?php
/**
 * Closes the open call and records observed failures (D32, D38).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

use Throwable;
use WP_Error;
use WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner;

/**
 * Listens to the core mail events after the wp_mail filter:
 * - `pre_wp_mail` (PHP_INT_MAX): a non-null result means another plugin sent
 *   the mail and core fires neither outcome action, so the call is closed;
 * - `wp_mail_succeeded`: closes the call;
 * - `wp_mail_failed`: stores an allowlisted code, the time, the request ID and
 *   the open call, then closes the call.
 *
 * It never changes a value, never stores the error message and never throws.
 */
final class MailEventObserver {

	/**
	 * Creates the observer.
	 *
	 * @param RequestContext   $request     Request ID and open call.
	 * @param FailureStore     $failures    Failure table.
	 * @param StoreProvisioner $provisioner Readiness.
	 */
	public function __construct(
		private readonly RequestContext $request,
		private readonly FailureStore $failures,
		private readonly StoreProvisioner $provisioner,
	) {}

	/**
	 * Registers the listeners.
	 */
	public function register(): void {
		add_filter( 'pre_wp_mail', array( $this, 'on_pre_wp_mail' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( $this, 'on_succeeded' ), PHP_INT_MIN );
		add_action( 'wp_mail_failed', array( $this, 'on_failed' ), PHP_INT_MIN );
	}

	/**
	 * Filter callback for pre_wp_mail.
	 *
	 * @param mixed $result Short-circuit result; null lets core send.
	 * @return mixed The same result.
	 */
	public function on_pre_wp_mail( mixed $result ): mixed {
		if ( null !== $result ) {
			$this->request->close();
		}

		return $result;
	}

	/**
	 * Action callback for wp_mail_succeeded.
	 */
	public function on_succeeded(): void {
		$this->request->close();
	}

	/**
	 * Action callback for wp_mail_failed.
	 *
	 * @param mixed $error The WP_Error core passes.
	 */
	public function on_failed( mixed $error ): void {
		try {
			if ( $this->provisioner->is_ready() ) {
				$this->failures->record( self::code( $error ), gmdate( 'Y-m-d H:i:s' ), $this->request->request_id(), $this->request->open_call() );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		} finally {
			$this->request->close();
		}
	}

	/**
	 * Allowlisted failure code (D32): only what the hook reliably exposes.
	 *
	 * @param mixed $error The WP_Error core passes.
	 */
	public static function code( mixed $error ): string {
		if ( ! $error instanceof WP_Error || 'wp_mail_failed' !== $error->get_error_code() ) {
			return 'other';
		}
		$data      = $error->get_error_data();
		$exception = is_array( $data ) ? ( $data['phpmailer_exception_code'] ?? null ) : null;
		if ( is_int( $exception ) && $exception >= 0 && $exception <= 2 ) {
			return 'phpmailer_' . $exception;
		}

		return 'wp_mail_failed';
	}
}
