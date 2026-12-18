<?php
/**
 * Observes wp_mail() and writes legacy rows.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

use Throwable;
use WPVibes\WPMailLog\Domain\Capture\Omission;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyRowBuilder;

/**
 * The wp_mail filter callback. It always returns the arguments it received,
 * unchanged, and never throws: any failure is counted and mail proceeds.
 */
final class CaptureService {

	/**
	 * Prefixed review-reminder class (optional; D13).
	 */
	private const REVIEW_REMINDER = '\WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder';

	/**
	 * Creates the service.
	 *
	 * @param LegacyRowBuilder      $builder    Row builder.
	 * @param LegacyEntryRepository $repository Legacy table.
	 * @param OmissionRecorder      $omissions  Omission counters.
	 */
	public function __construct(
		private readonly LegacyRowBuilder $builder,
		private readonly LegacyEntryRepository $repository,
		private readonly OmissionRecorder $omissions,
	) {}

	/**
	 * Filter callback for wp_mail.
	 *
	 * @param mixed $atts wp_mail() arguments.
	 * @return mixed The same arguments.
	 */
	public function on_wp_mail( mixed $atts ): mixed {
		try {
			$this->capture( is_array( $atts ) ? $atts : array() );
		} catch ( Throwable $e ) {
			unset( $e );
			$this->record( Omission::CAPTURE_ERROR );
		}

		return $atts;
	}

	/**
	 * Records an omission; a failing recorder is ignored so mail is never affected.
	 *
	 * @param string $reason One of Omission::ALL.
	 */
	private function record( string $reason ): void {
		try {
			$this->omissions->record( $reason, time() );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Builds, checks and stores one attempt.
	 *
	 * @param array<mixed> $atts wp_mail() arguments.
	 */
	private function capture( array $atts ): void {
		$result = $this->builder->build( $atts );
		if ( null === $result->row ) {
			$this->record( $result->reason ?? Omission::CAPTURE_ERROR );
			return;
		}

		$row                 = $result->row;
		$row['sent_date']    = current_time( 'mysql' );
		$row['captured_gmt'] = current_time( 'mysql', true );

		if ( null === $this->repository->insert( $row ) ) {
			$this->record( Omission::INSERT_FAILED );
			return;
		}

		$increment = array( self::REVIEW_REMINDER, 'increment' );
		if ( class_exists( self::REVIEW_REMINDER ) && is_callable( $increment ) ) {
			$increment( 'wp-mail-log', 'emails_logged' );
		}
	}
}
