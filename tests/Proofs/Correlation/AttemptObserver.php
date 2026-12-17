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
 * Mechanism (ADR-0003 candidate, revised after review round 0):
 * - Start: the `wp_mail` filter at PHP_INT_MAX sees the final arguments and
 *   pushes a pending attempt with a UUID, the call depth (number of wp_mail
 *   frames on the PHP stack) and a fingerprint. Arguments are returned untouched.
 *   A filter run outside any wp_mail() call (depth 0) is never attributed:
 *   it is reported `unknown/outside_wp_mail` immediately.
 * - Arming: the `pre_wp_mail` filter (PHP_INT_MAX) runs once per wp_mail()
 *   invocation, after `wp_mail`. It arms the pending attempt at the same depth
 *   when the fingerprint matches, or resolves it as `externally_handled` when a
 *   short-circuit value is present. If that attempt is already armed, a new
 *   invocation has started without being observed, so the armed attempt never
 *   got its terminal event: it becomes `unknown/no_terminal_event` and the new
 *   invocation is not attributed to anything.
 * - Resolution: `wp_mail_succeeded` / `wp_mail_failed` (PHP_INT_MIN) resolve
 *   only an armed attempt at the same depth with the same fingerprint. Anything
 *   else is `unknown` or ignored; equal depth alone is never treated as proof.
 * - Pending attempts deeper than the current call, or still pending when a new
 *   call starts at their depth, or at finish(), are `unknown/no_terminal_event`.
 *
 * Residual blind spot: if both the `wp_mail` and `pre_wp_mail` hooks are
 * bypassed for one invocation, its terminal event is ignored (never attributed).
 *
 * It never modifies arguments, return values or headers, never sends mail,
 * isolates sink failures per call, and stores only an allowlisted error code
 * with a fixed summary.
 */
final class AttemptObserver {

	/**
	 * Pending attempts, outermost first.
	 *
	 * @var list<array{uuid: string, fingerprint: string, depth: int, started: float, armed: bool}>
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
		add_filter( 'wp_mail', array( $this, 'on_wp_mail' ), PHP_INT_MAX );
		add_filter( 'pre_wp_mail', array( $this, 'on_pre_wp_mail' ), PHP_INT_MAX, 2 );
		add_action( 'wp_mail_succeeded', array( $this, 'on_succeeded' ), PHP_INT_MIN );
		add_action( 'wp_mail_failed', array( $this, 'on_failed' ), PHP_INT_MIN );
	}

	/**
	 * Removes the observer's hooks.
	 */
	public function unregister(): void {
		remove_filter( 'wp_mail', array( $this, 'on_wp_mail' ), PHP_INT_MAX );
		remove_filter( 'pre_wp_mail', array( $this, 'on_pre_wp_mail' ), PHP_INT_MAX );
		remove_action( 'wp_mail_succeeded', array( $this, 'on_succeeded' ), PHP_INT_MIN );
		remove_action( 'wp_mail_failed', array( $this, 'on_failed' ), PHP_INT_MIN );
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
				'armed'       => false,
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
	 * Arms the pending attempt for this invocation, or records a short-circuit.
	 * Returns the value unchanged.
	 *
	 * @param mixed $pre  Short-circuit value from earlier filters.
	 * @param mixed $atts wp_mail() arguments.
	 * @return mixed
	 */
	public function on_pre_wp_mail( mixed $pre, mixed $atts ): mixed {
		try {
			$depth = self::current_depth();
			if ( 0 === $depth || ! is_array( $atts ) ) {
				return $pre;
			}
			$this->abandon_from( $depth + 1, 'no_terminal_event' );

			$top = end( $this->stack );
			if ( false === $top || $top['depth'] !== $depth ) {
				// This invocation was not observed at start: nothing to attribute.
				return $pre;
			}
			if ( $top['armed'] ) {
				// A second invocation at this depth: the armed one ended without a terminal event.
				$this->pop_unknown( 'no_terminal_event' );
				return $pre;
			}
			if ( ! hash_equals( $top['fingerprint'], MailFingerprint::of( $atts ) ) ) {
				$this->pop_unknown( 'fingerprint_mismatch' );
				return $pre;
			}

			if ( null !== $pre ) {
				array_pop( $this->stack );
				$reason = true === $pre ? 'short_circuit_true' : ( false === $pre ? 'short_circuit_false' : 'short_circuit_other' );
				$this->emit( $top, 'externally_handled', $reason );
				return $pre;
			}

			$this->stack[ count( $this->stack ) - 1 ]['armed'] = true;
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}

		return $pre;
	}

	/**
	 * Observes a transport-reported success.
	 *
	 * @param mixed $mail_data Data passed by core.
	 */
	public function on_succeeded( mixed $mail_data ): void {
		try {
			if ( is_array( $mail_data ) ) {
				$this->resolve( $mail_data, 'sent', 'transport_reported_success' );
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
			$this->resolve( $data, 'failed', 'transport_reported_failure', self::allowlisted_code( $code ) );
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
	 * Resolves the armed attempt of the current invocation, if it is provably this one.
	 *
	 * @param array<mixed> $mail       Mail data from the terminal event.
	 * @param string       $status     Status if the attempt matches.
	 * @param string       $reason     Reason if the attempt matches.
	 * @param string|null  $error_code Allowlisted error code.
	 */
	private function resolve( array $mail, string $status, string $reason, ?string $error_code = null ): void {
		$depth = self::current_depth();
		if ( 0 === $depth ) {
			return;
		}
		$this->abandon_from( $depth + 1, 'no_terminal_event' );

		$top = end( $this->stack );
		if ( false === $top || $top['depth'] !== $depth || ! $top['armed'] ) {
			// Not an observed, armed invocation at this depth: never attribute.
			return;
		}

		array_pop( $this->stack );
		if ( ! hash_equals( $top['fingerprint'], MailFingerprint::of( $mail ) ) ) {
			$this->emit( $top, 'unknown', 'fingerprint_mismatch' );
			return;
		}

		$this->emit( $top, $status, $reason, $error_code, null === $error_code ? null : self::summary( $error_code ) );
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
	 * @param array{uuid: string, fingerprint: string, depth: int, started: float, armed: bool} $attempt Attempt.
	 * @param string                                                                            $status  Status.
	 * @param string                                                                            $reason  Reason.
	 * @param string|null                                                                       $code    Allowlisted error code.
	 * @param string|null                                                                       $message Fixed summary.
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
