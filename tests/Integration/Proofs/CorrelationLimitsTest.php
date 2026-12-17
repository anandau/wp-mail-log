<?php
/**
 * Failed proofs: split sequences hook-only correlation cannot distinguish.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use RuntimeException;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\AttemptObserver;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\Outcome;

/**
 * These tests PIN KNOWN MISATTRIBUTIONS (the split-sequence limitation).
 *
 * The observer requires checkpoints in order: start, pre_entry, pre_exit,
 * init, then the terminal action. Suppose an observed invocation A aborts
 * (an exception escapes wp_mail()) after passing checkpoints 1..k. A later
 * invocation B, with the same fingerprint at the same depth, that bypasses
 * exactly checkpoints 1..k supplies the remaining checkpoints: together, A's
 * prefix and B's suffix look like one continuous invocation, and A receives
 * B's outcome. Continuity checks detect B only when B repeats a checkpoint A
 * already passed. There is one such sequence for every split point k = 1..4,
 * and each is pinned below. ADR-0003 therefore makes no correctness guarantee
 * for positive statuses, and the mechanism stays blocked for production under
 * D21 (review rounds 1 and 2, F1).
 *
 * Each test proves that A really aborted (the synthetic exception occurred,
 * A is pending and nothing was reported) before B runs, and that the wrong
 * outcome is attached to A's own UUID (review round 2, F10). If a future
 * change makes a test fail because A becomes `unknown`, that split point is
 * closed: update ADR-0003 and the report.
 *
 * @coversNothing
 * @group proofs
 */
final class CorrelationLimitsTest extends ProofTestCase {

	private const ABORT_MESSAGE = 'Synthetic abort for split-sequence proof';

	/**
	 * Outcomes in emission order.
	 *
	 * @var list<Outcome>
	 */
	private array $outcomes = array();

	/**
	 * Attempt UUIDs in observation order.
	 *
	 * @var list<string>
	 */
	private array $started = array();

	/**
	 * Observer under test.
	 *
	 * @var AttemptObserver
	 */
	private AttemptObserver $observer;

	/**
	 * Creates the observer (registered inside each run, so ordering is explicit).
	 */
	public function set_up(): void {
		parent::set_up();
		$this->outcomes = array();
		$this->started  = array();
		$this->observer = new AttemptObserver(
			function ( Outcome $outcome ): void {
				$this->outcomes[] = $outcome;
			},
			function ( string $uuid ): void {
				$this->started[] = $uuid;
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
	 * Every split point: where A aborts, and which prefix B bypasses.
	 *
	 * @dataProvider split_points
	 *
	 * @param string   $hook          Hook carrying A's synthetic exception.
	 * @param int      $priority      Its priority.
	 * @param bool     $before_observer Register the throwing callback before the observer.
	 * @param string   $a_stage       Checkpoints A passed (documentation only).
	 * @param string[] $bypass      Observer checkpoints B bypasses (keys of AttemptObserver::HOOKS).
	 */
	public function test_known_misattribution_at_split_point( string $hook, int $priority, bool $before_observer, string $a_stage, array $bypass ): void {
		$throw = static function (): never {
			throw new RuntimeException( self::ABORT_MESSAGE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Constant synthetic message, never output.
		};

		if ( $before_observer ) {
			add_filter( $hook, $throw, $priority, 0 );
			$this->observer->register();
		} else {
			$this->observer->register();
			add_filter( $hook, $throw, $priority, 0 );
		}

		// A: an observed invocation that aborts.
		$aborted = false;
		try {
			wp_mail( 'a@example.test', 'S', 'Body' );
		} catch ( RuntimeException $e ) {
			$aborted = self::ABORT_MESSAGE === $e->getMessage();
		} finally {
			remove_filter( $hook, $throw, $priority );
		}
		$this->assertTrue( $aborted, "A did not abort with the synthetic exception after: {$a_stage}." );
		$this->assertCount( 1, $this->started, 'A was observed.' );
		$this->assertSame( 1, $this->observer->pending(), 'A is pending.' );
		$this->assertSame( array(), $this->outcomes, 'Nothing was reported for A yet.' );
		$a_uuid = $this->started[0];

		// B: an identical, successful invocation that bypasses A's prefix.
		$this->bypass( $bypass, static fn (): bool => wp_mail( 'a@example.test', 'S', 'Body' ) );
		$this->observer->finish();

		$this->assertCount( 1, $this->started, 'B was not observed at start.' );
		$this->assertCount( 1, $this->outcomes );
		$this->assertSame( $a_uuid, $this->outcomes[0]->attempt_uuid, 'The outcome is attached to A.' );
		$this->assertSame( 'sent', $this->outcomes[0]->status, 'KNOWN LIMITATION: aborted A receives B\'s success.' );

		Evidence::record(
			'correlation.failed_proofs.' . $this->dataName(),
			array(
				'a_passed'                    => $a_stage,
				'b_bypassed'                  => $bypass,
				'aborted_attempt_reported_as' => $this->outcomes[0]->status,
				'correct_outcome'             => 'unknown',
			)
		);
	}

	/**
	 * Split points k = 1..4.
	 *
	 * @return array<string, array{string, int, bool, string, string[]}>
	 */
	public static function split_points(): array {
		return array(
			'k1 abort before pre entry'      => array( 'pre_wp_mail', PHP_INT_MIN, true, 'start', array( 'start' ) ),
			'k2 abort inside pre_wp_mail'    => array( 'pre_wp_mail', 5, false, 'start, pre_entry', array( 'start', 'pre_entry' ) ),
			'k3 abort between pre and init'  => array( 'wp_mail_from', 10, false, 'start, pre_entry, pre_exit', array( 'start', 'pre_entry', 'pre_exit' ) ),
			'k4 abort inside phpmailer_init' => array( 'phpmailer_init', 10, false, 'start, pre_entry, pre_exit, init', array( 'start', 'pre_entry', 'pre_exit', 'init' ) ),
		);
	}

	/**
	 * Runs $callback with some observer hooks removed, then restores them.
	 *
	 * @param string[] $names    Keys of AttemptObserver::HOOKS.
	 * @param callable $callback Call to run; must return true.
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
