<?php
/**
 * Observes wp_mail() and writes `{prefix}wml_emails` (D34).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

use Throwable;
use WPVibes\WPMailLog\Domain\Capture\Omission;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\SourceResolver;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner;

/**
 * The wp_mail filter callback, registered at PHP_INT_MAX. It returns the
 * arguments it received, unchanged, and never throws; an email that cannot be
 * stored is counted (D31 B) and mail proceeds.
 *
 * The record shows the arguments as they are at this callback: after every
 * callback at a lower priority and every callback registered earlier at the
 * same priority (documented limit, round 3 F7).
 */
final class EmailCaptureService {

	/**
	 * Capture priority.
	 */
	public const PRIORITY = PHP_INT_MAX;

	/**
	 * Prefixed review-reminder class (optional; D13).
	 */
	private const REVIEW_REMINDER = '\WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder';

	/**
	 * Creates the service.
	 *
	 * @param EmailRecordBuilder $builder     Row builder.
	 * @param EmailRepository    $emails      Email table.
	 * @param StoreProvisioner   $provisioner Readiness.
	 * @param RequestContext     $request     Request ID and call numbers.
	 * @param SourceResolver     $sources     Origin of the call.
	 * @param OmissionRecorder   $omissions   Counts of emails not logged.
	 * @param CaptureTag         $tag         Finds the test email's logged copy (D57).
	 */
	public function __construct(
		private readonly EmailRecordBuilder $builder,
		private readonly EmailRepository $emails,
		private readonly StoreProvisioner $provisioner,
		private readonly RequestContext $request,
		private readonly SourceResolver $sources,
		private readonly OmissionRecorder $omissions,
		private readonly CaptureTag $tag = new CaptureTag(),
	) {}

	/**
	 * Filter callback for wp_mail.
	 *
	 * @param mixed $atts wp_mail() arguments.
	 * @return mixed The same arguments.
	 */
	public function on_wp_mail( mixed $atts ): mixed {
		$call  = $this->request->begin_call();
		$owned = $this->tag->claim( is_array( $atts ) ? ( $atts['to'] ?? null ) : null );
		try {
			if ( is_array( $atts ) ) {
				$this->capture( $atts, $call, $owned );
			} else {
				$this->record( Omission::CAPTURE_ERROR ); // Another filter returned a non-array; nothing reliable to store.
			}
		} catch ( Throwable $e ) {
			unset( $e );
			$this->record( Omission::CAPTURE_ERROR );
		}

		return $atts;
	}

	/**
	 * Stores one email.
	 *
	 * @param array<mixed> $atts  wp_mail() arguments.
	 * @param int          $call  Call number.
	 * @param bool         $owned Whether it is the test email's own capture.
	 */
	private function capture( array $atts, int $call, bool $owned ): void {
		if ( ! $this->provisioner->is_ready() ) {
			$this->record( Omission::STORAGE_NOT_READY );
			return;
		}

		$content = $this->builder->build( $atts );
		if ( null === $content ) {
			$this->record( Omission::ENCODING_UNSUPPORTED );
			return;
		}

		$id = $this->emails->insert_captured(
			$content,
			$this->sources->resolve_current(),
			SourceResolver::context(),
			$this->request->request_id(),
			$call,
			gmdate( 'Y-m-d H:i:s' )
		);
		if ( null === $id ) {
			$this->record( Omission::INSERT_FAILED );
			return;
		}
		if ( $owned ) {
			$this->tag->logged( $id );
		}

		$increment = array( self::REVIEW_REMINDER, 'increment' );
		if ( class_exists( self::REVIEW_REMINDER ) && is_callable( $increment ) ) {
			$increment( 'wp-mail-log', 'emails_logged' );
		}
	}

	/**
	 * Counts an email that was not logged; a failing recorder is ignored.
	 *
	 * @param string $reason One of Omission::STORE.
	 */
	private function record( string $reason ): void {
		try {
			$this->omissions->record( $reason, time() );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}
}
