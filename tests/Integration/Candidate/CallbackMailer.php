<?php
/**
 * Mock transport that runs PHPMailer's send callback (`action_function`).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use MockPHPMailer;

/**
 * The WordPress test suite's MockPHPMailer, plus PHPMailer's own send
 * callback: after recording a message it calls doCallback(), as a real
 * transport does, outside any WordPress hook. Never opens a connection.
 */
final class CallbackMailer extends MockPHPMailer {

	/**
	 * Records the message, then runs `action_function`.
	 */
	public function postSend() {
		$result = parent::postSend();
		$this->doCallback( true, $this->getToAddresses(), array(), array(), $this->Subject, $this->Body, $this->From, array() ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own properties.

		return $result;
	}
}
