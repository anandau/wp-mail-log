<?php
/**
 * D37: the upper v1 ID boundary.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures in a disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Rest\V1\V1Id;

/**
 * Emails at and past the largest v1 ID. In its own class because moving an
 * email ID that high raises the table's AUTO_INCREMENT, which a rollback does
 * not undo; the class's tables are dropped afterwards.
 *
 * @coversNothing
 * @group candidate
 * @group decision-d37
 */
final class D37BoundaryTest extends CandidateTestCase {

	/**
	 * The email at 2^53 − 1 is listed and usable; the one past it is never
	 * listed, found or deleted through v1.
	 */
	public function test_upper_boundary(): void {
		global $wpdb;
		$this->boot_rest();
		$this->runtime->boot_capture();
		$table = $this->runtime->table();
		foreach ( array( V1Id::MAX_EMAIL_ID, V1Id::MAX_EMAIL_ID + 1 ) as $email_id ) {
			$id = $this->insert_row( array( 'subject' => "Email {$email_id}" ) );
			$this->assertNotFalse( $wpdb->update( $table, array( 'email_id' => $email_id ), array( 'email_id' => $id - V1Id::OFFSET ) ) );
		}
		$this->assertSame( array( V1Id::MAX_EMAIL_ID, V1Id::MAX_EMAIL_ID + 1 ), array_map( 'intval', array_column( $this->stored(), 'email_id' ) ) );

		$data = $this->post_json(
			'/wml/v1/wml_logs',
			array(
				'pageIndex' => 0,
				'pageSize'  => 10,
			)
		)->get_data();
		$this->assertSame( array( '9007199254740991' ), array_column( $data['data'], 'id' ) );
		$this->assertSame( '1', $data['totalRows'] );

		$this->assertTrue(
			$this->post_form(
				'/wml/v1/wml_logs/send_mail',
				array(
					'id'       => '9007199254740991',
					'type'     => 'resend',
					'to_email' => 'again@example.test',
				)
			)->get_data()
		);
		$this->assert_error(
			$this->post_form(
				'/wml/v1/wml_logs/send_mail',
				array(
					'id'       => '9007199254740992',
					'type'     => 'resend',
					'to_email' => 'again@example.test',
				)
			),
			'not_found',
			404
		);
		$this->assertSame( '0 entries deleted', $this->post_json( '/wml/v1/wml_logs/delete', array( '9007199254740992' ) )->get_data()['message'] );
		$this->assertSame( '1 entry deleted', $this->post_json( '/wml/v1/wml_logs/delete', array( 9007199254740991 ) )->get_data()['message'] );

		$remaining = array_map( 'intval', array_column( $this->stored(), 'email_id' ) );
		$this->assertContains( V1Id::MAX_EMAIL_ID + 1, $remaining );
		$this->assertNotContains( V1Id::MAX_EMAIL_ID, $remaining );
	}
}
