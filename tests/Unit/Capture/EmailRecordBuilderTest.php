<?php
/**
 * Raw email records (D34).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Capture;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Application\Capture\EmailRecordBuilder;

/**
 * Raw records, split as wp_mail() splits its arguments.
 *
 * @covers \WPVibes\WPMailLog\Application\Capture\EmailRecordBuilder
 */
final class EmailRecordBuilderTest extends TestCase {

	/**
	 * String arguments are split the way wp_mail() splits them; nothing is shortened.
	 */
	public function test_string_arguments_are_split_like_core(): void {
		$subject = str_repeat( 'Long subject ', 100 );
		$record  = ( new EmailRecordBuilder() )->build(
			array(
				'to'          => 'a@example.test, Name <b@example.test>',
				'subject'     => $subject,
				'message'     => "<p>Body</p>\r\nline",
				'headers'     => "Content-Type: text/html\r\nCc: c@example.test",
				'attachments' => "/tmp/generated/invoice.pdf\n/srv/uploads/a.png",
			)
		);

		$this->assertNotNull( $record );
		$this->assertSame( array( 'a@example.test', ' Name <b@example.test>' ), $this->decode( $record['recipients'] ) );
		$this->assertSame( $subject, $record['subject'] );
		$this->assertSame( "<p>Body</p>\r\nline", $record['message'] );
		$this->assertSame( array( 'Content-Type: text/html', 'Cc: c@example.test' ), $this->decode( $record['headers'] ) );
		$this->assertSame(
			array(
				array(
					'path' => '/tmp/generated/invoice.pdf',
					'name' => null,
				),
				array(
					'path' => '/srv/uploads/a.png',
					'name' => null,
				),
			),
			$this->decode( $record['attachments'] )
		);
		$this->assertSame( array(), $this->decode( $record['embeds'] ) );
	}

	/**
	 * Arrays keep their values; string keys are attachment names and embed CIDs.
	 */
	public function test_array_arguments_keep_names_and_cids(): void {
		$to = array();
		for ( $i = 1; $i <= 50; $i++ ) {
			$to[] = "user{$i}@example.test";
		}
		$record = ( new EmailRecordBuilder() )->build(
			array(
				'to'          => $to,
				'subject'     => 'Ünïcödé ✓',
				'message'     => 'Body',
				'headers'     => array( 'X-One: 1' ),
				'attachments' => array(
					'Invoice.pdf' => '/srv/uploads/2026/12/x.pdf',
					'/srv/uploads/plain.txt',
				),
				'embeds'      => array( 'logo' => '/srv/uploads/logo.png' ),
			)
		);

		$this->assertNotNull( $record );
		$this->assertSame( $to, $this->decode( $record['recipients'] ) );
		$this->assertSame( 'Ünïcödé ✓', $record['subject'] );
		$this->assertSame(
			array(
				array(
					'path' => '/srv/uploads/2026/12/x.pdf',
					'name' => 'Invoice.pdf',
				),
				array(
					'path' => '/srv/uploads/plain.txt',
					'name' => null,
				),
			),
			$this->decode( $record['attachments'] )
		);
		$this->assertSame(
			array(
				array(
					'cid'  => 'logo',
					'path' => '/srv/uploads/logo.png',
				),
			),
			$this->decode( $record['embeds'] )
		);
		$this->assertStringContainsString( 'Ünïcödé', $record['recipients'] . $record['subject'] );
	}

	/**
	 * Empty headers are no headers, as in wp_mail().
	 */
	public function test_empty_headers_are_none(): void {
		$record = ( new EmailRecordBuilder() )->build(
			array(
				'to'      => 'a@example.test',
				'subject' => '',
				'message' => '',
				'headers' => '',
			)
		);

		$this->assertNotNull( $record );
		$this->assertSame( '[]', $record['headers'] );
	}

	/**
	 * Invalid UTF-8 anywhere is reported, never stored altered.
	 *
	 * @dataProvider invalid_utf8
	 *
	 * @param array<string, mixed> $atts Arguments.
	 */
	public function test_invalid_utf8_is_refused( array $atts ): void {
		$this->assertNull( ( new EmailRecordBuilder() )->build( $atts + array( 'to' => 'a@example.test' ) ) );
	}

	/**
	 * Invalid UTF-8 cases.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function invalid_utf8(): array {
		return array(
			'subject'   => array( array( 'subject' => "Bad \xC3\x28" ) ),
			'message'   => array( array( 'message' => "Bad \xFF" ) ),
			'recipient' => array( array( 'to' => array( "bad\xFF@example.test" ) ) ),
		);
	}

	/**
	 * Decodes a stored JSON column.
	 *
	 * @param string $json Column value.
	 * @return mixed
	 */
	private function decode( string $json ): mixed {
		return json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
	}
}
