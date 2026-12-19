<?php
/**
 * The production identity key equals the one proven in 0B-2 (D35).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Storage;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Domain\Storage\LegacyIdentity;
use WPVibes\WPMailLog\Tests\Proofs\Storage\EntryIdentity;

/**
 * Same columns, same SQL and the same key for every framing case.
 *
 * @covers \WPVibes\WPMailLog\Domain\Storage\LegacyIdentity
 */
final class LegacyIdentityTest extends TestCase {

	/**
	 * Columns and SQL are the proven ones, byte for byte.
	 */
	public function test_matches_the_proof(): void {
		$this->assertSame( EntryIdentity::COLUMNS, LegacyIdentity::COLUMNS );
		$this->assertSame( EntryIdentity::SQL_EXPRESSION, LegacyIdentity::SQL_EXPRESSION );
	}

	/**
	 * Rows that frame differently.
	 *
	 * @return array<string, array{array<string, string|null>}>
	 */
	public static function rows(): array {
		$base = array(
			'id'               => '7',
			'to_email'         => 'a@example.test',
			'subject'          => 'Ünïcödé 📧',
			'message'          => '<p>Body</p>',
			'headers'          => '',
			'attachments'      => 'false',
			'sent_date'        => '2026-01-01 10:00:00',
			'captured_gmt'     => '2026-01-01 09:00:00',
			'attachments_file' => '',
		);

		return array(
			'plain'          => array( $base ),
			'null file'      => array( array_merge( $base, array( 'attachments_file' => null ) ) ),
			'shifted bytes'  => array(
				array_merge(
					$base,
					array(
						'to_email' => 'a@example.tes',
						'subject'  => 't' . $base['subject'],
					)
				),
			),
			'missing column' => array( array( 'id' => '7' ) ),
		);
	}

	/**
	 * The production key equals the proven key.
	 *
	 * @dataProvider rows
	 * @param array<string, string|null> $row Row.
	 */
	public function test_same_key( array $row ): void {
		$this->assertSame( EntryIdentity::key( $row ), LegacyIdentity::key( $row ) );
	}

	/**
	 * NULL and '' differ, and moving bytes between columns changes the key.
	 */
	public function test_framing_distinguishes(): void {
		$rows = self::rows();
		$keys = array_map( static fn( array $args ): string => LegacyIdentity::key( $args[0] ), $rows );
		$this->assertCount( count( $rows ), array_unique( $keys ) );
	}
}
