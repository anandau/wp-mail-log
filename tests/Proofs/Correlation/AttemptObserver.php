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
 * Mechanism (ADR-0003 candidate):
 * - `wp_mail` filter at PHP_INT_MAX: sees the final arguments, pushes a pending
 *   attempt with a UUID, the call depth (number of wp_mail frames on the PHP
 *   call stack) and a fingerprint. Arguments are returned untouched.
 * - Terminal events (`pre_wp_mail` short-circuit at PHP_INT_MAX,
 *   `wp_mail_succeeded`/`wp_mail_failed` at PHP_INT_MIN) resolve the pending
 *   attempt only when it is at the same call depth AND has the same fingerprint.
 *   Same depth proves it is the same invocation; a fingerprint mismatch means
 *   arguments changed after observation, so the result is `unknown`.
 * - A pending attempt at the same or deeper depth when a new call starts never
 *   got a terminal event (exception, custom bypass): it becomes `unknown`.
 * - Anything still pending at finish() (shutdown) becomes `unknown`.
 *
 * It never modifies arguments, return values or headers, never sends mail and
 * never throws into the mail path.
 */
final class AttemptObserver {

	/**
	 * Pending attempts, outermost first.
	 *
	 * @var list<array{uuid: string, fingerprint: string, depth: int, started: float}>
	 */
	private array $stack = array();

	/**
	 * Creates an observer.
	 *
	 * @param callable      $on_outcome Receives each Outcome.
	 * @param callable|null $on_start Receives (uuid, final wp_mail args) when an attempt is observed.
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
			$depth = self::current_depth();
			$this->abandon_from( $depth, 'no_terminal_event' );

			$uuid          = wp_generate_uuid4();
			$this->stack[] = array(
				'uuid'        => $uuid,
				'fingerprint' => MailFingerprint::of( $atts ),
				'depth'       => $depth,
				'started'     => microtime( true ),
			);
			if ( null !== $this->on_start ) {
				( $this->on_start )( $uuid, $atts );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observation must never break sending.
		}

		return $atts;
	}

	/**
	 * Observes a pre_wp_mail short-circuit. Returns the value unchanged.
	 *
	 * @param mixed $pre  Short-circuit value from earlier filters.
	 * @param mixed $atts wp_mail() arguments.
	 * @return mixed
	 */
	public function on_pre_wp_mail( mixed $pre, mixed $atts ): mixed {
		try {
			if ( null !== $pre && is_array( $atts ) ) {
				$reason = true === $pre ? 'short_circuit_true' : ( false === $pre ? 'short_circuit_false' : 'short_circuit_other' );
				$this->resolve( $atts, 'externally_handled', $reason );
			}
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
				$this->abandon_from( self::current_depth(), 'unmatched_failure' );
				return;
			}
			$code = isset( $data['phpmailer_exception_code'] ) && is_scalar( $data['phpmailer_exception_code'] )
				? 'phpmailer_' . (int) $data['phpmailer_exception_code']
				: 'wp_mail_failed';
			$this->resolve( $data, 'failed', 'transport_reported_failure', $code, self::redact( $error->get_error_message() ) );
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
	 * Resolves the pending attempt for the current call, or marks it unknown.
	 *
	 * @param array<mixed> $mail          Mail data from the terminal event.
	 * @param string       $status        Status if the attempt matches.
	 * @param string       $reason        Reason if the attempt matches.
	 * @param string|null  $error_code    Error code.
	 * @param string|null  $error_message Redacted error message.
	 */
	private function resolve( array $mail, string $status, string $reason, ?string $error_code = null, ?string $error_message = null ): void {
		$depth = self::current_depth();
		$top   = end( $this->stack );

		if ( false === $top || $top['depth'] !== $depth ) {
			// A terminal event for a call this observer never saw start: nothing to attach it to.
			return;
		}

		array_pop( $this->stack );
		if ( ! hash_equals( $top['fingerprint'], MailFingerprint::of( $mail ) ) ) {
			$this->emit( $top, 'unknown', 'fingerprint_mismatch' );
			return;
		}

		$this->emit( $top, $status, $reason, $error_code, $error_message );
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
			array_pop( $this->stack );
			$this->emit( $top, 'unknown', $reason );
		}
	}

	/**
	 * Sends an outcome to the sink.
	 *
	 * @param array{uuid: string, fingerprint: string, depth: int, started: float} $attempt Attempt.
	 * @param string                                                               $status  Status.
	 * @param string                                                               $reason  Reason.
	 * @param string|null                                                          $code    Error code.
	 * @param string|null                                                          $message Error message.
	 */
	private function emit( array $attempt, string $status, string $reason, ?string $code = null, ?string $message = null ): void {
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

	/**
	 * Removes email addresses and filesystem paths from an error message and bounds its length.
	 *
	 * @param string $message Raw transport message.
	 */
	public static function redact( string $message ): string {
		$message = (string) preg_replace( '/[^\s<>"\'()]+@[^\s<>"\'()]+/', '[email]', $message );
		$message = (string) preg_replace( '#(?:[A-Za-z]:)?(?:[\\\\/][^\s\\\\/:]+){2,}#', '[path]', $message );

		return mb_substr( $message, 0, 255 );
	}
}
