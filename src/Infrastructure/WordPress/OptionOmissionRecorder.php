<?php
/**
 * Counts of emails that could not be logged, in an option (D31 B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Domain\Capture\Omission;

/**
 * A non-autoloaded option holding, per reason, a count and the last time in
 * UTC: `[reason => ['count' => int, 'last_gmt' => 'Y-m-d H:i:s']]`. Never a
 * recipient, subject or body.
 *
 * Accepted limits (Anand, D31 B): two events at the same moment can overwrite
 * each other, and during a database outage the option cannot be written either,
 * so the counts are a lower bound ("at least N").
 */
final class OptionOmissionRecorder implements OmissionRecorder {

	/**
	 * Option name.
	 */
	public const OPTION = 'wml_capture_omissions';

	/**
	 * {@inheritDoc}
	 *
	 * @param string $reason One of Omission::STORE; anything else is recorded as capture_error.
	 * @param int    $time   Unix time.
	 */
	public function record( string $reason, int $time ): void {
		if ( ! in_array( $reason, Omission::STORE, true ) ) {
			$reason = Omission::CAPTURE_ERROR;
		}
		$counts            = $this->stored();
		$counts[ $reason ] = array(
			'count'    => ( $counts[ $reason ]['count'] ?? 0 ) + 1,
			'last_gmt' => gmdate( 'Y-m-d H:i:s', $time ),
		);
		update_option( self::OPTION, $counts, false );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, array{count: int, last_seen: int}>
	 */
	public function totals(): array {
		$totals = array();
		foreach ( $this->stored() as $reason => $entry ) {
			$seen              = strtotime( $entry['last_gmt'] . ' UTC' );
			$totals[ $reason ] = array(
				'count'     => $entry['count'],
				'last_seen' => false === $seen ? 0 : $seen,
			);
		}

		return $totals;
	}

	/**
	 * Valid stored entries.
	 *
	 * @return array<string, array{count: int, last_gmt: string}>
	 */
	private function stored(): array {
		$value  = get_option( self::OPTION, array() );
		$counts = array();
		foreach ( is_array( $value ) ? $value : array() as $reason => $entry ) {
			if ( is_string( $reason ) && in_array( $reason, Omission::STORE, true ) && is_array( $entry )
				&& isset( $entry['count'], $entry['last_gmt'] ) && is_int( $entry['count'] ) && is_string( $entry['last_gmt'] ) ) {
				$counts[ $reason ] = array(
					'count'    => $entry['count'],
					'last_gmt' => $entry['last_gmt'],
				);
			}
		}

		return $counts;
	}
}
