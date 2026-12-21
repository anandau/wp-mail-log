<?php
/**
 * Sends a test email through the site's mail setup (Phase 2, 2B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Diagnostics;

use Throwable;
use WP_Error;
use wpdb;
use WPVibes\WPMailLog\Application\Capture\CaptureTag;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock;

/**
 * Sends a test email through the site's own mail setup (Phase 2, 2B, D57 A).
 *
 * The email goes through wp_mail(), so every mail plugin and filter on the
 * site handles it as it would any other email. Capture logs it as usual; when
 * CaptureTag identifies its copy, that row's origin becomes `test`. The
 * result is what WordPress reported: the
 * wp_mail() return value and any wp_mail_failed error during the call. It
 * never confirms delivery.
 *
 * Each administrator may send at most LIMIT tests per WINDOW seconds. The
 * check and the reservation run under a per-administrator database lock, so
 * concurrent requests cannot both take the last slot; when the lock or the
 * reservation fails, nothing is sent.
 */
final class TestEmailService {

	public const LIMIT  = 5;
	public const WINDOW = 60;

	public const MAX_SUBJECT = 200;
	public const MAX_MESSAGE = 2000;

	public const RATE_LIMITED = 'wml_test_rate_limited';
	public const BUSY         = 'wml_test_busy';

	/**
	 * Seconds to wait for another request's reservation (it holds the lock
	 * for two queries only).
	 */
	public const LOCK_WAIT = 2;

	private const RATE_KEY = 'wml_test_email_';

	/**
	 * First wp_mail_failed error of the test being sent.
	 *
	 * @var array{code: string, message: string}|null
	 */
	private ?array $failure = null;

	/**
	 * Creates the service.
	 *
	 * @param CaptureTag             $tag       Finds the test's logged copy.
	 * @param EmailRepository        $emails    Marks that copy as a test.
	 * @param wpdb                   $db        Connection for the rate-limit lock.
	 * @param (callable(): int)|null $clock     Current Unix time (tests).
	 * @param int                    $lock_wait Seconds to wait for the lock.
	 */
	public function __construct(
		private readonly CaptureTag $tag,
		private readonly EmailRepository $emails,
		private readonly wpdb $db,
		private readonly mixed $clock = null,
		private readonly int $lock_wait = self::LOCK_WAIT,
	) {}

	/**
	 * Sends one test email.
	 *
	 * @param int    $user_id Sending administrator, for the rate limit.
	 * @param string $to      Validated recipient address.
	 * @param string $subject Subject, already sanitized.
	 * @param string $message Plain-text message, already sanitized.
	 * @return array{sent: bool, email_id: int|null, error: array{code: string, message: string}|null}|WP_Error The result, or why nothing was sent.
	 */
	public function send( int $user_id, string $to, string $subject, string $message ): array|WP_Error {
		$refused = $this->reserve( $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		$this->failure = null;
		$thrown        = false;
		add_action( 'wp_mail_failed', array( $this, 'on_failure' ), PHP_INT_MAX );
		$this->tag->arm( $to );
		try {
			$sent = (bool) wp_mail( $to, $subject, $message, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		} catch ( Throwable $e ) {
			$sent   = false;
			$thrown = true;
			unset( $e );
		} finally {
			$email_id = $this->tag->disarm();
			remove_action( 'wp_mail_failed', array( $this, 'on_failure' ), PHP_INT_MAX );
		}
		if ( null !== $email_id && ! $this->emails->mark_test( $email_id ) ) {
			$email_id = null;
		}

		$error = $this->reported(); // Set by on_failure() during wp_mail().
		if ( $thrown ) {
			$error = array(
				'code'    => 'exception',
				'message' => __( 'Sending stopped with an unexpected error.', 'wpv-wml' ),
			);
		}

		if ( ! $sent && null === $error ) {
			$error = array(
				'code'    => 'not_sent',
				'message' => __( 'WordPress reported that the email was not sent, without giving a reason.', 'wpv-wml' ),
			);
		}

		return array(
			'sent'     => $sent,
			'email_id' => $email_id,
			'error'    => $sent ? null : $error,
		);
	}

	/**
	 * Keeps the first wp_mail_failed error of the test being sent.
	 *
	 * @param mixed $failure The error WordPress reported.
	 */
	public function on_failure( mixed $failure ): void {
		if ( $failure instanceof WP_Error && null === $this->failure ) {
			$this->failure = array(
				'code'    => (string) $failure->get_error_code(),
				'message' => wp_strip_all_tags( $failure->get_error_message() ),
			);
		}
	}

	/**
	 * Takes one of the administrator's LIMIT slots, under the lock.
	 *
	 * @param int $user_id Administrator.
	 * @return WP_Error|null Why no slot was taken, or null when one was.
	 */
	private function reserve( int $user_id ): ?WP_Error {
		$lock = new MigrationLock( $this->db, 'tst' . $user_id, $this->lock_wait );
		if ( ! $lock->acquire() ) {
			return new WP_Error(
				self::BUSY,
				__( 'The test email could not be prepared. Try again in a moment.', 'wpv-wml' ),
				array( 'status' => 503 )
			);
		}
		try {
			$now    = $this->now();
			$recent = $this->recent( $user_id, $now );
			if ( count( $recent ) >= self::LIMIT ) {
				return new WP_Error(
					self::RATE_LIMITED,
					__( 'Too many test emails. Wait a minute and try again.', 'wpv-wml' ),
					array( 'status' => 429 )
				);
			}
			$recent[] = $now;
			if ( ! set_transient( self::RATE_KEY . $user_id, $recent, self::WINDOW ) ) {
				return new WP_Error(
					self::BUSY,
					__( 'The test email could not be prepared. Try again in a moment.', 'wpv-wml' ),
					array( 'status' => 503 )
				);
			}
		} finally {
			$lock->release();
		}

		return null;
	}

	/**
	 * The failure on_failure() kept, if any.
	 *
	 * @return array{code: string, message: string}|null
	 */
	private function reported(): ?array {
		return $this->failure;
	}

	/**
	 * Send times within the window, oldest first.
	 *
	 * @param int $user_id Administrator.
	 * @param int $now     Current Unix time.
	 * @return list<int>
	 */
	private function recent( int $user_id, int $now ): array {
		$stored = get_transient( self::RATE_KEY . $user_id );
		$times  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $time ) {
			if ( is_int( $time ) && $time > $now - self::WINDOW && $time <= $now ) {
				$times[] = $time;
			}
		}

		return $times;
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return is_callable( $this->clock ) ? (int) ( $this->clock )() : time();
	}
}
