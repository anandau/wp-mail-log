<?php
/**
 * DeleteAndSettingsRouteParityTest against the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Runs every DeleteAndSettingsRouteParityTest case against src/ (checkpoint 1B).
 *
 * @coversNothing
 * @group parity
 * @group parity-candidate
 */
final class CandidateDeleteAndSettingsRouteParityTest extends DeleteAndSettingsRouteParityTest {

	/**
	 * The rebuilt runtime.
	 */
	protected static function make_runtime(): Runtime {
		return new CandidateRuntime();
	}
}
