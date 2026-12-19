<?php
/**
 * Decoding of email rows and their v1 forms (D34, D37).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Logs;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Application\Logs\StoredEmail;

/**
 * JSON columns, intactness and the v1 field forms.
 *
 * @covers \WPVibes\WPMailLog\Application\Logs\StoredEmail
 */
final class StoredEmailTest extends TestCase {

	/**
	 * A row as capture writes it.
	 *
	 * @param array<string, string> $overrides Column overrides.
	 * @return array<string, string>
	 */
	private static function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'email_id'    => '7',
				'created_gmt' => '2026-12-19 10:00:00',
				'recipients'  => '["a@example.test"," b@example.test ","Jane <j@example.test>"]',
				'subject'     => 'S',
				'message'     => 'M',
				'headers'     => '["Content-Type: text/html","X-A: 1"]',
				'attachments' => '[{"path":"/u/a.pdf","name":null},{"path":"/u/b.pdf","name":"B.pdf"},{"ref":"/2026/01/c.pdf"}]',
				'embeds'      => '[]',
			),
			$overrides
		);
	}

	/**
	 * Fields decode; v1 joins recipients with ", " (trimmed) and headers with CRLF.
	 */
	public function test_decodes_and_formats(): void {
		$email = StoredEmail::from_row( self::row() );

		$this->assertTrue( $email->intact );
		$this->assertSame( 7, $email->email_id );
		$this->assertSame( 'a@example.test, b@example.test, Jane <j@example.test>', $email->to_email() );
		$this->assertSame( "Content-Type: text/html\r\nX-A: 1", $email->header_text() );
		$this->assertSame(
			array(
				array(
					'path' => '/u/a.pdf',
					'ref'  => null,
					'name' => null,
				),
				array(
					'path' => '/u/b.pdf',
					'ref'  => null,
					'name' => 'B.pdf',
				),
				array(
					'path' => null,
					'ref'  => '/2026/01/c.pdf',
					'name' => null,
				),
			),
			$email->attachments
		);
		$this->assertSame( 0, $email->embeds );
	}

	/**
	 * Empty headers are an empty string; embeds are counted.
	 */
	public function test_empty_headers_and_embeds(): void {
		$email = StoredEmail::from_row(
			self::row(
				array(
					'headers' => '[]',
					'embeds'  => '[{"cid":"logo","path":"/u/l.png"}]',
				)
			)
		);

		$this->assertSame( '', $email->header_text() );
		$this->assertSame( 1, $email->embeds );
		$this->assertTrue( $email->intact );
	}

	/**
	 * Columns that are not the documented JSON lists mark the email not intact.
	 *
	 * @return array<string, array{0: array<string, string>}>
	 */
	public static function damaged(): array {
		return array(
			'recipients not JSON'   => array( array( 'recipients' => 'a@example.test' ) ),
			'recipients object'     => array( array( 'recipients' => '{"a":"b"}' ) ),
			'recipient not string'  => array( array( 'recipients' => '[1]' ) ),
			'headers not list'      => array( array( 'headers' => '"X: 1"' ) ),
			'attachment no path'    => array( array( 'attachments' => '[{"name":"x"}]' ) ),
			'attachment path int'   => array( array( 'attachments' => '[{"path":5}]' ) ),
			'attachment name int'   => array( array( 'attachments' => '[{"path":"/u/a","name":3}]' ) ),
			'attachment not object' => array( array( 'attachments' => '["/u/a"]' ) ),
			'embeds null'           => array( array( 'embeds' => 'null' ) ),
			'attachment list item'  => array( array( 'attachments' => '[["/u/a"]]' ) ),
		);
	}

	/**
	 * JSON objects in a list column, including empty and numeric-key objects,
	 * are not lists (round-0 F2).
	 *
	 * @return array<string, array{0: array<string, string>}>
	 */
	public static function objects(): array {
		$cases = array();
		foreach ( array( 'recipients', 'headers', 'attachments', 'embeds' ) as $column ) {
			$cases[ "$column {}" ]        = array( array( $column => '{}' ) );
			$cases[ "$column numeric" ]   = array( array( $column => '{"0":"x"}' ) );
			$cases[ "$column numeric 2" ] = array( array( $column => '{"0":"x","1":"y"}' ) );
		}
		$cases['attachments numeric object'] = array( array( 'attachments' => '{"0":{"path":"/u/a"}}' ) );

		return $cases;
	}

	/**
	 * Objects in list columns.
	 *
	 * @dataProvider objects
	 *
	 * @param array<string, string> $overrides Column overrides.
	 */
	public function test_objects_are_not_lists( array $overrides ): void {
		$this->assertFalse( StoredEmail::from_row( self::row( $overrides ) )->intact );
	}

	/**
	 * Empty JSON lists stay valid.
	 */
	public function test_empty_lists_are_intact(): void {
		$email = StoredEmail::from_row(
			self::row(
				array(
					'headers'     => '[]',
					'attachments' => '[]',
					'embeds'      => '[]',
				)
			)
		);

		$this->assertTrue( $email->intact );
		$this->assertSame( array(), $email->attachments );
		$this->assertSame( 0, $email->embeds );
	}

	/**
	 * Damaged rows.
	 *
	 * @dataProvider damaged
	 *
	 * @param array<string, string> $overrides Column overrides.
	 */
	public function test_damaged_columns( array $overrides ): void {
		$this->assertFalse( StoredEmail::from_row( self::row( $overrides ) )->intact );
	}
}
