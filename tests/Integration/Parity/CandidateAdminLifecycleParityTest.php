<?php
/**
 * AdminLifecycleParityTest against the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Runs every AdminLifecycleParityTest case against src/ (checkpoint 1B).
 *
 * @coversNothing
 * @group parity
 * @group parity-candidate
 */
final class CandidateAdminLifecycleParityTest extends AdminLifecycleParityTest {

	/**
	 * The rebuilt runtime.
	 */
	protected static function make_runtime(): Runtime {
		return new CandidateRuntime();
	}

	/**
	 * The rebuilt runtime fixes the typo in the menu label (D45, Anand 2026-12-21).
	 */
	protected static function submenu_label(): string {
		return 'Email Logs';
	}
}
