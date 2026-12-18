<?php
/**
 * D27: v1 list fixes on the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bulk fixture insert into the legacy table in a disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

/**
 * Replaces the parity-change-d27 list cases.
 *
 * @coversNothing
 * @group candidate
 * @group decision-d27
 */
final class D27ListTest extends CandidateTestCase {

	/**
	 * Boots the routes for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->boot_rest();
	}

	/**
	 * OR clauses are grouped, so they stay inside the date range.
	 */
	public function test_or_filter_stays_in_date_range(): void {
		$this->insert_row(
			array(
				'subject'   => 'Old',
				'sent_date' => gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ),
			)
		);
		$recent = $this->insert_row( array( 'subject' => 'Old' ) );

		$data = $this->post_json(
			'/wml/v1/wml_logs',
			array(
				'pageIndex'      => 0,
				'pageSize'       => 10,
				'filterRelation' => 'OR',
				'filter'         => array(
					array(
						'key'      => 'subject',
						'operator' => '=',
						'value'    => 'Nothing',
					),
					array(
						'key'      => 'subject',
						'operator' => '=',
						'value'    => 'Old',
					),
				),
			)
		)->get_data();

		$this->assertSame( array( (string) $recent ), array_column( $data['data'], 'id' ) );
		$this->assertSame( '1', $data['totalRows'] );
	}

	/**
	 * The page size is capped at 100; totals still count every row.
	 */
	public function test_page_size_is_capped(): void {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$values = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %s, %s)', 'r@example.test', "Row {$i}", 'M', '', 'false', $now, $now, '' );
		}
		$wpdb->query( 'INSERT INTO ' . self::table() . ' (to_email, subject, message, headers, attachments, sent_date, captured_gmt, attachments_file) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each tuple is prepared.

		$data = $this->post_json(
			'/wml/v1/wml_logs',
			array(
				'pageIndex' => 0,
				'pageSize'  => 100000,
			)
		)->get_data();

		$this->assertCount( 100, $data['data'] );
		$this->assertSame( '101', $data['totalRows'] );
	}

	/**
	 * A missing pageIndex means the first page (v1.1.6 raised a PHP warning).
	 */
	public function test_missing_page_index_is_first_page(): void {
		$id = $this->insert_row();

		$response = $this->post_json( '/wml/v1/wml_logs', array( 'pageSize' => 10 ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( (string) $id ), array_column( $response->get_data()['data'], 'id' ) );
	}
}
