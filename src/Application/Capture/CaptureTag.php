<?php
/**
 * Finds the email a caller's own wp_mail() call logged (Phase 2: the test email, D57; resend history, D56).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

/**
 * Tells which logged email came from one wp_mail() call the caller makes
 * itself (the test email), without changing what is sent.
 *
 * Ownership comes from the stack of running hooks (`$wp_current_filter`).
 * arm() records it; the caller then calls wp_mail() directly. Capture of
 * that call runs inside its `wp_mail` filter, so the stack is then exactly
 * the recorded one plus `wp_mail`. An email sent by anything inside the call,
 * from a `wp_mail` filter, `pre_wp_mail`, `phpmailer_init` or a send result
 * hook, is captured with a longer stack, so it is never taken for the test,
 * whatever its recipient or content.
 *
 * The test's own capture is always the first one with that stack: anything
 * earlier is nested inside its `wp_mail` filters, so deeper. Code that runs
 * outside any hook later in the call, such as a PHPMailer `action_function`
 * during the transport, can capture with the same stack, so only the first
 * capture with it is considered (claim()), whether or not it is then logged,
 * and the call's own `pre_wp_mail` closes the window before the transport.
 *
 * The claimed email must also be addressed to exactly the armed recipients.
 * The result fails closed: disarm() returns an ID only when the claimed
 * capture qualified and was logged. A failed capture, or a filter that
 * rewrote the recipient (such as a staging redirect), leaves the test
 * unmarked; it is still logged, as `captured`, when capture worked.
 */
final class CaptureTag {

	/**
	 * Whether a call is being watched.
	 *
	 * @var bool
	 */
	private bool $armed = false;

	/**
	 * Recipients the call is addressed to, trimmed, lowercase and sorted.
	 *
	 * @var list<string>
	 */
	private array $to = array();

	/**
	 * Hook stack the test's own capture runs under.
	 *
	 * @var list<string>
	 */
	private array $stack = array();

	/**
	 * Whether the test's own capture has been seen, or the window closed.
	 *
	 * @var bool
	 */
	private bool $claimed = false;

	/**
	 * Whether the claimed capture is the test's: right stack and recipient.
	 *
	 * @var bool
	 */
	private bool $owned = false;

	/**
	 * The test's email ID, once logged.
	 *
	 * @var int|null
	 */
	private ?int $logged_id = null;

	/**
	 * Starts watching. The caller calls wp_mail() next, from the same place,
	 * then disarm().
	 *
	 * @param string|string[] $to The recipient, or the exact recipient list (a resend, 2F), the email is sent to.
	 */
	public function arm( string|array $to ): void {
		$this->to        = self::normalized( $to );
		$this->armed     = array() !== $this->to && ! in_array( '', $this->to, true );
		$this->stack     = array_merge( self::current_stack(), array( 'wp_mail' ) );
		$this->claimed   = false;
		$this->owned     = false;
		$this->logged_id = null;
		if ( $this->armed ) {
			add_filter( 'pre_wp_mail', array( $this, 'close' ), PHP_INT_MIN );
		}
	}

	/**
	 * Called by capture at the start of every capture, before anything can
	 * fail: whether this capture is the test's own.
	 *
	 * @param mixed $to The `to` argument as capture sees it.
	 */
	public function claim( mixed $to ): bool {
		if ( ! $this->armed || $this->claimed || self::current_stack() !== $this->stack ) {
			return false;
		}
		$this->claimed = true;
		$this->owned   = ( is_array( $to ) || is_string( $to ) ) && self::normalized( $to ) === $this->to;

		return $this->owned;
	}

	/**
	 * Called by capture after it logged the email claim() accepted.
	 *
	 * @param int $id Email ID.
	 */
	public function logged( int $id ): void {
		if ( $this->owned && null === $this->logged_id ) {
			$this->logged_id = $id;
		}
	}

	/**
	 * `pre_wp_mail` filter, first: the test's own call has passed capture,
	 * so no later capture can be its. Returns the value unchanged.
	 *
	 * @param mixed $short_circuit Short-circuit value.
	 */
	public function close( mixed $short_circuit ): mixed {
		if ( $this->armed && self::current_stack() === array_merge( array_slice( $this->stack, 0, -1 ), array( 'pre_wp_mail' ) ) ) {
			$this->claimed = true;
		}

		return $short_circuit;
	}

	/**
	 * Stops watching.
	 *
	 * @return int|null The test's email ID, or null when it was not identified and logged.
	 */
	public function disarm(): ?int {
		remove_filter( 'pre_wp_mail', array( $this, 'close' ), PHP_INT_MIN );
		$id              = $this->owned ? $this->logged_id : null;
		$this->armed     = false;
		$this->to        = array();
		$this->stack     = array();
		$this->claimed   = false;
		$this->owned     = false;
		$this->logged_id = null;

		return $id;
	}

	/**
	 * Recipients compared as a set: each trimmed and lowercase, sorted.
	 *
	 * @param mixed $to A recipient string (comma-separated) or list.
	 * @return list<string>
	 */
	private static function normalized( mixed $to ): array {
		$list = is_array( $to ) ? array_values( $to ) : ( is_string( $to ) ? explode( ',', $to ) : array() );
		$out  = array();
		foreach ( $list as $item ) {
			$out[] = is_string( $item ) ? strtolower( trim( $item ) ) : '';
		}
		sort( $out );

		return $out;
	}

	/**
	 * The hooks running now, outermost first.
	 *
	 * @return list<string>
	 */
	private static function current_stack(): array {
		global $wp_current_filter;

		$stack = array();
		foreach ( is_array( $wp_current_filter ) ? $wp_current_filter : array() as $hook ) {
			$stack[] = is_scalar( $hook ) ? (string) $hook : '';
		}

		return $stack;
	}
}
