<?php
/**
 * Request-local attempt/outcome correlation prototype (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Proofs\Correlation;

use Throwable;
use WP_Error;

/**
 * Correlates each observed wp_mail() call with its terminal event, or reports `unknown`.
 *
 * Mechanism (ADR-0003 candidate, revised in review rounds 1 and 2): every
 * pending attempt must pass the checkpoints of one wp_mail() invocation in
 * order, at the same call depth (number of wp_mail frames on the PHP stack):
 *
 *   observed  — `wp_mail` filter, PHP_INT_MAX (final arguments, fingerprint)
 *   entered   — `pre_wp_mail`, PHP_INT_MIN (entry checkpoint)
 *   armed     — `pre_wp_mail`, PHP_INT_MAX (fingerprint re-checked; a
 *               short-circuit value resolves `externally_handled` here)
 *   initiated — `phpmailer_init`, PHP_INT_MIN
 *   resolved  — `wp_mail_succeeded` (from initiated) or `wp_mail_failed`
 *               (from armed or initiated), PHP_INT_MIN, fingerprint re-checked
 *
 * A checkpoint that finds the attempt at its depth in any other stage proves
 * that a different invocation is running (the earlier one ended without a
 * terminal event): the attempt becomes `unknown/no_terminal_event` and the
 * current invocation is attributed to nothing. Calls outside wp_mail() (depth 0)
 * are never attributed. Deeper pending attempts are abandoned at every
 * checkpoint, and everything pending at finish() is `unknown`.
 *
 * Known limitation, the split sequence (pinned as failed proofs in
 * CorrelationLimitsTest): continuity detects a later invocation only when it
 * repeats a checkpoint the aborted attempt already passed. If an observed
 * invocation aborts after checkpoints 1..k and a later identical invocation at
 * the same depth bypasses exactly checkpoints 1..k, its remaining checkpoints
 * complete the aborted attempt, which then receives the later outcome. This
 * holds for every split point. Positive statuses from this mechanism are
 * therefore not guaranteed; see ADR-0003 (blocked for production under D21).
 *
 * It never modifies arguments, return values or headers, never sends mail,
 * isolates sink failures per call, and stores only an allowlisted error code
 * with a fixed summary.
 */
final class AttemptObserver {

	/**
	 * Hooks used: name => [hook, method, priority, accepted args].
	 *
	 * @var array<string, array{0: string, 1: string, 2: int, 3: int}>
	 */
	public const HOOKS = array(
		'start'     => array( 'wp_mail', 'on_wp_mail', PHP_INT_MAX, 1 ),
		'pre_entry' => array( 'pre_wp_mail', 'on_pre_entry', PHP_INT_MIN, 2 ),
		'pre_exit'  => array( 'pre_wp_mail', 'on_pre_wp_mail', PHP_INT_MAX, 2 ),
		'init'      => array( 'phpmailer_init', 'on_phpmailer_init', PHP_INT_MIN, 1 ),
		'succeeded' => array( 'wp_mail_succeeded', 'on_succeeded', PHP_INT_MIN, 1 ),
		'failed'    => array( 'wp_mail_failed', 'on_failed', PHP_INT_MIN, 1 ),
	);

	private const OBSERVED  = 'observed';
	private const ENTERED   = 'entered';
	private const ARMED     = 'armed';
	private const INITIATED = 'initiated';

	/**
	 * Pending attempts, outermost first.
	 *
	 * @var list<array{uuid: string, fingerprint: string, depth: int, started: float, stage: string}>
	 */
	private array $stack = array();

	/**
	 * Creates an observer.
	 *
	 * @param callable      $on_outcome Receives each Outcome.
	 * @param callable|null $on_start   Receives (uuid, final wp_mail args) when an attempt is observed.
	 */
	public function __construct(
		private $on_outcome,
		private $on_start = null,
	) {}

	/**
	 * Hooks the observer into WordPress.
	 */
	public function register(): void {
		foreach ( self::HOOKS as [ $hook, $method, $priority, $args ] ) {
			add_filter( $hook, array( $this, $method ), $priority, $args );
		}
	}

	/**
	 * Removes the observer's hooks.
	 */
	public function unregister(): void {
		foreach ( self::HOOKS as [ $hook, $method, $priority ] ) {
			remove_filter( $hook, array( $this, $method ), $priority );
		}
	}

	/**
	 * Observes the final wp_mail arguments. Returns them unchanged.
	 *
	 * @param mixed $atts Filtered wp_mail() arguments.
	 * @return mixed
	 */
	public function on_wp_mail( mixed $atts ): mixed {
		try {
			if ( ! is_array( $atts ) ) {
				return $atts;
			}
			$depth   = self::current_depth();
			$uuid    = wp_generate_uuid4();
			$attempt = array(
				'uuid'        => $uuid,
				'fingerprint' => MailFingerprint::of( $atts ),
				'depth'       => $depth,
				'started'     => microtime( true ),
				'stage'       => self::OBSERVED,
			);

			if ( 0 === $depth ) {
				// Not inside wp_mail(): no terminal event can be proven to belong to it.
				$this->start( $uuid, $atts );
				$this->emit( $attempt, 'unknown', 'outside_wp_mail' );
				return $atts;
			}

			$this->abandon_from( $depth, 'no_terminal_event' );
			$this->stack[] = $attempt;
			$this->start( $uuid, $atts );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}

		return $atts;
	}

	/**
	 * Entry checkpoint of pre_wp_mail. Returns the value unchanged.
	 *
	 * @param mixed $pre  Short-circuit value from earlier filters.
	 * @param mixed $atts wp_mail() arguments.
	 * @return mixed
	 */
	public function on_pre_entry( mixed $pre, mixed $atts = null ): mixed {
		try {
			$this->advance( self::OBSERVED, self::ENTERED, is_array( $atts ) ? $atts : null );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}

		return $pre;
	}

	/**
	 * Exit checkpoint of pre_wp_mail: arms the attempt, or records a short-circuit.
	 * Returns the value unchanged.
	 *
	 * @param mixed $pre  Short-circuit value from earlier filters.
	 * @param mixed $atts wp_mail() arguments.
	 * @return mixed
	 */
	public function on_pre_wp_mail( mixed $pre, mixed $atts = null ): mixed {
		try {
			$attempt = $this->advance( self::ENTERED, self::ARMED, is_array( $atts ) ? $atts : null );
			if ( null !== $attempt && null !== $pre ) {
				array_pop( $this->stack );
				$reason = true === $pre ? 'short_circuit_true' : ( false === $pre ? 'short_circuit_false' : 'short_circuit_other' );
				$this->emit( $attempt, 'externally_handled', $reason );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}

		return $pre;
	}

	/**
	 * Checkpoint on phpmailer_init.
	 *
	 * @param mixed $phpmailer PHPMailer instance (unused; never modified).
	 */
	public function on_phpmailer_init( mixed $phpmailer = null ): void {
		unset( $phpmailer );
		try {
			$this->advance( self::ARMED, self::INITIATED, null );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}
	}

	/**
	 * Observes a transport-reported success.
	 *
	 * @param mixed $mail_data Data passed by core.
	 */
	public function on_succeeded( mixed $mail_data ): void {
		try {
			if ( is_array( $mail_data ) ) {
				$this->resolve( array( self::INITIATED ), $mail_data, 'sent', 'transport_reported_success' );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}
	}

	/**
	 * Observes a transport-reported failure.
	 *
	 * @param mixed $error WP_Error passed by core.
	 */
	public function on_failed( mixed $error ): void {
		try {
			if ( ! $error instanceof WP_Error ) {
				return;
			}
			$data = $error->get_error_data();
			if ( ! is_array( $data ) ) {
				return;
			}
			$code = isset( $data['phpmailer_exception_code'] ) && is_scalar( $data['phpmailer_exception_code'] )
				? 'phpmailer_' . (int) $data['phpmailer_exception_code']
				: 'wp_mail_failed';
			// Sender errors fail before phpmailer_init; send errors after it.
			$this->resolve( array( self::ARMED, self::INITIATED ), $data, 'failed', 'transport_reported_failure', self::allowlisted_code( $code ) );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}
	}

	/**
	 * Resolves everything still pending as unknown (call at shutdown).
	 */
	public function finish(): void {
		$this->abandon_from( 0, 'no_terminal_event' );
	}

	/**
	 * Number of attempts still pending.
	 */
	public function pending(): int {
		return count( $this->stack );
	}

	/**
	 * Fixed, provider-independent summary stored for an allowlisted error code.
	 * Provider and transport messages are never stored: they may echo
	 * credentials, addresses, paths or message content.
	 *
	 * @param string $code Error code from allowlisted_code().
	 */
	public static function summary( string $code ): string {
		if ( 1 === preg_match( '/^phpmailer_(\d{1,4})$/', $code, $match ) ) {
			return 'The mail transport reported a failure (PHPMailer code ' . $match[1] . ').';
		}

		return 'The mail transport reported a failure.';
	}

	/**
	 * Moves the attempt of the current invocation from $from to $to.
	 *
	 * Returns the advanced attempt, or null when there is no observed attempt at
	 * this depth (unobserved invocation) or continuity is broken (the attempt is
	 * then reported unknown and removed).
	 *
	 * @param string            $from Required current stage.
	 * @param string            $to   New stage.
	 * @param array<mixed>|null $atts Arguments to re-check the fingerprint against, if available.
	 * @return array{uuid: string, fingerprint: string, depth: int, started: float, stage: string}|null
	 */
	private function advance( string $from, string $to, ?array $atts ): ?array {
		$top = $this->current_attempt();
		if ( null === $top ) {
			return null;
		}
		if ( $top['stage'] !== $from ) {
			// This checkpoint belongs to a later invocation: the attempt never completed.
			$this->pop_unknown( 'no_terminal_event' );
			return null;
		}
		if ( null !== $atts && ! hash_equals( $top['fingerprint'], MailFingerprint::of( $atts ) ) ) {
			$this->pop_unknown( 'fingerprint_mismatch' );
			return null;
		}

		$top['stage']                             = $to;
		$this->stack[ count( $this->stack ) - 1 ] = $top;

		return $top;
	}

	/**
	 * Resolves the attempt of the current invocation if it is in an allowed stage.
	 *
	 * @param string[]     $stages     Stages from which this terminal event is valid.
	 * @param array<mixed> $mail       Mail data from the terminal event.
	 * @param string       $status     Status if the attempt matches.
	 * @param string       $reason     Reason if the attempt matches.
	 * @param string|null  $error_code Allowlisted error code.
	 */
	private function resolve( array $stages, array $mail, string $status, string $reason, ?string $error_code = null ): void {
		$top = $this->current_attempt();
		if ( null === $top ) {
			return;
		}

		array_pop( $this->stack );
		if ( ! in_array( $top['stage'], $stages, true ) ) {
			$this->emit( $top, 'unknown', 'no_terminal_event' );
			return;
		}
		if ( ! hash_equals( $top['fingerprint'], MailFingerprint::of( $mail ) ) ) {
			$this->emit( $top, 'unknown', 'fingerprint_mismatch' );
			return;
		}

		$this->emit( $top, $status, $reason, $error_code, null === $error_code ? null : self::summary( $error_code ) );
	}

	/**
	 * The pending attempt at the current call depth, after abandoning deeper ones.
	 *
	 * @return array{uuid: string, fingerprint: string, depth: int, started: float, stage: string}|null
	 */
	private function current_attempt(): ?array {
		$depth = self::current_depth();
		if ( 0 === $depth ) {
			return null;
		}
		$this->abandon_from( $depth + 1, 'no_terminal_event' );

		$top = end( $this->stack );

		return false !== $top && $top['depth'] === $depth ? $top : null;
	}

	/**
	 * Pops the top attempt as unknown.
	 *
	 * @param string $reason Reason.
	 */
	private function pop_unknown( string $reason ): void {
		$top = array_pop( $this->stack );
		if ( null !== $top ) {
			$this->emit( $top, 'unknown', $reason );
		}
	}

	/**
	 * Marks pending attempts at or deeper than $depth as unknown.
	 *
	 * @param int    $depth  Depth threshold.
	 * @param string $reason Reason.
	 */
	private function abandon_from( int $depth, string $reason ): void {
		while ( array() !== $this->stack ) {
			$top = end( $this->stack );
			if ( $top['depth'] < $depth ) {
				return;
			}
			$this->pop_unknown( $reason );
		}
	}

	/**
	 * Calls the start callback, isolating its failures.
	 *
	 * @param string       $uuid Attempt UUID.
	 * @param array<mixed> $atts Final arguments.
	 */
	private function start( string $uuid, array $atts ): void {
		if ( null === $this->on_start ) {
			return;
		}
		try {
			( $this->on_start )( $uuid, $atts );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failing writer must not stop observation.
		}
	}

	/**
	 * Sends an outcome to the sink, isolating its failures.
	 *
	 * @param array{uuid: string, fingerprint: string, depth: int, started: float, stage: string} $attempt Attempt.
	 * @param string                                                                              $status  Status.
	 * @param string                                                                              $reason  Reason.
	 * @param string|null                                                                         $code    Allowlisted error code.
	 * @param string|null                                                                         $message Fixed summary.
	 */
	private function emit( array $attempt, string $status, string $reason, ?string $code = null, ?string $message = null ): void {
		try {
			( $this->on_outcome )(
				new Outcome(
					$attempt['uuid'],
					$status,
					$reason,
					$attempt['depth'],
					$code,
					$message,
					(int) round( ( microtime( true ) - $attempt['started'] ) * 1000 )
				)
			);
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A failing sink must not stop observation or finalization.
		}
	}

	/**
	 * Restricts error codes to the known formats.
	 *
	 * @param string $code Candidate code.
	 */
	private static function allowlisted_code( string $code ): string {
		return 1 === preg_match( '/^phpmailer_\d{1,4}$/', $code ) ? $code : 'wp_mail_failed';
	}

	/**
	 * Number of wp_mail() frames on the current PHP call stack.
	 */
	private static function current_depth(): int {
		$depth = 0;
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Call depth, no arguments captured.
			if ( 'wp_mail' === $frame['function'] && ! isset( $frame['class'] ) ) {
				++$depth;
			}
		}

		return $depth;
	}
}
