<?php
/**
 * D36 B: CSV cells are escaped against spreadsheet formula injection.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Migration;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Infrastructure\WordPress\OldLogCsv;

/**
 * Formula-like cells get a leading quote; other text is unchanged.
 *
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\OldLogCsv::cell
 */
final class OldLogCsvCellTest extends TestCase {

	/**
	 * Cells and their escaped form.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function cells(): array {
		return array(
			'equals'            => array( '=HYPERLINK("https://example.test")', '\'=HYPERLINK("https://example.test")' ),
			'plus'              => array( '+1+2', "'+1+2" ),
			'minus'             => array( '-2+3', "'-2+3" ),
			'at'                => array( '@SUM(A1)', "'@SUM(A1)" ),
			'tab'               => array( "\t=1", "'\t=1" ),
			'carriage return'   => array( "\r=1", "'\r=1" ),
			'leading spaces'    => array( '  =1', "'  =1" ),
			'plain text'        => array( 'Order 42 = paid', 'Order 42 = paid' ),
			'email'             => array( 'a@example.test', 'a@example.test' ),
			'empty'             => array( '', '' ),
			'date'              => array( '2026-12-20 04:00:00', '2026-12-20 04:00:00' ),
			'html'              => array( '<p>=1</p>', '<p>=1</p>' ),
			'line break inside' => array( "a\n=1", "a\n=1" ),
		);
	}

	/**
	 * Escaping rule.
	 *
	 * @dataProvider cells
	 *
	 * @param string $value    Stored value.
	 * @param string $expected Cell.
	 */
	public function test_cell( string $value, string $expected ): void {
		$this->assertSame( $expected, OldLogCsv::cell( $value ) );
	}
}
