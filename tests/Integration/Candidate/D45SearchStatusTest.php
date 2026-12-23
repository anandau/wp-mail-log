<?php
/**
 * D45: quick search and status in wml/v2.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

/**
 * The list screen's quick search (To or Subject contains the text, AND-ed
 * with every other filter) and its status tabs (All, Logged, Failed, Old log).
 *
 * @covers \WPVibes\WPMailLog\Application\Logs\LogList
 * @covers \WPVibes\WPMailLog\Application\Logs\LogQuery
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @group candidate
 * @group decision-d45
 */
final class D45SearchStatusTest extends V2TestCase {

	private const R1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const R2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	/**
	 * Search matches To or Subject in new emails and old rows, never the message.
	 */
	public function test_search_matches_to_or_subject(): void {
		$by_subject = $this->insert_email( array( 'subject' => 'Order confirmation' ) );
		$by_to      = $this->insert_email( array( 'recipients' => array( 'order-desk@example.test' ) ) );
		$this->insert_email( array( 'message' => 'Your order is ready' ) );
		$old_subject = $this->insert_legacy( array( 'subject' => 'Old ORDER 7' ) );
		$old_to      = $this->insert_legacy( array( 'to_email' => 'orders@example.test' ) );
		$this->insert_legacy( array( 'message' => 'order in the body only' ) );

		$this->assertEqualsCanonicalizing(
			array( "email:{$by_subject}", "email:{$by_to}", "old:{$old_subject}", "old:{$old_to}" ),
			$this->listed( array( 'search' => 'order' ) )
		);
		$this->assertSame( 4, $this->data( '/wml/v2/logs', array( 'search' => 'order' ) )['total'] );
	}

	/**
	 * Recipient search on the fast path (a value with no space, comma, quote,
	 * bracket or backslash) matches the list as shown, which keeps JSON
	 * escapes as stored (D40); the list's brackets never match.
	 */
	public function test_recipient_search_fast_path(): void {
		$gmail   = $this->insert_email( array( 'recipients' => array( 'a@gmail.test', ' b@example.test' ) ) );
		$escaped = $this->insert_email( array( 'recipients' => array( "line\nbreak@example.test" ) ) );

		$this->assertSame( array( "email:{$gmail}" ), $this->listed( array( 'search' => 'GMAIL.test' ) ) );
		$this->assertSame( array( "email:{$escaped}" ), $this->listed( array( 'search' => 'break@' ) ) );
		$this->assertSame( array( "email:{$escaped}" ), $this->listed( array( 'search' => 'nbreak' ) ) );
		$this->assertSame( array(), $this->listed( array( 'search' => '[' ) ) );
		$this->assertSame( array(), $this->listed( array( 'search' => '［' ) ) );
		$this->assertSame( array(), $this->listed( array( 'search' => '＂' ) ) );
		$this->assertSame( 0, $this->data( '/wml/v2/logs', array( 'search' => '［' ) )['total'] );
		$this->assertSame( array( "email:{$gmail}" ), $this->listed( array( 'search' => 'test, b@' ) ) );
		$named = $this->insert_email( array( 'recipients' => array( 'Login Details <ld@example.test>' ) ) );
		$this->assertSame( array( "email:{$named}" ), $this->listed( array( 'search' => 'login details' ) ) );
		$this->assertSame( array(), $this->listed( array( 'search' => 'Details<ld' ) ) );
	}

	/**
	 * Search is AND-ed with OR filters, and LIKE wildcards in it are literal.
	 */
	public function test_search_is_anded_and_literal(): void {
		$both = $this->insert_email( array( 'subject' => 'Order 100% paid' ) );
		$this->insert_email( array( 'subject' => 'Invoice 100% paid' ) );
		$this->insert_email( array( 'subject' => 'Order 1000 paid' ) );

		$params = array(
			'search'   => '100%',
			'relation' => 'OR',
			'filter'   => array(
				array(
					'key'      => 'subject',
					'operator' => 'LIKE',
					'value'    => 'Order',
				),
				array(
					'key'      => 'subject',
					'operator' => 'LIKE',
					'value'    => 'Refund',
				),
			),
		);
		$this->assertSame( array( "email:{$both}" ), $this->listed( $params ) );
	}

	/**
	 * Failed lists exactly the labelled emails; Logged every other new email; Old log only old rows.
	 */
	public function test_status_tabs(): void {
		$sent     = $this->insert_email( array( 'call_no' => 1 ) );
		$labelled = $this->insert_email( array( 'call_no' => 2 ) );
		$marked   = $this->insert_email(
			array(
				'request_id' => self::R2,
				'call_no'    => 1,
			)
		);
		$old      = $this->insert_legacy();
		$copied   = $this->copy_legacy( $this->insert_legacy( array( 'subject' => 'Copied' ) ) );
		$this->insert_failure( self::R1, 2 );
		$this->insert_failure( self::R2, 0 ); // A request marker, not a label.

		$this->assertSame( array( "email:{$labelled}" ), $this->listed( array( 'status' => 'failed' ) ) );
		$this->assertSame( 1, $this->data( '/wml/v2/logs', array( 'status' => 'failed' ) )['total'] );
		$this->assertEqualsCanonicalizing( array( "email:{$sent}", "email:{$marked}", "email:{$copied}" ), $this->listed( array( 'status' => 'logged' ) ) );
		$this->assertSame( array( "old:{$old}" ), $this->listed( array( 'status' => 'old' ) ) );
		$this->assertSame( 1, $this->data( '/wml/v2/logs', array( 'status' => 'old' ) )['total'] );
		$this->assertCount( 5, $this->listed( array( 'status' => 'all' ) ) );
	}

	/**
	 * Without any failure, Failed is empty and Logged lists every new email.
	 */
	public function test_status_without_failures(): void {
		$email = $this->insert_email();
		$this->insert_legacy();

		$this->assertSame( array(), $this->listed( array( 'status' => 'failed' ) ) );
		$this->assertSame( array( "email:{$email}" ), $this->listed( array( 'status' => 'logged' ) ) );
	}

	/**
	 * The old-log status pages through old rows from the first one.
	 */
	public function test_old_status_pages(): void {
		$this->insert_email();
		$this->insert_email();
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $this->insert_legacy( array( 'subject' => "Old {$i}" ) );
		}

		$params = array(
			'status'   => 'old',
			'per_page' => 2,
		);
		$this->assertSame( array( "old:{$ids[2]}", "old:{$ids[1]}" ), $this->listed( $params ) );
		$this->assertSame( array( "old:{$ids[0]}" ), $this->listed( $params + array( 'page' => 2 ) ) );
		$this->assertSame( 3, $this->data( '/wml/v2/logs', $params )['total'] );
	}

	/**
	 * SQL sent to the database while listing (review round 0 F1, F2).
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return list<string>
	 */
	private function queries( array $params ): array {
		$seen   = array();
		$record = static function ( string $sql ) use ( &$seen ): string {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		try {
			$this->listed( $params );
		} finally {
			remove_filter( 'query', $record );
		}

		return $seen;
	}

	/**
	 * Failed reads its few labelled emails by ID, without forcing the date index (F1).
	 */
	public function test_failed_status_does_not_force_the_date_index(): void {
		$this->insert_email( array( 'call_no' => 1 ) );
		$labelled = $this->insert_email( array( 'call_no' => 2 ) );
		$this->insert_failure( self::R1, 2 );

		$queries = $this->queries( array( 'status' => 'failed' ) );
		$reads   = array_values( array_filter( $queries, static fn( string $sql ): bool => str_contains( $sql, 'email_id IN (' . $labelled . ')' ) ) );
		$this->assertNotEmpty( $reads, 'The labelled IDs are in the query.' );
		foreach ( $reads as $sql ) {
			$this->assertStringNotContainsString( 'FORCE INDEX', $sql );
		}
		$this->assertStringContainsString( 'FORCE INDEX (created_gmt)', implode( "\n", $this->queries( array( 'status' => 'logged' ) ) ), 'Logged keeps the date index.' );
	}

	/**
	 * Old log never counts or reads new emails, with or without search (F2).
	 */
	public function test_old_status_skips_new_emails(): void {
		$this->insert_email( array( 'subject' => 'Order new' ) );
		$old = $this->insert_legacy( array( 'subject' => 'Order old' ) );

		$cases = array(
			array( 'status' => 'old' ),
			array(
				'status' => 'old',
				'search' => 'order',
			),
		);
		foreach ( $cases as $params ) {
			$this->assertSame( array( "old:{$old}" ), $this->listed( $params ) );
			foreach ( $this->queries( $params ) as $sql ) {
				$this->assertDoesNotMatchRegularExpression( '/COUNT\(email_id\) FROM \S+ WHERE 1 = 1/', $sql, 'No count of matching new emails.' );
				$this->assertStringNotContainsString( 'ORDER BY created_gmt DESC', $sql, 'No page of new emails.' );
			}
		}
	}

	/**
	 * Search and status combine, and bad values are refused.
	 */
	public function test_search_with_status_and_validation(): void {
		$this->insert_email(
			array(
				'subject' => 'Order sent',
				'call_no' => 1,
			)
		);
		$failed = $this->insert_email(
			array(
				'subject' => 'Order failed',
				'call_no' => 2,
			)
		);
		$this->insert_failure( self::R1, 2 );

		$this->assertSame(
			array( "email:{$failed}" ),
			$this->listed(
				array(
					'status' => 'failed',
					'search' => 'order',
				)
			)
		);
		$this->assertSame( 400, $this->get( '/wml/v2/logs', array( 'status' => 'bounced' ) )->get_status() );
		$this->assertSame( 400, $this->get( '/wml/v2/logs', array( 'search' => str_repeat( 'x', 201 ) ) )->get_status() );
	}
}
