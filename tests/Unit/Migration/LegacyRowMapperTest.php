<?php
/**
 * D34/D36: an old row maps to the copied-email columns.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Migration;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Domain\Migration\LegacyRowMapper;

/**
 * Content as stored, the D34 splits, and the date rule.
 *
 * @covers \WPVibes\WPMailLog\Domain\Migration\LegacyRowMapper
 */
final class LegacyRowMapperTest extends TestCase {

	/**
	 * A complete old row.
	 *
	 * @param array<string, string|null> $changes Column changes.
	 * @return array<string, string|null>
	 */
	private static function row( array $changes = array() ): array {
		return array_merge(
			array(
				'id'               => '42',
				'to_email'         => 'a@example.test, B <b@example.test>',
				'subject'          => 'Ünïcödé <b>subject</b>',
				'message'          => "<p>Body</p>\r\nline",
				'headers'          => "From: Site <site@example.test>\r\nCc: c@example.test",
				'attachments'      => 'true',
				'sent_date'        => '2026-07-01 17:30:00',
				'captured_gmt'     => '2026-07-01 12:00:00',
				'attachments_file' => '/2026/07/a.pdf,,/2026/07/b c.pdf',
				'legacy_key'       => str_repeat( 'ab', 32 ),
			),
			$changes
		);
	}

	/**
	 * Every column follows the D34 "copied old email" rule; text is unchanged.
	 */
	public function test_maps_every_column(): void {
		$mapped = ( new LegacyRowMapper( new DateTimeZone( 'Asia/Kolkata' ) ) )->map( self::row() );

		$this->assertSame(
			array(
				'legacy_id'   => 42,
				'legacy_key'  => str_repeat( 'ab', 32 ),
				'created_gmt' => '2026-07-01 12:00:00',
				'recipients'  => '["a@example.test","B <b@example.test>"]',
				'subject'     => 'Ünïcödé <b>subject</b>',
				'message'     => "<p>Body</p>\r\nline",
				'headers'     => '["From: Site <site@example.test>","Cc: c@example.test"]',
				'attachments' => '[{"ref":"/2026/07/a.pdf"},{"ref":"/2026/07/b c.pdf"}]',
			),
			$mapped
		);
	}

	/**
	 * Empty recipients, headers and attachments are none; a NULL attachments_file too.
	 */
	public function test_empty_values_are_empty_lists(): void {
		$mapped = ( new LegacyRowMapper( new DateTimeZone( 'UTC' ) ) )->map(
			self::row(
				array(
					'to_email'         => '',
					'headers'          => '',
					'attachments_file' => null,
				)
			)
		);

		$this->assertIsArray( $mapped );
		$this->assertSame( array( '[]', '[]', '[]' ), array( $mapped['recipients'], $mapped['headers'], $mapped['attachments'] ) );
	}

	/**
	 * Dates: captured_gmt when it reads, otherwise sent_date from the site zone; neither is unreadable.
	 *
	 * @return array<string, array{string|null, string, string, string}>
	 */
	public static function dates(): array {
		return array(
			'captured_gmt wins'                => array( '2026-07-01 12:00:00', '2026-07-01 17:30:00', 'Asia/Kolkata', '2026-07-01 12:00:00' ),
			'empty captured_gmt: sent_date'    => array( '', '2026-07-01 17:30:00', 'Asia/Kolkata', '2026-07-01 12:00:00' ),
			'NULL captured_gmt: sent_date'     => array( null, '2026-01-15 09:00:00', 'America/New_York', '2026-01-15 14:00:00' ),
			'zero captured_gmt: sent_date'     => array( '0000-00-00 00:00:00', '2026-07-01 17:30:00', 'Asia/Kolkata', '2026-07-01 12:00:00' ),
			'malformed captured_gmt'           => array( '2026-02-30 10:00:00', '2026-03-01 10:00:00', 'UTC', '2026-03-01 10:00:00' ),
			'daylight-saving gap is read'      => array( '', '2026-03-08 02:30:00', 'America/New_York', '2026-03-08 07:30:00' ),
			'sent_date in v1 list format only' => array( '', '2026/07/01 17:30:00', 'UTC', LegacyRowMapper::UNREADABLE_DATE ),
			'neither readable'                 => array( 'garbage', '', 'UTC', LegacyRowMapper::UNREADABLE_DATE ),
			'year before 1000'                 => array( '0999-01-01 00:00:00', '0999-01-01 00:00:00', 'UTC', LegacyRowMapper::UNREADABLE_DATE ),
		);
	}

	/**
	 * The created_gmt rule (D36 mapping).
	 *
	 * @dataProvider dates
	 *
	 * @param string|null $captured Stored captured_gmt.
	 * @param string      $sent     Stored sent_date.
	 * @param string      $zone     Site time zone.
	 * @param string      $expected created_gmt, or the unreadable reason.
	 */
	public function test_created_gmt( ?string $captured, string $sent, string $zone, string $expected ): void {
		$mapped = ( new LegacyRowMapper( new DateTimeZone( $zone ) ) )->map(
			self::row(
				array(
					'captured_gmt' => $captured,
					'sent_date'    => $sent,
				)
			)
		);

		$this->assertSame( $expected, is_array( $mapped ) ? $mapped['created_gmt'] : $mapped );
	}

	/**
	 * Text that is not valid UTF-8 cannot be stored as JSON or by wpdb.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid_columns(): array {
		return array(
			'to_email'         => array( 'to_email' ),
			'subject'          => array( 'subject' ),
			'message'          => array( 'message' ),
			'headers'          => array( 'headers' ),
			'attachments_file' => array( 'attachments_file' ),
		);
	}

	/**
	 * Invalid UTF-8 in any content column is reported, never altered.
	 *
	 * @dataProvider invalid_columns
	 *
	 * @param string $column Column.
	 */
	public function test_invalid_utf8_is_not_encodable( string $column ): void {
		$mapped = ( new LegacyRowMapper( new DateTimeZone( 'UTC' ) ) )->map( self::row( array( $column => "bad \xC3\x28 byte" ) ) );

		$this->assertSame( LegacyRowMapper::NOT_ENCODABLE, $mapped );
	}
}
