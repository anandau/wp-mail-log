<?php
/**
 * Parity: logging never changes the mail (logging off vs on).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Sends the same mail with no runtime booted, then with the runtime's capture
 * booted, and compares what reaches the transport (review F6: the off pass runs
 * before any runtime hook exists, so it holds for any runtime).
 *
 * @coversNothing
 * @group parity
 * @group parity-1b
 */
final class CaptureNonInterferenceParityTest extends ParityTestCase {

	/**
	 * Mail arguments and return value are identical with logging off and on; one row is stored.
	 */
	public function test_mail_is_unchanged_by_capture(): void {
		$send = static fn(): bool => wp_mail(
			array( 'one@example.test', 'two@example.test' ),
			'Hello <b>there</b>',
			'<p>Body</p><script>x()</script>',
			"Content-Type: text/html\r\nX-Synthetic: 1",
			array()
		);

		$this->assertTrue( $send() );
		$this->assertSame( array(), $this->rows() );

		$this->runtime->boot_capture();
		$this->assertTrue( $send() );

		$this->assertCount( 2, $this->sent );
		$this->assertSame( $this->sent[0], $this->sent[1] );
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * A failing transport still returns false to the caller with capture on.
	 */
	public function test_failure_result_is_unchanged_by_capture(): void {
		$this->transport_result = false;
		$this->runtime->boot_capture();

		$this->assertFalse( wp_mail( 'one@example.test', 'S', 'M' ) );
		$this->assertCount( 1, $this->rows() );
	}
}
