<?php
/**
 * Proof: a replacement writer can produce rows identical to v1.1.6 capture.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use WPVibes\WPMailLog\Tests\Proofs\Correlation\LegacyRowMapper;

/**
 * Compares LegacyRowMapper with the unmodified v1.1.6 Capture_Mail for the
 * same final wp_mail() arguments, column by column (timestamps excluded).
 *
 * @coversNothing
 * @group proofs
 */
final class LegacyRowParityTest extends ProofTestCase {

	/**
	 * Mapper output equals what v1.1.6 stores.
	 *
	 * @dataProvider mail_inputs
	 *
	 * @param array<string, mixed> $atts Final wp_mail() arguments.
	 */
	public function test_mapper_matches_legacy_capture( array $atts ): void {
		$this->assert_parity( $atts, true );
	}

	/**
	 * The parity check fails when v1.1.6 capture did not store a row: a skipped
	 * comparison can never pass (review F4).
	 */
	public function test_parity_check_fails_without_a_stored_row(): void {
		$this->expectException( \PHPUnit\Framework\AssertionFailedError::class );

		$this->assert_parity(
			array(
				'to'      => 'one@example.test',
				'subject' => 'Not captured',
				'message' => 'Hello',
			),
			false
		);
	}

	/**
	 * Inputs v1.1.6 drops are asserted explicitly, not folded into parity:
	 * a subject over VARCHAR(250) leaves no row and no error report.
	 */
	public function test_legacy_capture_drops_overlong_subject(): void {
		global $wpdb;
		$before = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::legacy_table() ) );

		$suppress = $wpdb->suppress_errors( true );
		$returned = \WML\Classes\Capture_Mail::log_email(
			array(
				'to'          => 'one@example.test',
				'subject'     => str_repeat( 'S', 251 ),
				'message'     => 'Hello',
				'headers'     => '',
				'attachments' => array(),
			)
		);
		$wpdb->suppress_errors( $suppress );

		$this->assertIsArray( $returned, 'Mail arguments are still returned to wp_mail().' );
		$this->assertSame( $before, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::legacy_table() ) ) );
	}

	/**
	 * Runs v1.1.6 capture (optionally) and compares the newest row with the mapper.
	 *
	 * @param array<string, mixed> $atts    Final wp_mail() arguments.
	 * @param bool                 $capture Whether to run the legacy capture.
	 */
	private function assert_parity( array $atts, bool $capture ): void {
		global $wpdb;
		$atts += array(
			'headers'     => '',
			'attachments' => array(),
		);

		if ( $capture ) {
			$suppress = $wpdb->suppress_errors( true );
			\WML\Classes\Capture_Mail::log_email( $atts );
			$wpdb->suppress_errors( $suppress );
		}

		$stored = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', self::legacy_table() ), ARRAY_A );
		$this->assertIsArray( $stored, 'v1.1.6 capture stored no row, so parity is not proven.' );

		$mapped = LegacyRowMapper::map( $atts, 'ignored', 'ignored' );
		unset( $stored['id'], $stored['sent_date'], $stored['captured_gmt'], $mapped['sent_date'], $mapped['captured_gmt'] );
		$this->assertSame( $stored, $mapped );
	}

	/**
	 * Representative inputs, including ones v1.1.6 handles oddly.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function mail_inputs(): array {
		return array(
			'plain string'                 => array(
				array(
					'to'      => 'one@example.test',
					'subject' => 'Plain',
					'message' => 'Hello',
				),
			),
			'comma list with spaces'       => array(
				array(
					'to'      => 'one@example.test,  two@example.test',
					'subject' => 'List',
					'message' => 'Hello',
				),
			),
			'array recipients'             => array(
				array(
					'to'      => array( 'one@example.test', 'Two <two@example.test>' ),
					'subject' => 'Array',
					'message' => 'Hello',
				),
			),
			'html with script and style'   => array(
				array(
					'to'      => 'one@example.test',
					'subject' => "<b>Tags</b>\nnewline",
					'message' => '<style>p{color:red}</style><p onclick="x()">Hi</p><script>alert(1)</script>',
				),
			),
			'string headers'               => array(
				array(
					'to'      => 'one@example.test',
					'subject' => 'Headers',
					'message' => 'Hello',
					'headers' => "Content-Type: text/html\r\nCc: cc@example.test",
				),
			),
			'uploads attachment'           => array(
				array(
					'to'          => 'one@example.test',
					'subject'     => 'Attachment',
					'message'     => 'Hello',
					'attachments' => array( '/srv/site/wp-content/uploads/2026/01/report.pdf' ),
				),
			),
			'non-uploads attachment'       => array(
				array(
					'to'          => 'one@example.test',
					'subject'     => 'Outside uploads',
					'message'     => 'Hello',
					'attachments' => array( '/tmp/generated/invoice.pdf' ),
				),
			),
			'string attachment (not list)' => array(
				array(
					'to'          => 'one@example.test',
					'subject'     => 'String attachment',
					'message'     => 'Hello',
					'attachments' => '/srv/site/wp-content/uploads/a.pdf',
				),
			),
		);
	}

	/**
	 * Array headers: v1.1.6 passes the array straight to wpdb::insert().
	 */
	public function test_array_headers_behaviour_of_legacy_capture(): void {
		global $wpdb;
		// v1.1.6 hands the array to wpdb, which reports incorrect usage on WP 6.9.
		$this->setExpectedIncorrectUsage( 'wpdb::prepare' );
		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::legacy_table() ) );

		$suppress = $wpdb->suppress_errors( true );
		\WML\Classes\Capture_Mail::log_email(
			array(
				'to'          => 'one@example.test',
				'subject'     => 'Array headers',
				'message'     => 'Hello',
				'headers'     => array( 'Content-Type: text/html', 'Cc: cc@example.test' ),
				'attachments' => array(),
			)
		);
		$wpdb->suppress_errors( $suppress );

		$after = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::legacy_table() ) );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT subject, headers FROM %i ORDER BY id DESC LIMIT 1', self::legacy_table() ), ARRAY_A );
		Evidence::record(
			'parity.array_headers',
			array(
				'row_written' => $after > $before,
				'stored_row'  => $row,
			)
		);
		$this->assertSame( $before + 1, $after, 'v1.1.6 still writes a row for array headers.' );
		$this->assertIsArray( $row );
		$this->assertSame( '', $row['headers'], 'v1.1.6 stores array headers as an empty string: they are lost.' );
	}
}
