<?php
/**
 * Run only with WP-CLI on a disposable synthetic WordPress installation.
 * Usage: WML_COMPAT_ACTION=seed|check|capture WML_COMPAT_RUNTIME=legacy|candidate WML_COMPAT_SNAPSHOT=/tmp/file wp eval-file tests/compatibility/baseline.php
 *
 * WML_COMPAT_RUNTIME names the version installed: v1.1.6 ("legacy") logs into
 * {prefix}wml_entries; the 2.0 candidate (1F cutover) logs into
 * {prefix}wml_emails and never writes the old table (D34, D35).
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WML_DISPOSABLE_TEST' ) ) {
	throw new RuntimeException( 'This fixture requires an explicitly designated disposable WordPress site.' );
}

global $wpdb;
$table = $wpdb->prefix . 'wml_entries';
$emails_table = $wpdb->prefix . 'wml_emails';
$action = getenv( 'WML_COMPAT_ACTION' );
$path = getenv( 'WML_COMPAT_SNAPSHOT' );
$runtime = getenv( 'WML_COMPAT_RUNTIME' );

function wml_compat_assert( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( $message );
	}
}

wml_compat_assert( is_string( $path ) && '' !== $path && is_dir( dirname( $path ) ), 'Snapshot path missing.' );
wml_compat_assert( in_array( $runtime, array( 'legacy', 'candidate' ), true ), 'Set WML_COMPAT_RUNTIME to legacy or candidate.' );

function wml_compat_state( $table, $emails_table ) {
	return array(
		'legacy' => wml_compat_legacy_state( $table ),
		'emails' => wml_compat_emails_state( $emails_table ),
	);
}

/**
 * The new table's rows and DDL, or null before the candidate has created it.
 */
function wml_compat_emails_state( $emails_table ) {
	global $wpdb;
	if ( $emails_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $emails_table ) ) ) {
		return null;
	}
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY email_id ASC', $emails_table ), ARRAY_A );
	$schema = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $emails_table ), ARRAY_N );
	wml_compat_assert( is_array( $rows ) && isset( $schema[1] ), 'New email table unreadable.' );
	return array(
		'rows' => $rows,
		'schema' => preg_replace( '/ AUTO_INCREMENT=\d+/', '', $schema[1] ),
	);
}

function wml_compat_legacy_state( $table ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $table ), ARRAY_A );
	$schema = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
	wml_compat_assert( is_array( $rows ) && isset( $schema[1] ), 'Legacy table unavailable.' );
	return array(
		'rows' => $rows,
		// AUTO_INCREMENT advances legitimately on new captures; all other DDL must match.
		'schema' => preg_replace( '/ AUTO_INCREMENT=\d+/', '', $schema[1] ),
		'db_version' => get_option( 'wml_db_version' ),
		'settings' => get_option( 'wpv_wml_settings' ),
	);
}

function wml_compat_save( $path, $state ) {
	$json = wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	wml_compat_assert( is_string( $json ) && false !== file_put_contents( $path, $json ), 'Cannot write snapshot.' );
}

if ( 'seed' === $action ) {
	wml_compat_assert( '1.1' === get_option( 'wml_db_version' ), 'Unexpected legacy DB version.' );
	$fixture = array(
		array( 'id' => 10001, 'to_email' => 'first@example.test', 'subject' => 'Historical order #42', 'message' => '<p>Original café &amp; content</p>', 'headers' => "Content-Type: text/html\r\nX-Synthetic: legacy", 'attachments' => 'true', 'sent_date' => '2024-01-02 13:30:00', 'captured_gmt' => '2024-01-02 08:00:00', 'attachments_file' => '/uploads/2024/01/sample.pdf' ),
		array( 'id' => 10002, 'to_email' => 'second@example.test, third@example.test', 'subject' => 'Historical plain text', 'message' => "Original\nLine 2", 'headers' => '', 'attachments' => 'false', 'sent_date' => '2024-02-03 10:15:00', 'captured_gmt' => '2024-02-03 04:45:00', 'attachments_file' => '' ),
	);
	foreach ( $fixture as $row ) {
		wml_compat_assert( 1 === $wpdb->insert( $table, $row ), 'Could not seed synthetic historical record.' );
	}
	// The historical setting is deliberately true, even though cleanup was dormant.
	update_option( 'wpv_wml_settings', array( 'deleteLogs' => true, 'deleteDays' => 7 ) );
	wml_compat_assert( 'legacy' === $runtime, 'Seed with v1.1.6 installed.' );
	wml_compat_save( $path, wml_compat_state( $table, $emails_table ) );
	WP_CLI::success( 'Synthetic v1.1.6 baseline recorded.' );
	return;
}

$state = wml_compat_state( $table, $emails_table );
$expected = json_decode( file_get_contents( $path ), true );
wml_compat_assert( is_array( $expected ) && isset( $expected['legacy']['rows'] ), 'Invalid previous snapshot.' );
wml_compat_assert( $state['legacy'] === $expected['legacy'], 'Old log rows, schema or settings changed unexpectedly.' );
if ( null === $expected['emails'] ) {
	// The candidate creates the new table when it is first loaded (activation or init).
	wml_compat_assert( 'candidate' === $runtime || null === $state['emails'], 'v1.1.6 created the new email table.' );
	wml_compat_assert( 'legacy' === $runtime || ( null !== $state['emails'] && array() === $state['emails']['rows'] ), 'The candidate did not create an empty new email table.' );
} else {
	wml_compat_assert( $state['emails'] === $expected['emails'], 'New email rows or schema changed unexpectedly.' );
}

if ( 'check' === $action ) {
	// Exercise the existing contract on each version without browser credentials.
	$admin = get_user_by( 'login', 'admin' );
	wml_compat_assert( false !== $admin, 'Fixture admin missing.' );
	wp_set_current_user( $admin->ID );
	$request = new WP_REST_Request( 'POST', '/wml/v1/wml_logs' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( array(
		'startDate' => '2020-01-01',
		'endDate' => '2099-12-31',
		'pageSize' => 20,
		'pageIndex' => 0,
		'filter' => array(),
	) ) );
	$response = rest_do_request( $request );
	$data = $response->get_data();
	wml_compat_assert( 200 === $response->get_status() && isset( $data['data'], $data['totalRows'], $data['columns'] ), 'Legacy list contract failed.' );
	// v1.1.6 lists the old table; the candidate's v1 lists the new table (D37).
	$listed = 'legacy' === $runtime ? $state['legacy']['rows'] : $state['emails']['rows'];
	wml_compat_assert( count( $listed ) === (int) $data['totalRows'], 'v1 list count differs from actual records.' );
	if ( 'candidate' === $runtime ) {
		// The v2 list shows new emails, then old ones not yet copied (D35).
		$v2 = rest_do_request( new WP_REST_Request( 'GET', '/wml/v2/logs' ) );
		$v2_data = $v2->get_data();
		wml_compat_assert( 200 === $v2->get_status() && isset( $v2_data['total'] ), 'v2 list failed.' );
		wml_compat_assert( count( $state['emails']['rows'] ) + count( $state['legacy']['rows'] ) === (int) $v2_data['total'], 'v2 list count differs from new plus old records.' );
	}
	wp_set_current_user( 0 );
	$denied_request = new WP_REST_Request( 'POST', '/wml/v1/wml_logs' );
	$denied = rest_do_request( $denied_request );
	wml_compat_assert( in_array( $denied->get_status(), array( 401, 403 ), true ), 'Legacy list exposed to unauthorized user.' );
	if ( 'candidate' === $runtime ) {
		$v2_denied = rest_do_request( new WP_REST_Request( 'GET', '/wml/v2/logs' ) );
		wml_compat_assert( in_array( $v2_denied->get_status(), array( 401, 403 ), true ), 'v2 list exposed to unauthorized user.' );
	}
	WP_CLI::success( 'Snapshots and list contracts preserved (' . $runtime . ').' );
	return;
}

if ( 'capture' === $action ) {
	$subject = 'Synthetic capture ' . $runtime . ' ' . count( $state['legacy']['rows'] ) . '-' . count( (array) ( $state['emails']['rows'] ?? array() ) );
	$seen = false;
	$mock = static function ( $pre, $atts ) use ( &$seen, $subject ) {
		wml_compat_assert( 'capture@example.test' === $atts['to'] && $subject === $atts['subject'] && 'Synthetic body' === $atts['message'], 'Mail arguments changed by plugin.' );
		$seen = true;
		return true; // Never call PHPMailer or a real outbound transport.
	};
	add_filter( 'pre_wp_mail', $mock, PHP_INT_MAX, 2 );
	$result = wp_mail( 'capture@example.test', $subject, 'Synthetic body' );
	remove_filter( 'pre_wp_mail', $mock, PHP_INT_MAX );
	wml_compat_assert( true === $result && $seen, 'Fake mail result was not preserved.' );
	$after = wml_compat_state( $table, $emails_table );
	// Exactly one record, in the table of the installed version; the other table is untouched.
	$logged = 'legacy' === $runtime ? 'legacy' : 'emails';
	$other = 'legacy' === $runtime ? 'emails' : 'legacy';
	wml_compat_assert( $after[ $other ] === $state[ $other ], 'Capture changed the ' . $other . ' table.' );
	wml_compat_assert( count( $state[ $logged ]['rows'] ) + 1 === count( $after[ $logged ]['rows'] ), 'Expected exactly one newly logged record.' );
	$new = end( $after[ $logged ]['rows'] );
	$recipient = 'legacy' === $runtime ? $new['to_email'] : $new['recipients'];
	wml_compat_assert( $subject === $new['subject'] && false !== strpos( $recipient, 'capture@example.test' ), 'New record not found.' );
	$originals = $after[ $logged ];
	array_pop( $originals['rows'] );
	wml_compat_assert( $originals === $state[ $logged ], 'Existing records or schema changed during capture.' );
	wml_compat_save( $path, $after );
	WP_CLI::success( 'Fake mail captured once without changing past records.' );
	return;
}

WP_CLI::error( 'Unknown compatibility action.' );
