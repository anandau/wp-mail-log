<?php
/**
 * D36 B: the CSV download of the old log.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- Reads the CSV from a memory stream.

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use WPVibes\WPMailLog\Infrastructure\WordPress\OldLogCsv;

/**
 * Every row and column as stored, read in batches, cells escaped, and a
 * marker when the log cannot be read completely.
 *
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\OldLogCsv
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository::rows_after
 * @group candidate
 * @group decision-d36
 */
final class OldLogCsvTest extends MigrationTestCase {

	/**
	 * Reads of the old table made to fail by fail_second_batch().
	 *
	 * @var int
	 */
	private int $batches = 0;

	/**
	 * Removes the failure filter.
	 */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'fail_second_batch' ) );
		parent::tear_down();
	}

	/**
	 * Makes the second batch read of the old table fail.
	 *
	 * @param string $query Query.
	 */
	public function fail_second_batch( string $query ): string {
		if ( str_starts_with( $query, 'SELECT * FROM `' . self::legacy_table() . '` WHERE id >' ) && 2 === ++$this->batches ) {
			return 'SELECT * FROM `wml_missing_table_for_test`';
		}

		return $query;
	}

	/**
	 * The CSV of the current old table.
	 *
	 * @return array{0: int, 1: string}
	 */
	private function csv(): array {
		$out = fopen( 'php://memory', 'w+' );
		$this->assertIsResource( $out );
		$written = ( new OldLogCsv( $this->legacy ) )->write( $out );
		rewind( $out );
		$text = (string) stream_get_contents( $out );
		fclose( $out );

		return array( $written, $text );
	}

	/**
	 * Header row, then each row's nine columns as stored; formula-like cells escaped.
	 */
	public function test_rows_and_escaping(): void {
		$this->old(
			array(
				'to_email'         => 'a@example.test, B <b@example.test>',
				'subject'          => '=HYPERLINK("https://example.test","x")',
				'message'          => "<p>Line \"one\"</p>\r\n-two",
				'headers'          => "From: Site <site@example.test>\r\nCc: c@example.test",
				'attachments'      => 'true',
				'attachments_file' => '/2026/12/a.pdf,/2026/12/b.pdf',
			)
		);
		$this->old(
			array(
				'subject'          => 'Ünïcödé',
				'attachments_file' => null,
			)
		);

		list( $written, $text ) = $this->csv();

		$this->assertSame( 2, $written );
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $text );
		$rows = array_map( static fn( string $line ): array => str_getcsv( $line, ',', '"', '' ), self::records( substr( $text, 3 ) ) );
		$this->assertSame(
			array(
				array( 'id', 'to_email', 'subject', 'message', 'headers', 'attachments', 'sent_date', 'captured_gmt', 'attachments_file' ),
				array( '1', 'a@example.test, B <b@example.test>', '\'=HYPERLINK("https://example.test","x")', "<p>Line \"one\"</p>\r\n-two", "From: Site <site@example.test>\r\nCc: c@example.test", 'true', '2026-12-19 17:30:00', '2026-12-19 12:00:00', '/2026/12/a.pdf,/2026/12/b.pdf' ),
				array( '2', 'old@example.test', 'Ünïcödé', '<p>Old body</p>', '', 'false', '2026-12-19 17:30:00', '2026-12-19 12:00:00', '' ),
			),
			$rows
		);
	}

	/**
	 * Every row is written once across batch boundaries.
	 */
	public function test_batches(): void {
		$this->olds( OldLogCsv::BATCH + 1 );

		list( $written, $text ) = $this->csv();

		$this->assertSame( OldLogCsv::BATCH + 1, $written );
		$records = self::records( substr( $text, 3 ) );
		$this->assertCount( OldLogCsv::BATCH + 2, $records );
		$this->assertSame( 'Old ' . ( OldLogCsv::BATCH + 1 ), str_getcsv( (string) end( $records ), ',', '"', '' )[2] );
	}

	/**
	 * A read that fails part way ends the file with an "incomplete" line.
	 */
	public function test_incomplete_read_is_marked(): void {
		$this->olds( OldLogCsv::BATCH + 1 );
		add_filter( 'query', array( $this, 'fail_second_batch' ) );

		list( $written, $text ) = $this->csv();

		$this->assertSame( OldLogCsv::BATCH, $written );
		$this->assertStringEndsWith( "\"Incomplete: the old table could not be read completely.\"\r\n", $text );
	}

	/**
	 * CSV records (a record ends at CRLF outside quotes).
	 *
	 * @param string $text CSV without the byte order mark.
	 * @return list<string>
	 */
	private static function records( string $text ): array {
		$records = array();
		$current = '';
		$quoted  = false;
		$length  = strlen( $text );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $text[ $i ];
			if ( '"' === $char ) {
				$quoted = ! $quoted;
			}
			if ( ! $quoted && "\r" === $char && "\n" === ( $text[ $i + 1 ] ?? '' ) ) {
				$records[] = $current;
				$current   = '';
				++$i;
				continue;
			}
			$current .= $char;
		}

		return $records;
	}
}
