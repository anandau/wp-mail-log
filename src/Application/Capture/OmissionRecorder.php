<?php
/**
 * Records emails that could not be logged (D31 B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

/**
 * Bounded counters: a reason and a time only, never recipients, subjects or
 * bodies. The runtime uses OptionOmissionRecorder.
 */
interface OmissionRecorder {

	/**
	 * Records one omission.
	 *
	 * @param string $reason One of Omission::STORE.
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
