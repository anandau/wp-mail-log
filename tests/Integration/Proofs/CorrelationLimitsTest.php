<?php
/**
 * Failed proofs: sequences hook-only correlation cannot distinguish.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use RuntimeException;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\AttemptObserver;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\Outcome;

/**
 * These tests PIN KNOWN MISATTRIBUTIONS. They assert that the observer gives
 * an aborted attempt the outcome of a later, different wp_mail() invocation.
 * The scenarios need an exception to escape an observed call, and the later
 * call must bypass every observer checkpoint before its terminal event (or the
 * exception must come from a callback ordered before the observer's earliest
 * hook). Hook-only observation has no way to tell the two invocations apart,
 * so ADR-0003 withdraws the guarantee for positive statuses and the mechanism
 * stays blocked for production under D21 (review round 1, F1).
 *
 * If a future change makes either test fail because the outcome became
 * `unknown`, the limitation has been closed: update ADR-0003 and the report.
 *
 * @coversNothing
 * @group proofs
 */
final class CorrelationLimitsTest extends ProofTestCase {

	/**
	 * Outcomes in emission order.
	 *
	 * @var list<Outcome>
	 */
	private array $outcomes = array();

	/**
	 * Observer under test.
	 *
	 * @var AttemptObserver
	 */
	private AttemptObserver $observer;

	/**
	 * Creates the observer (registered by each test, so ordering is explicit).
	 */
	public function set_up(): void {
		parent::set_up();
		$this->outcomes = array();
		$this->observer = new AttemptObserver(
			function ( Outcome $outcome ): void {
				$this->outcomes[] = $outcome;
			}
		);
	}

	/**
	 * Removes the observer's hooks.
	 */
	public function tear_down(): void {
		$this->observer->unregister();
		parent::tear_down();
	}

	/**
	 * Failed proof 1: a pre_wp_mail callback ordered before the observer's
	 * earliest checkpoint throws; the next identical call bypasses the start hook.
	 */
	public function test_known_misattribution_throw_before_earliest_checkpoint(): void {
		$throw_once = static function ( mixed $pre ): mixed {
			static $thrown = false;
			if ( ! $thrown ) {
				$thrown = true;
				throw new RuntimeException( 'Earliest pre_wp_mail callback failure' );
			}
			return $pre;
		};
		// Registered before the observer at the same priority, so it runs first.
		add_filter( 'pre_wp_mail', $throw_once, PHP_INT_MIN );
		$this->observer->register();

		try {
			try {
				wp_mail( 'a@example.test', 'S', 'Body' );
			} catch ( RuntimeException $e ) {
				unset( $e );
			}
			$this->bypass( array( 'start' ), static fn (): bool => wp_mail( 'a@example.test', 'S', 'Body' ) );
			$this->observer->finish();
		} finally {
			remove_filter( 'pre_wp_mail', $throw_once, PHP_INT_MIN );
		}

		$this->assert_known_misattribution( 'throw_before_earliest_checkpoint' );
	}

	/**
	 * Failed proof 2: an observed call aborts after phpmailer_init; the next
	 * identical call bypasses every checkpoint and only its terminal action fires.
	 */
	public function test_known_misattribution_all_checkpoints_bypassed(): void {
		$boom = static function (): void {
			throw new RuntimeException( 'Third-party hook failure' );
		};
		$this->observer->register();
		add_action( 'phpmailer_init', $boom );
		try {
			try {
				wp_mail( 'a@example.test', 'S', 'Body' );
			} catch ( RuntimeException $e ) {
				unset( $e );
			}
		} finally {
			remove_action( 'phpmailer_init', $boom );
		}

		$this->bypass( array( 'start', 'pre_entry', 'pre_exit', 'init' ), static fn (): bool => wp_mail( 'a@example.test', 'S', 'Body' ) );
		$this->observer->finish();

		$this->assert_known_misattribution( 'all_checkpoints_bypassed' );
	}

	/**
	 * Asserts and records that the aborted first attempt received the second
	 * invocation's `sent`.
	 *
	 * @param string $name Evidence name.
	 */
	private function assert_known_misattribution( string $name ): void {
		$this->assertCount( 1, $this->outcomes, 'Only the first (aborted) call was observed.' );
		$this->assertSame( 'sent', $this->outcomes[0]->status, 'KNOWN LIMITATION: the aborted attempt receives the later call\'s outcome.' );
		Evidence::record(
			'correlation.failed_proofs.' . $name,
			array(
				'aborted_attempt_reported_as' => $this->outcomes[0]->status,
				'correct_outcome'             => 'unknown',
			)
		);
	}

	/**
	 * Runs $callback with some observer hooks removed, then restores them.
	 *
	 * @param string[] $names    Keys of AttemptObserver::HOOKS.
	 * @param callable $callback Call to run.
	 */
	private function bypass( array $names, callable $callback ): void {
		foreach ( $names as $name ) {
			[ $hook, $method, $priority ] = AttemptObserver::HOOKS[ $name ];
			remove_filter( $hook, array( $this->observer, $method ), $priority );
		}
		try {
			$this->assertTrue( $callback() );
		} finally {
			foreach ( $names as $name ) {
				[ $hook, $method, $priority, $args ] = AttemptObserver::HOOKS[ $name ];
				add_filter( $hook, array( $this->observer, $method ), $priority, $args );
			}
		}
	}
}
