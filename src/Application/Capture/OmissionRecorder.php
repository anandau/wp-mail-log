<?php
/**
 * Records attempts that were not logged (D25).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

/**
 * Bounded counters: a reason and a time only, never recipients, subjects or bodies.
 *
 * Persistent storage is part of the checkpoint 1C schema approval (D20); until
 * then the runtime uses InMemoryOmissionRecorder.
 */
interface OmissionRecorder {

	/**
	 * Records one omission.
	 *
	 * @param string $reason One of Omission::ALL.
	 * @param int    $time   Unix time.
	 */
	public function record( string $reason, int $time ): void;

	/**
	 * Per-reason totals and the last time seen.
	 *
	 * @return array<string, array{count: int, last_seen: int}>
	 */
	public function totals(): array;
}
