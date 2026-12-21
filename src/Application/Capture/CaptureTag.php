<?php
/**
 * Marks the next captured email with a non-default origin (Phase 2, D57).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

/**
 * One-shot tag for the next email capture logs.
 *
 * A caller that sends an email itself (the test email) arms the tag with the
 * recipient just before wp_mail() and reads the logged ID right after.
 * Capture takes the tag only for an email addressed to that recipient, so an
 * email another plugin sends to someone else from inside that call is logged
 * as an ordinary capture. The caller always disarms it.
 *
 * A filter that rewrites the recipient before capture (for example a staging
 * redirect) leaves the email untagged: it is still logged, as `captured`.
 */
final class CaptureTag {

	/**
	 * Origin stored for a test email.
	 */
	public const TEST = 'test';

	/**
	 * Origin waiting for the next capture.
	 *
	 * @var string|null
	 */
	private ?string $origin = null;

	/**
	 * Recipient the tagged email is addressed to, lowercase.
	 *
	 * @var string
	 */
	private string $to = '';

	/**
	 * ID logged for the tagged email, once captured.
	 *
	 * @var int|null
	 */
	private ?int $logged_id = null;

	/**
	 * Tags the next captured email.
	 *
	 * @param string $origin Origin to store; only self::TEST is accepted.
	 * @param string $to     The one recipient the email is sent to.
	 */
	public function arm( string $origin, string $to ): void {
		$this->origin    = self::TEST === $origin && '' !== trim( $to ) ? $origin : null;
		$this->to        = strtolower( trim( $to ) );
		$this->logged_id = null;
	}

	/**
	 * Takes the waiting origin when the email goes to the armed recipient only.
	 *
	 * @param mixed $to The `to` argument as capture sees it.
	 * @return string|null The origin, or null when nothing is waiting or the email is another one.
	 */
	public function take( mixed $to ): ?string {
		if ( null === $this->origin ) {
			return null;
		}
		$list = is_array( $to ) ? array_values( $to ) : ( is_string( $to ) ? explode( ',', $to ) : array() );
		if ( 1 !== count( $list ) || ! is_string( $list[0] ) || strtolower( trim( $list[0] ) ) !== $this->to ) {
			return null;
		}
		$origin       = $this->origin;
		$this->origin = null;

		return $origin;
	}

	/**
	 * Records the ID the tagged email was logged under.
	 *
	 * @param int $id New email_id.
	 */
	public function logged( int $id ): void {
		$this->logged_id = $id;
	}

	/**
	 * Clears the tag and returns the logged ID, if any.
	 *
	 * @return int|null The tagged email's ID, or null when it was not logged.
	 */
	public function disarm(): ?int {
		$id              = $this->logged_id;
		$this->origin    = null;
		$this->to        = '';
		$this->logged_id = null;

		return $id;
	}
}
