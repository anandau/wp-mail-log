<?php
/**
 * Correlated attempt outcome (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Proofs\Correlation;

/**
 * Terminal state of one observed wp_mail() attempt.
 *
 * Statuses follow ARCHITECTURE.md §4: `sent` means the transport reported
 * success (not inbox delivery); `externally_handled` means a pre_wp_mail
 * short-circuit took over; `unknown` covers every ambiguous or missing outcome.
 */
final class Outcome {

	/**
	 * Creates an outcome.
	 *
	 * @param string      $attempt_uuid  Attempt UUID.
	 * @param string      $status        sent|failed|externally_handled|unknown.
	 * @param string      $reason        Machine-readable reason.
	 * @param int         $depth         Nesting depth of the wp_mail() call (1 = outermost).
	 * @param string|null $error_code    Bounded error code.
	 * @param string|null $error_message Redacted, bounded error message.
	 * @param int         $duration_ms   Milliseconds from observation to outcome.
	 */
	public function __construct(
		public readonly string $attempt_uuid,
		public readonly string $status,
		public readonly string $reason,
		public readonly int $depth,
		public readonly ?string $error_code = null,
		public readonly ?string $error_message = null,
		public readonly int $duration_ms = 0,
	) {}
}
