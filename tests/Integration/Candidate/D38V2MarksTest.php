<?php
/**
 * D38 B: Failed labels, request markers and the failure filter in wml/v2.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

/**
 * The "What the list shows" table of D38 (docs/PHASE_1C_STORAGE.md), with
 * failures and emails stored directly so each case states its exact rows.
 *
 * @covers \WPVibes\WPMailLog\Application\Logs\LogList
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @group candidate
 * @group decision-d38
 */
final class D38V2MarksTest extends V2TestCase {

	private const R1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const R2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
	private const R3 = 'cccccccccccccccccccccccccccccccc';

	/**
	 * Marks of each listed item, keyed by "type:id".
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return array<string, array{failed: mixed, request_failures: mixed}>
	 */
	private function marks( array $params = array() ): array {
		$out = array();
		foreach ( $this->data( '/wml/v2/logs', $params )['items'] as $item ) {
			$out[ $item['type'] . ':' . $item['id'] ] = array(
				'failed'           => $item['failed'],
				'request_failures' => $item['request_failures'],
			);
		}

		return $out;
	}

	/**
	 * Only the email whose call was open is labelled, in a request with three emails.
	 */
	public function test_open_call_labels_exactly_one_email(): void {
		$first  = $this->insert_email( array( 'call_no' => 1 ) );
		$second = $this->insert_email( array( 'call_no' => 2 ) );
		$third  = $this->insert_email( array( 'call_no' => 3 ) );
		$this->insert_failure( self::R1, 2, 'phpmailer_2', '2026-12-19 10:00:05' );

		$marks = $this->marks();
		$this->assertSame(
			array(
				'code'     => 'phpmailer_2',
				'date_gmt' => '2026-12-19 10:00:05',
			),
			$marks[ "email:{$second}" ]['failed']
		);
		$this->assertNull( $marks[ "email:{$first}" ]['failed'] );
		$this->assertNull( $marks[ "email:{$third}" ]['failed'] );
		foreach ( $marks as $mark ) {
			$this->assertNull( $mark['request_failures'], 'A matched failure gives no request marker.' );
		}
	}

	/**
	 * A failure with no open call marks every email of its request, never labels.
	 */
	public function test_failure_without_open_call_marks_the_request(): void {
		$sent  = $this->insert_email( array( 'call_no' => 1 ) );
		$other = $this->insert_email( array( 'call_no' => 2 ) );
		$apart = $this->insert_email(
			array(
				'request_id' => self::R2,
				'call_no'    => 1,
			)
		);
		$this->insert_failure( self::R1, 0 );

		$marks = $this->marks();
		foreach ( array( $sent, $other ) as $id ) {
			$this->assertNull( $marks[ "email:{$id}" ]['failed'] );
			$this->assertSame(
				array(
					'failures' => 1,
					'emails'   => 2,
				),
				$marks[ "email:{$id}" ]['request_failures']
			);
		}
		$this->assertNull( $marks[ "email:{$apart}" ]['request_failures'] );
	}

	/**
	 * F11: the open call's email was never logged or was deleted: markers only.
	 */
	public function test_open_call_without_its_email_gives_a_marker(): void {
		$logged_b = $this->insert_email( array( 'call_no' => 2 ) );
		$this->insert_failure( self::R1, 1 ); // Call 1 (A) was not logged.

		$mark = $this->marks()[ "email:{$logged_b}" ];
		$this->assertNull( $mark['failed'] );
		$this->assertSame(
			array(
				'failures' => 1,
				'emails'   => 1,
			),
			$mark['request_failures']
		);

		$failed_a = $this->insert_email(
			array(
				'request_id' => self::R2,
				'call_no'    => 1,
			)
		);
		$sent_b   = $this->insert_email(
			array(
				'request_id' => self::R2,
				'call_no'    => 2,
			)
		);
		$this->insert_failure( self::R2, 1 );
		$this->assertNotNull( $this->marks()[ "email:{$failed_a}" ]['failed'] );
		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$failed_a}" )->get_status() );
		$this->assertNull( $this->marks()[ "email:{$sent_b}" ]['failed'], 'Deleting A never moves its label to B.' );
	}

	/**
	 * Call number 0 never labels (copied rows, and calls past 65,535).
	 */
	public function test_call_zero_never_labels(): void {
		$beyond = $this->insert_email( array( 'call_no' => 0 ) );
		$this->insert_failure( self::R1, 0 );

		$mark = $this->marks()[ "email:{$beyond}" ];
		$this->assertNull( $mark['failed'] );
		$this->assertSame( 1, $mark['request_failures']['failures'] ?? null );
	}

	/**
	 * Copied rows and old rows are never marked, even with a failure stored under ''.
	 */
	public function test_copied_and_old_rows_are_never_marked(): void {
		$old  = $this->insert_legacy();
		$copy = $this->copy_legacy( $this->insert_legacy() );
		$this->insert_failure( '', 0 );

		$marks = $this->marks();
		$this->assertSame(
			array(
				'failed'           => null,
				'request_failures' => null,
			),
			$marks[ "email:{$copy}" ]
		);
		$this->assertSame(
			array(
				'failed'           => null,
				'request_failures' => null,
			),
			$marks[ "old:{$old}" ]
		);
	}

	/**
	 * The "Requests with a failure" filter lists every email of every request
	 * with a stored failure, labelled or marked; request links list one request.
	 */
	public function test_failure_filter_and_request_link(): void {
		$labelled = $this->insert_email( array( 'call_no' => 1 ) );
		$marked   = $this->insert_email(
			array(
				'request_id' => self::R2,
				'call_no'    => 1,
			)
		);
		$this->insert_email(
			array(
				'request_id' => self::R3,
				'call_no'    => 1,
			)
		);
		$this->insert_legacy();
		$this->insert_failure( self::R1, 1 );
		$this->insert_failure( self::R2, 0 );

		$this->assertEqualsCanonicalizing( array( "email:{$labelled}", "email:{$marked}" ), $this->listed( array( 'with_failure' => true ) ) );
		$this->assertSame( 2, $this->data( '/wml/v2/logs', array( 'with_failure' => true ) )['total'] );
		$this->assertSame( array( "email:{$marked}" ), $this->listed( array( 'request' => self::R2 ) ) );
	}

	/**
	 * With no stored failure, the failure filter lists nothing.
	 */
	public function test_failure_filter_without_failures_is_empty(): void {
		$this->insert_email();
		$this->assertSame( array(), $this->listed( array( 'with_failure' => true ) ) );
	}

	/**
	 * Markers exist only while the failure is among the newest 100 (D32).
	 */
	public function test_markers_follow_the_newest_100(): void {
		$email = $this->insert_email( array( 'call_no' => 1 ) );
		$this->insert_failure( self::R1, 1 );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->insert_failure( self::R3, 0 );
		}

		$this->assertNull( $this->marks()[ "email:{$email}" ]['failed'] );
		$this->assertSame(
			array(),
			$this->listed(
				array(
					'request'      => self::R1,
					'with_failure' => true,
				)
			)
		);
	}

	/**
	 * The failure panel: newest first, with each request's email count and the labelled email.
	 */
	public function test_failure_panel(): void {
		$labelled = $this->insert_email( array( 'call_no' => 1 ) );
		$this->insert_email( array( 'call_no' => 2 ) );
		$this->insert_failure( self::R1, 1, 'phpmailer_0', '2026-12-19 10:00:00' );
		$this->insert_failure( self::R2, 0, 'other', '2026-12-19 11:00:00' );

		$failures = $this->data( '/wml/v2/failures' )['failures'];
		$this->assertSame( array( 'other', 'phpmailer_0' ), array_column( $failures, 'code' ) );
		$this->assertSame( array( 0, 2 ), array_column( $failures, 'emails' ) );
		$this->assertSame( array( null, $labelled ), array_column( $failures, 'labelled_id' ) );
		$this->assertSame( array( false, true ), array_column( $failures, 'while_sending' ) );
		$this->assertSame( array( self::R2, self::R1 ), array_column( $failures, 'request_id' ) );
	}
}
