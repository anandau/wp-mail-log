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
 * While armed, the tag counts how deep wp_mail() calls are nested: its
 * enter() filter runs first on `wp_mail` and its leave() filter runs after
 * capture. An email that capture logs at depth 1 and that is addressed to
 * the armed recipient alone is a candidate. An email another plugin sends
 * from inside the call is at depth 2 or more, so it never is, even to the
 * same recipient.
 *
 * The result fails closed: disarm() returns an ID only when exactly one email
 * was a candidate. Two candidates (such as an email sent from a filter that
 * runs before enter(), or after the call from a `wp_mail_succeeded`
 * listener), none (capture unavailable, or a filter rewrote the recipient),
 * or a call that threw inside the filters leave the test unmarked: it is
 * still logged, as `captured`.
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
	 * Nesting depth of wp_mail() calls since arm().
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Candidate email IDs.
	 *
	 * @var list<int>
	 */
	private array $candidates = array();

	/**
	 * Starts watching; the caller calls wp_mail() next, then disarm().
	 *
	 * @param string $to The one recipient the email is sent to.
	 */
	public function arm( string $to ): void {
		$this->armed      = '' !== trim( $to );
		$this->to         = strtolower( trim( $to ) );
		$this->depth      = 0;
		$this->candidates = array();
		if ( $this->armed ) {
			add_filter( 'wp_mail', array( $this, 'enter' ), PHP_INT_MIN );
			// Added after capture's own filter at the same priority, so it runs after capture.
			add_filter( 'wp_mail', array( $this, 'leave' ), PHP_INT_MAX );
		}
	}

	/**
	 * `wp_mail` filter, first: one level deeper. Returns the arguments unchanged.
	 *
	 * @param mixed $atts wp_mail() arguments.
	 */
	public function enter( mixed $atts ): mixed {
		++$this->depth;

		return $atts;
	}

	/**
	 * `wp_mail` filter, after capture: one level up. Returns the arguments unchanged.
	 *
	 * @param mixed $atts wp_mail() arguments.
	 */
	public function leave( mixed $atts ): mixed {
		$this->depth = max( 0, $this->depth - 1 );

		return $atts;
	}

	/**
	 * Called by capture after it logged an email.
	 *
	 * @param int   $id Email ID.
	 * @param mixed $to The `to` argument as capture saw it.
	 */
	public function logged( int $id, mixed $to ): void {
		if ( ! $this->armed || 1 !== $this->depth ) {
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
		remove_filter( 'wp_mail', array( $this, 'enter' ), PHP_INT_MIN );
		remove_filter( 'wp_mail', array( $this, 'leave' ), PHP_INT_MAX );
		$id               = 1 === count( $this->candidates ) ? $this->candidates[0] : null;
		$this->armed      = false;
		$this->to         = '';
		$this->depth      = 0;
		$this->candidates = array();

		return $id;
	}
}
