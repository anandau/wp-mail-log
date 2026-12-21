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
use WPVibes\WPMailLog\Application\Capture\CaptureTag;

/**
 * Sends a test email through the site's own mail setup (Phase 2, 2B, D57 A).
 *
 * The email goes through wp_mail(), so every mail plugin and filter on the
 * site handles it as it would any other email. Capture logs it as an ordinary
 * email with origin `test`. The result is what WordPress reported: the
 * wp_mail() return value and any wp_mail_failed error during the call. It
 * never confirms delivery.
 *
 * Each administrator may send at most LIMIT tests per WINDOW seconds.
 */
final class TestEmailService {

	public const LIMIT  = 5;
	public const WINDOW = 60;

	public const MAX_SUBJECT = 200;
	public const MAX_MESSAGE = 2000;

	public const RATE_LIMITED = 'wml_test_rate_limited';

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
	 * @param CaptureTag             $tag   Tags the captured copy as a test.
	 * @param (callable(): int)|null $clock Current Unix time (tests).
	 */
	public function __construct(
		private readonly CaptureTag $tag,
		private readonly mixed $clock = null,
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
		set_transient( self::RATE_KEY . $user_id, $recent, self::WINDOW );

		$this->failure = null;
		$thrown        = false;
		add_action( 'wp_mail_failed', array( $this, 'on_failure' ), PHP_INT_MAX );
		$this->tag->arm( CaptureTag::TEST, $to );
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
