<?php
/**
 * D34: every email is stored in full in `wml_emails`; v1 shows it in the v1.1.6 format.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Domain\Capture\Omission;

/**
 * Replaces the parity-change-d34 cases: v1.1.6 sanitized, cut or dropped what
 * it stored; the rebuilt runtime stores the raw values and applies the
 * v1.1.6 output format only in v1 responses (D37).
 *
 * @coversNothing
 * @group candidate
 * @group decision-d34
 */
final class D34CaptureTest extends CandidateTestCase {

	/**
	 * Boots capture and routes for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->runtime->boot_capture();
		$this->boot_rest();
	}

	/**
	 * The v1 list, newest first.
	 *
	 * @param array<string, mixed> $params Extra list parameters.
	 * @return list<array<string, mixed>>
	 */
	private function listed( array $params = array() ): array {
		return $this->post_json(
			'/wml/v1/wml_logs',
			array_merge(
				array(
					'pageIndex' => 0,
					'pageSize'  => 100,
				),
				$params
			)
		)->get_data()['data'];
	}

	/**
	 * A JSON column of a stored row.
	 *
	 * @param array<string, string|null> $row    Stored row.
	 * @param string                     $column Column.
	 * @return mixed
	 */
	private static function decoded( array $row, string $column ): mixed {
		return json_decode( (string) $row[ $column ], true );
	}

	/**
	 * Raw values are stored; v1 shows them as v1.1.6 did: subject sanitized,
	 * message through wp_kses, headers joined with CRLF.
	 */
	public function test_stored_raw_and_listed_in_v1_format(): void {
		$subject = "Hello <b>World</b>\n  again";
		$message = '<p>Hi</p><script>alert(1)</script><style>p{color:red}</style>';
		wp_mail( 'one@example.test,two@example.test', $subject, $message, "Content-Type: text/html\r\nX-Synthetic: 1" );

		$row = $this->stored()[0];
		$this->assertSame( array( 'one@example.test', 'two@example.test' ), self::decoded( $row, 'recipients' ) );
		$this->assertSame( $subject, $row['subject'] );
		$this->assertSame( $message, $row['message'] );
		$this->assertSame( array( 'Content-Type: text/html', 'X-Synthetic: 1' ), self::decoded( $row, 'headers' ) );
		$this->assertSame( array(), self::decoded( $row, 'attachments' ) );

		$item = $this->listed()[0];
		$this->assertSame( 'one@example.test, two@example.test', $item['to_email'] );
		$this->assertSame( 'Hello World again', $item['subject'] );
		$this->assertSame( self::legacy_kses( $message ), $item['message'] );
		$this->assertStringNotContainsString( '<script', $item['message'] );
		$this->assertSame( "Content-Type: text/html\r\nX-Synthetic: 1", $item['headers'] );
		$this->assertSame( 'false', $item['attachments'] );
		$this->assertSame( '', $item['files'] );
		$this->assertArrayNotHasKey( 'dataFile', $item );
		$this->assertMatchesRegularExpression( '#^\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2}$#', $item['sent_date'] );
	}

	/**
	 * Recipients are kept as passed, display names included; v1 joins them
	 * trimmed, and the to_email filter matches that form.
	 */
	public function test_recipients_are_kept_as_passed(): void {
		wp_mail( array( 'a@example.test', ' b@example.test ' ), 'S', 'M' );
		wp_mail( 'Jane Doe <jane@example.test>', 'S', 'M' );

		$rows = $this->stored();
		$this->assertSame( array( 'a@example.test', ' b@example.test ' ), self::decoded( $rows[0], 'recipients' ) );
		$this->assertSame( array( 'Jane Doe <jane@example.test>' ), self::decoded( $rows[1], 'recipients' ) );
		$this->assertSame( array( 'Jane Doe <jane@example.test>', 'a@example.test, b@example.test' ), array_column( $this->listed(), 'to_email' ) );

		$filter = static fn( string $operator, string $value ): array => array(
			'filter' => array(
				array(
					'key'      => 'to_email',
					'operator' => $operator,
					'value'    => $value,
				),
			),
		);
		$this->assertSame( array( 'Jane Doe <jane@example.test>' ), array_column( $this->listed( $filter( '=', 'Jane Doe <jane@example.test>' ) ), 'to_email' ) );
		$this->assertSame( array( 'Jane Doe <jane@example.test>' ), array_column( $this->listed( $filter( 'LIKE', 'Doe <jane' ) ), 'to_email' ) );
		$this->assertSame( array( 'a@example.test, b@example.test' ), array_column( $this->listed( $filter( '!=', 'Jane Doe <jane@example.test>' ) ), 'to_email' ) );
		$this->assertSame( array( 'a@example.test, b@example.test' ), array_column( $this->listed( $filter( 'NOT LIKE', 'jane' ) ), 'to_email' ) );
		$this->assertSame( array( 'a@example.test, b@example.test' ), array_column( $this->listed( $filter( 'LIKE', ' b@example' ) ), 'to_email' ) );
		$this->assertSame( array(), $this->listed( $filter( 'LIKE', 'test","' ) ), 'A value never matches across recipients.' );
	}

	/**
	 * Recipient filters compare the list as v1 shows it, joined with ", " (D40);
	 * LIKE escapes JSON and wildcards. As in v1.1.6, "=" compares that whole
	 * string, so a value without the space after each comma does not match.
	 */
	public function test_recipient_filters_on_string_input(): void {
		wp_mail( 'x@example.test, y@example.test', 'S', 'M' );
		wp_mail( 'quote"100%@example.test', 'S', 'M' );
		wp_mail( array( 'p@example.test', 'q@example.test' ), 'S', 'M' );

		$filter = static fn( string $operator, string $value ): array => array(
			'filter' => array(
				array(
					'key'      => 'to_email',
					'operator' => $operator,
					'value'    => $value,
				),
			),
		);
		$this->assertSame( array( 'x@example.test, y@example.test' ), array_column( $this->listed( $filter( '=', 'x@example.test, y@example.test' ) ), 'to_email' ) );
		$this->assertSame( array(), $this->listed( $filter( '=', 'x@example.test,y@example.test' ) ) );
		$this->assertSame( array( 'p@example.test, q@example.test' ), array_column( $this->listed( $filter( '=', 'p@example.test, q@example.test' ) ), 'to_email' ) );
		$this->assertSame( array(), $this->listed( $filter( '=', 'p@example.test,q@example.test' ) ) );
		$this->assertSame( array( 'quote"100%@example.test' ), array_column( $this->listed( $filter( 'LIKE', 'e"100%' ) ), 'to_email' ) );
		$this->assertSame( array(), $this->listed( $filter( 'LIKE', 'e"1000' ) ) );
	}

	/**
	 * Values without spaces, commas, quotes, brackets or backslashes take the
	 * fast path (plain LIKE on the stored list); it must give the same rows as
	 * the list as shown, which keeps JSON escapes as stored (D40: a line
	 * break is compared as `\n`); the brackets and quotes of the stored list
	 * never match.
	 */
	public function test_fast_recipient_match_equals_the_shown_list(): void {
		wp_mail( "line\nbreak@example.test", 'Escaped', 'M' );
		wp_mail( array( 'one@gmail.test', 'two@example.test' ), 'Two', 'M' );
		wp_mail( '  three@gmail.test', 'Spaced', 'M' );

		$listed = function ( string $operator, string $value ): array {
			$data = $this->post_json(
				'/wml/v1/wml_logs',
				array(
					'pageIndex' => 0,
					'pageSize'  => 100,
					'filter'    => array(
						array(
							'key'      => 'to_email',
							'operator' => $operator,
							'value'    => $value,
						),
					),
				)
			)->get_data();
			$this->assertSame( count( $data['data'] ), (int) $data['totalRows'], 'The total follows the filter.' );

			return array_column( $data['data'], 'subject' );
		};
		$all    = array( 'Spaced', 'Two', 'Escaped' );
		$cases  = array(
			array( 'gmail.test', array( 'Spaced', 'Two' ) ),
			array( 'GMAIL.TEST', array( 'Spaced', 'Two' ) ),
			array( 'two@example.test', array( 'Two' ) ),
			array( 'three@', array( 'Spaced' ) ),
			array( 'break@example', array( 'Escaped' ) ),
			array( 'nbreak', array( 'Escaped' ) ),
			array( 'line', array( 'Escaped' ) ),
			array( '"', array() ),
			array( '[', array() ),
			array( 'test"]', array() ),
			// Fullwidth punctuation equals the stored delimiters under Unicode collations (PR #59 F1).
			array( '［', array() ),
			array( '＂', array() ),
			array( 'test＂］', array() ),
		);
		foreach ( $cases as $case ) {
			list( $value, $expected ) = $case;
			$this->assertSame( $expected, $listed( 'LIKE', $value ), "LIKE $value" );
			$this->assertSame( array_values( array_diff( $all, $expected ) ), $listed( 'NOT LIKE', $value ), "NOT LIKE $value" );
		}
	}

	/**
	 * Values with spaces and the "is" rule use a cheap check on the value's
	 * ASCII runs before the full comparison; results must equal the list as
	 * shown, including where the collation treats `ß` as `ss` for "is" but
	 * not for "contains" (beta.5 test report).
	 */
	public function test_prechecked_recipient_match_equals_the_shown_list(): void {
		wp_mail( 'Need help <help@example.test>', 'Help', 'M' );
		wp_mail( array( 'a@example.test', ' b@example.test' ), 'Pair', 'M' );
		wp_mail( 'straße@example.test', 'Eszett', 'M' );
		wp_mail( '  AI-Agent@Gmail.test ', 'Agent', 'M' );

		$listed = function ( string $operator, string $value ): array {
			$data = $this->post_json(
				'/wml/v1/wml_logs',
				array(
					'pageIndex' => 0,
					'pageSize'  => 100,
					'filter'    => array(
						array(
							'key'      => 'to_email',
							'operator' => $operator,
							'value'    => $value,
						),
					),
				)
			)->get_data();
			$this->assertSame( count( $data['data'] ), (int) $data['totalRows'], 'The total follows the filter.' );

			return array_column( $data['data'], 'subject' );
		};
		$all    = array( 'Agent', 'Eszett', 'Pair', 'Help' );
		$cases  = array(
			array( 'LIKE', 'Need help', array( 'Help' ) ),
			array( 'LIKE', 'need HELP <help@', array( 'Help' ) ),
			array( 'LIKE', 'test, b@', array( 'Pair' ) ),
			array( 'LIKE', 'test,b@', array() ),
			array( 'LIKE', 'help ', array( 'Help' ) ),
			array( 'LIKE', 'help>', array() ),
			array( '=', 'ai-agent@gmail.test', array( 'Agent' ) ),
			array( '=', 'a@example.test, b@example.test', array( 'Pair' ) ),
			array( '=', 'a@example.test', array() ),
			array( '=', 'Need help <help@example.test>', array( 'Help' ) ),
		);
		foreach ( $cases as $case ) {
			list( $operator, $value, $expected ) = $case;
			$this->assertSame( $expected, $listed( $operator, $value ), "$operator $value" );
			$negated = '=' === $operator ? '!=' : 'NOT LIKE';
			$this->assertSame( array_values( array_diff( $all, $expected ) ), $listed( $negated, $value ), "$negated $value" );
		}

		// "is" follows the collation as before; "contains" compares per character.
		global $wpdb;
		$table     = $wpdb->prefix . 'wml_emails';
		$collation = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, 'recipients' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable test database.
		$equal     = '1' === (string) $wpdb->get_var( "SELECT 'straße@example.test' COLLATE {$collation} = 'strasse@example.test'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Collation name from information_schema; disposable test database.
		$this->assertSame( $equal ? array( 'Eszett' ) : array(), $listed( '=', 'strasse@example.test' ) );
		$this->assertSame( array(), $listed( 'LIKE', 'strasse' ) );
	}

	/**
	 * D40 (round-0 F1): subject and body filters search the stored email, as
	 * sent; recipient filters search the list as v1 shows it, with spaces
	 * around each recipient ignored. Negated operators are the exact
	 * complement, and totals follow the filter.
	 */
	public function test_filters_follow_d40(): void {
		wp_mail( 'a@example.test, b@example.test', 'Hello <b>World</b>', '<p>Body <em>text</em></p>' );
		wp_mail( array( ' c@example.test ', '  d@example.test' ), 'Plain', 'Other' );
		wp_mail( array( 'e@example.test' ), 'Third', 'Third' );

		$query  = static fn( string $key, string $operator, string $value ): array => array(
			'filter' => array(
				array(
					'key'      => $key,
					'operator' => $operator,
					'value'    => $value,
				),
			),
		);
		$listed = function ( array $params ): array {
			$data = $this->post_json(
				'/wml/v1/wml_logs',
				array_merge(
					array(
						'pageIndex' => 0,
						'pageSize'  => 100,
					),
					$params
				)
			)->get_data();
			$this->assertSame( count( $data['data'] ), (int) $data['totalRows'], 'The total follows the filter.' );

			return array_column( $data['data'], 'subject' );
		};
		$all    = array( 'Third', 'Plain', 'Hello World' );
		$this->assertSame( $all, $listed( array() ) );

		$cases = array(
			// The stored subject and body, not the sanitized display.
			array( 'subject', 'LIKE', '<b>World', array( 'Hello World' ) ),
			array( 'subject', 'LIKE', 'Hello World', array() ),
			array( 'subject', '=', 'Hello <b>World</b>', array( 'Hello World' ) ),
			array( 'subject', '=', 'Hello World', array() ),
			array( 'message', 'LIKE', '<em>text', array( 'Hello World' ) ),
			array( 'message', 'LIKE', 'Body text', array() ),
			// Recipients as shown: joined with ", ", spaces around each ignored.
			array( 'to_email', '=', 'a@example.test, b@example.test', array( 'Hello World' ) ),
			array( 'to_email', '=', 'c@example.test, d@example.test', array( 'Plain' ) ),
			array( 'to_email', 'LIKE', 'a@example.test, b@ex', array( 'Hello World' ) ),
			array( 'to_email', 'LIKE', 'test, d@', array( 'Plain' ) ),
			array( 'to_email', 'LIKE', 'c@example.test,', array( 'Plain' ) ),
			array( 'to_email', 'LIKE', ' c@example', array() ),
			array( 'to_email', '=', 'e@example.test', array( 'Third' ) ),
		);
		foreach ( $cases as $case ) {
			list( $key, $operator, $value, $expected ) = $case;
			$this->assertSame( $expected, $listed( $query( $key, $operator, $value ) ), "$key $operator $value" );
			$negated = '=' === $operator ? '!=' : 'NOT LIKE';
			$this->assertSame( array_values( array_diff( $all, $expected ) ), $listed( $query( $key, $negated, $value ) ), "$key $negated $value" );
		}

		$this->assertSame( array( 'Third' ), array_column( $this->listed( array( 'pageSize' => 1 ) + $query( 'to_email', 'NOT LIKE', ', ' ) ), 'subject' ) );
	}

	/**
	 * Round-1 F1: spaces inside a recipient, including next to escaped quotes
	 * in display names, are kept; only the edges of each recipient are
	 * trimmed. Negated operators are the exact complement, and totals follow.
	 */
	public function test_quoted_recipients_follow_d40(): void {
		wp_mail( array( '"Alice Example" <alice@example.test>', ' "Bob  B" <bob@example.test>  ' ), 'Quoted', 'M' );
		wp_mail( 'odd\\ " name <odd@example.test>', 'Odd', 'M' );
		wp_mail( 'plain@example.test', 'Plain', 'M' );

		$listed = function ( string $operator, string $value ): array {
			$data = $this->post_json(
				'/wml/v1/wml_logs',
				array(
					'pageIndex' => 0,
					'pageSize'  => 100,
					'filter'    => array(
						array(
							'key'      => 'to_email',
							'operator' => $operator,
							'value'    => $value,
						),
					),
				)
			)->get_data();
			$this->assertSame( count( $data['data'] ), (int) $data['totalRows'], 'The total follows the filter.' );

			return array_column( $data['data'], 'subject' );
		};
		$all    = array( 'Plain', 'Odd', 'Quoted' );
		$this->assertSame( '"Alice Example" <alice@example.test>, "Bob  B" <bob@example.test>', $this->listed()[2]['to_email'] );

		$cases = array(
			array( '=', '"Alice Example" <alice@example.test>, "Bob  B" <bob@example.test>', array( 'Quoted' ) ),
			array( 'LIKE', 'Example" <alice', array( 'Quoted' ) ),
			array( 'LIKE', '"Bob  B" <bob', array( 'Quoted' ) ),
			array( 'LIKE', 'example.test>, "Bob', array( 'Quoted' ) ),
			array( 'LIKE', 'Example"<alice', array() ),
			array( '=', 'odd\\ " name <odd@example.test>', array( 'Odd' ) ),
			array( 'LIKE', '\\ " name', array( 'Odd' ) ),
			array( 'LIKE', '\\" name', array() ),
			array( 'LIKE', '%', array() ),
			array( 'LIKE', '_lain', array() ),
		);
		foreach ( $cases as $case ) {
			list( $operator, $value, $expected ) = $case;
			$this->assertSame( $expected, $listed( $operator, $value ), "$operator $value" );
			$negated = '=' === $operator ? '!=' : 'NOT LIKE';
			$this->assertSame( array_values( array_diff( $all, $expected ) ), $listed( $negated, $value ), "$negated $value" );
		}
	}

	/**
	 * Capture time is stored in UTC; v1 shows it, and filters the date range,
	 * in the site's time zone as v1.1.6 did with its local sent_date.
	 */
	public function test_time_is_utc_and_shown_in_site_time(): void {
		$original = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Kolkata' );
		try {
			wp_mail( 'one@example.test', 'Now', 'M' );
			$created = (string) $this->stored()[0]['created_gmt'];
			$this->assertEqualsWithDelta( time(), (int) strtotime( $created . ' UTC' ), 5 );
			// Explicit site-local dates: v1's default window ends on the UTC date
			// (as v1.1.6), which excludes this email just after local midnight.
			$today = get_date_from_gmt( $created, 'Y-m-d' );
			$item  = $this->listed(
				array(
					'startDate' => $today,
					'endDate'   => $today,
				)
			)[0];
			$this->assertSame( get_date_from_gmt( $created, 'Y/m/d H:i:s' ), $item['sent_date'] );
			$this->assertSame( 19800, (int) strtotime( str_replace( '/', '-', $item['sent_date'] ) . ' UTC' ) - (int) strtotime( $created . ' UTC' ) );

			$early  = $this->insert_row(
				array(
					'subject'   => 'Early',
					'sent_date' => '2026-03-10 01:30:00',
				)
			);
			$stored = $this->stored();
			$this->assertSame( '2026-03-09 20:00:00', end( $stored )['created_gmt'] );
			$day = static fn( string $date ): array => array(
				'startDate' => $date,
				'endDate'   => $date,
			);
			$this->assertSame( array( (string) $early ), array_column( $this->listed( $day( '2026-03-10' ) ), 'id' ) );
			$this->assertSame( array(), $this->listed( $day( '2026-03-09' ) ) );
		} finally {
			update_option( 'timezone_string', $original );
		}
	}

	/**
	 * An attachment outside uploads is stored exactly; v1 cannot name it, so
	 * it is not listed and the email is refused for replay.
	 */
	public function test_attachment_outside_uploads_is_stored_exactly(): void {
		wp_mail( 'one@example.test', 'S', 'M', '', array( '/tmp/generated/invoice.pdf' ) );

		$row = $this->stored()[0];
		$this->assertSame(
			array(
				array(
					'path' => '/tmp/generated/invoice.pdf',
					'name' => null,
				),
			),
			self::decoded( $row, 'attachments' )
		);
		$item = $this->listed()[0];
		$this->assertSame( 'true', $item['attachments'] );
		$this->assertSame( '', $item['files'] );
		$this->assertArrayNotHasKey( 'dataFile', $item );
		$this->assertSame(
			'File not found',
			$this->post_form(
				'/wml/v1/wml_logs/send_mail',
				array(
					'id'       => $item['id'],
					'type'     => 'resend',
					'to_email' => 'again@example.test',
				)
			)->get_data()
		);
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Array headers are stored and shown, not lost.
	 */
	public function test_array_headers_are_stored(): void {
		wp_mail( 'one@example.test', 'S', 'M', array( 'Cc: two@example.test', 'X-A: 1' ) );

		$this->assertSame( array( 'Cc: two@example.test', 'X-A: 1' ), self::decoded( $this->stored()[0], 'headers' ) );
		$this->assertSame( "Cc: two@example.test\r\nX-A: 1", $this->listed()[0]['headers'] );
	}

	/**
	 * Subjects and recipient lists past the old column sizes are stored in full and listed.
	 */
	public function test_long_values_are_stored_in_full(): void {
		$to = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$to[] = "recipient{$i}@example.test";
		}
		$subject = str_repeat( 'S', 251 );

		$this->assertTrue( wp_mail( $to, $subject, 'M' ) );

		$this->assertCount( 1, $this->sent );
		$this->assertSame( $subject, $this->stored()[0]['subject'] );
		$item = $this->listed()[0];
		$this->assertSame( $subject, $item['subject'] );
		$this->assertSame( implode( ', ', $to ), $item['to_email'] );
		$this->assertSame( array(), $this->omission_counts() );
	}

	/**
	 * The review-reminder counter is incremented once per stored email, never
	 * for an email that could not be stored.
	 */
	public function test_review_reminder_counts_stored_emails(): void {
		$class = 'WPVibes\\WPMailLog\\Vendor\\WPVibes\\ReviewReminder\\ReviewReminder';
		if ( ! class_exists( $class, false ) ) {
			require_once dirname( __DIR__ ) . '/Parity/Fixtures/ReviewReminderDouble.php';
		}
		\WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::$increments = array();

		$this->assertTrue( wp_mail( 'one@example.test', 'Stored', 'M' ) );
		$table = $this->runtime->table();
		$break = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO `' . $table . '`' ) ? 'INSERT INTO `wml_missing_table` VALUES (1)' : $query;
		add_filter( 'query', $break );
		try {
			$this->assertTrue( wp_mail( 'one@example.test', 'Refused', 'M' ) );
		} finally {
			remove_filter( 'query', $break );
		}

		$this->assertSame( array( array( 'wp-mail-log', 'emails_logged' ) ), \WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::$increments );
		$this->assertSame( array( Omission::INSERT_FAILED => 1 ), $this->omission_counts() );
		$this->assertCount( 1, $this->stored() );
	}

	/**
	 * Capture runs after every lower-priority wp_mail callback (priority
	 * PHP_INT_MAX instead of 10), through the runtime's normal bootstrap.
	 */
	public function test_capture_runs_last(): void {
		$this->runtime->boot_admin();
		$counts = array();
		foreach ( array( 9, 11, PHP_INT_MAX - 1 ) as $priority ) {
			add_filter(
				'wp_mail',
				function ( array $atts ) use ( &$counts, $priority ): array {
					$counts[ $priority ] = count( $this->stored() );
					return $atts;
				},
				$priority
			);
		}

		$this->assertTrue( wp_mail( 'one@example.test', 'S', 'M' ) );

		$this->assertSame(
			array(
				9               => 0,
				11              => 0,
				PHP_INT_MAX - 1 => 0,
			),
			$counts
		);
		$this->assertCount( 1, $this->stored() );
	}
}
