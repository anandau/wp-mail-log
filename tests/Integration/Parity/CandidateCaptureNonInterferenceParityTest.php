<?php
/**
 * CaptureNonInterferenceParityTest against the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Runs every CaptureNonInterferenceParityTest case against src/ (checkpoint 1B).
 *
 * @coversNothing
 * @group parity
 * @group parity-candidate
 */
final class CandidateCaptureNonInterferenceParityTest extends CaptureNonInterferenceParityTest {

	/**
	 * The rebuilt runtime.
	 */
	protected static function make_runtime(): Runtime {
		return new CandidateRuntime();
	}
}
