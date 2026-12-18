<?php
/**
 * Request-local omission counters.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

use WPVibes\WPMailLog\Domain\Capture\Omission;

/**
 * Counts omissions for the current request only (checkpoint 1B, before 1C storage).
 */
final class InMemoryOmissionRecorder implements OmissionRecorder {

	/**
	 * Totals by reason.
	 *
	 * @var array<string, array{count: int, last_seen: int}>
	 */
	private array $totals = array();

	/**
	 * {@inheritDoc}
	 *
	 * @param string $reason One of Omission::ALL; anything else is recorded as capture_error.
	 * @param int    $time   Unix time.
	 */
	public function record( string $reason, int $time ): void {
		if ( ! in_array( $reason, Omission::ALL, true ) ) {
			$reason = Omission::CAPTURE_ERROR;
		}
		$count                   = $this->totals[ $reason ]['count'] ?? 0;
		$this->totals[ $reason ] = array(
			'count'     => $count + 1,
			'last_seen' => $time,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, array{count: int, last_seen: int}>
	 */
	public function totals(): array {
		return $this->totals;
	}
}
