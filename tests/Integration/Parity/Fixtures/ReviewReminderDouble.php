<?php
/**
 * Test double for the prefixed review-reminder class (Phase 1A, review F3).
 *
 * Loaded only by CaptureParityTest after it has pinned the absent-class case.
 * The private package itself is not used (D13).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder;

/**
 * Records increment() calls instead of storing a counter.
 */
final class ReviewReminder {

	/**
	 * Recorded calls as [plugin_slug, option_key].
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	public static array $increments = array();

	/**
	 * Records one increment.
	 *
	 * @param string $plugin_slug Plugin slug.
	 * @param string $key         Counter key.
	 */
	public static function increment( string $plugin_slug, string $key ): void {
		self::$increments[] = array( $plugin_slug, $key );
	}
}
