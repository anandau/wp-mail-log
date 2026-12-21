<?php
/**
 * Finds the email a caller's own wp_mail() call logged (Phase 2, D57).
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
 * A candidate must also be addressed to the armed recipient alone. The
 * result fails closed: disarm() returns an ID only when exactly one email
 * qualified. None (capture failed, or a filter rewrote the recipient, such
 * as a staging redirect) leaves the test unmarked; it is still logged, as
 * `captured`, when capture worked.
 */
final class CaptureTag {

	/**
	 * Whether a call is being watched.
	 *
	 * @var bool
	 */
	private bool $armed = false;

	/**
	 * Recipient the test is addressed to, lowercase.
	 *
	 * @var string
	 */
	private string $to = '';

	/**
	 * Hook stack the test's own capture runs under.
	 *
	 * @var list<string>
	 */
	private array $stack = array();

	/**
	 * Candidate email IDs.
	 *
	 * @var list<int>
	 */
	private array $candidates = array();

	/**
	 * Starts watching. The caller calls wp_mail() next, from the same place,
	 * then disarm().
	 *
	 * @param string $to The one recipient the email is sent to.
	 */
	public function arm( string $to ): void {
		$this->armed      = '' !== trim( $to );
		$this->to         = strtolower( trim( $to ) );
		$this->stack      = array_merge( self::current_stack(), array( 'wp_mail' ) );
		$this->candidates = array();
	}

	/**
	 * Called by capture after it logged an email.
	 *
	 * @param int   $id Email ID.
	 * @param mixed $to The `to` argument as capture saw it.
	 */
	public function logged( int $id, mixed $to ): void {
		if ( ! $this->armed || self::current_stack() !== $this->stack ) {
			return;
		}
		$list = is_array( $to ) ? array_values( $to ) : ( is_string( $to ) ? explode( ',', $to ) : array() );
		if ( 1 === count( $list ) && is_string( $list[0] ) && strtolower( trim( $list[0] ) ) === $this->to ) {
			$this->candidates[] = $id;
		}
	}

	/**
	 * Stops watching.
	 *
	 * @return int|null The test's email ID, or null unless exactly one email qualified.
	 */
	public function disarm(): ?int {
		$id               = 1 === count( $this->candidates ) ? $this->candidates[0] : null;
		$this->armed      = false;
		$this->to         = '';
		$this->stack      = array();
		$this->candidates = array();

		return $id;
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
