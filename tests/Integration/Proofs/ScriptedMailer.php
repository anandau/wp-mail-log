<?php
/**
 * Fake transport for correlation proofs.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use MockPHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * The WordPress test suite's MockPHPMailer, plus scripted transport failures.
 *
 * Never opens a connection: postSend() either records the message (like
 * MockPHPMailer) or throws a synthetic PHPMailer exception that contains an
 * address and a path, so redaction can be verified.
 */
final class ScriptedMailer extends MockPHPMailer {

	/**
	 * Outcomes for the next sends: true = success, false = transport failure.
	 *
	 * @var list<bool>
	 */
	public array $script = array();

	/**
	 * Message of the next scripted failure (synthetic; may contain test markers).
	 *
	 * @var string
	 */
	public string $failure_message = 'SMTP Error: could not deliver to recipient@example.test using /var/secret/smtp.conf';

	/**
	 * Records the message or throws a scripted failure.
	 *
	 * @throws PHPMailerException Scripted failure.
	 */
	public function postSend() {
		$succeed = array() === $this->script ? true : array_shift( $this->script );
		if ( ! $succeed ) {
			throw new PHPMailerException( $this->failure_message, 42 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic transport error, never output.
		}

		return parent::postSend();
	}
}
