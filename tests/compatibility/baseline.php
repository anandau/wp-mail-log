<?php
/**
 * Run only with WP-CLI on a disposable synthetic WordPress installation.
 * Usage: WML_COMPAT_ACTION=seed|check|capture WML_COMPAT_SNAPSHOT=/tmp/file wp eval-file tests/compatibility/baseline.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WML_DISPOSABLE_TEST' ) ) {
	throw new RuntimeException( 'This fixture requires an explicitly designated disposable WordPress site.' );
}

global $wpdb;
$table = $wpdb->prefix . 'wml_entries';
$action = getenv( 'WML_COMPAT_ACTION' );
$path = getenv( 'WML_COMPAT_SNAPSHOT' );

function wml_compat_assert( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( $message );
	}
}

wml_compat_assert( is_string( $path ) && '' !== $path && is_dir( dirname( $path ) ), 'Snapshot path missing.' );

function wml_compat_state( $table ) {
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
	wml_compat_save( $path, wml_compat_state( $table ) );
	WP_CLI::success( 'Synthetic v1.1.6 baseline recorded.' );
	return;
}

$state = wml_compat_state( $table );
$expected = json_decode( file_get_contents( $path ), true );
wml_compat_assert( is_array( $expected ) && isset( $expected['rows'] ), 'Invalid previous snapshot.' );
wml_compat_assert( $state === $expected, 'Legacy rows, schema or settings changed unexpectedly.' );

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
	wml_compat_assert( count( $state['rows'] ) === (int) $data['totalRows'], 'Legacy list count differs from actual records.' );
	wp_set_current_user( 0 );
	$denied_request = new WP_REST_Request( 'POST', '/wml/v1/wml_logs' );
	$denied = rest_do_request( $denied_request );
	wml_compat_assert( in_array( $denied->get_status(), array( 401, 403 ), true ), 'Legacy list exposed to unauthorized user.' );
	WP_CLI::success( 'Legacy snapshot and list contract preserved.' );
	return;
}

if ( 'capture' === $action ) {
	$subject = 'Synthetic capture ' . count( $state['rows'] );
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
	$after = wml_compat_state( $table );
	wml_compat_assert( count( $state['rows'] ) + 1 === count( $after['rows'] ), 'Expected exactly one newly logged record.' );
	$new = end( $after['rows'] );
	wml_compat_assert( $subject === $new['subject'] && 'capture@example.test' === $new['to_email'], 'New record not found.' );
	$originals = $after;
	array_pop( $originals['rows'] );
	wml_compat_assert( $originals === $state, 'Existing records/schema/settings changed during capture.' );
	wml_compat_save( $path, $after );
	WP_CLI::success( 'Fake mail captured once without changing past records.' );
	return;
}

WP_CLI::error( 'Unknown compatibility action.' );
