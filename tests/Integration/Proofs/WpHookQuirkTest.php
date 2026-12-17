<?php
/**
 * Pinned finding: a core WP_Hook iteration quirk limits non-interference.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use WP_UnitTestCase;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\AttemptObserver;

/**
 * When a callback removes its own (running) priority during an action, WP_Hook
 * skips a later priority if any callback is registered at a lower priority.
 * Registering ANY callback on wp_mail_succeeded therefore changes which later
 * callbacks run in that edge case. The observer behaves exactly like an inert
 * no-op callback here; this test pins the finding so a change in core or in the
 * observer's priorities is noticed.
 *
 * @coversNothing
 * @group proofs
 */
final class WpHookQuirkTest extends WP_UnitTestCase {

	/**
	 * Which callbacks run, with an optional extra registration made first.
	 *
	 * @param callable|null $register Registers the extra callback(s).
	 * @return list<string>
	 */
	private static function run_action( ?callable $register ): array {
		$seen = array();
		$self = static function () use ( &$seen ): void {
			$seen[] = 'removes_own_priority';
			remove_all_actions( 'wp_mail_succeeded', 10 );
		};
		$last = static function () use ( &$seen ): void {
			$seen[] = 'later_priority';
		};
		if ( null !== $register ) {
			$register();
		}
		add_action( 'wp_mail_succeeded', $self, 10 );
		add_action( 'wp_mail_succeeded', $last, PHP_INT_MAX );
		do_action( 'wp_mail_succeeded', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Fires the core hook under test.
		remove_all_actions( 'wp_mail_succeeded' );

		return $seen;
	}

	/**
	 * The quirk exists in core and the observer adds nothing beyond it.
	 */
	public function test_removing_the_running_priority_skips_later_callbacks(): void {
		$without       = self::run_action( null );
		$with_noop     = self::run_action(
			static function (): void {
				add_action( 'wp_mail_succeeded', '__return_null', PHP_INT_MIN );
			}
		);
		$with_observer = self::run_action(
			static function (): void {
				( new AttemptObserver( static function (): void {} ) )->register();
			}
		);

		$this->assertSame( array( 'removes_own_priority', 'later_priority' ), $without );
		$this->assertSame( array( 'removes_own_priority' ), $with_noop, 'Core WP_Hook behaviour changed: re-check non-interference.' );
		$this->assertSame( $with_noop, $with_observer, 'The observer must not interfere beyond what any callback does.' );
		Evidence::record(
			'non_interference.wp_hook_quirk',
			array(
				'without_extra_callback' => $without,
				'with_noop_callback'     => $with_noop,
				'with_observer'          => $with_observer,
			)
		);
	}
}
