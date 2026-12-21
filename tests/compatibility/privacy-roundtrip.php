<?php
/**
 * Run only with WP-CLI on a disposable synthetic WordPress installation.
 * Usage: WML_PRIVACY_ACTION=seed|check WML_PRIVACY_RUNTIME=candidate|beta3 WML_PRIVACY_SNAPSHOT=/tmp/file wp eval-file tests/compatibility/privacy-roundtrip.php
 *
 * Phase 2 checkpoint 2E (D53), plan review F2: emails logged without content,
 * by the "Log message content" switch and by a rule, stay refused for resend
 * and forward through wml/v1 and wml/v2 on this version, after a downgrade to
 * 2.0.0-beta.3 and after the re-upgrade; a genuinely empty email stays
 * resendable; the rows and the settings are never changed by either version.
 * No mail leaves the site: the job's must-use plugin short-circuits
 * pre_wp_mail, after capture has run on the wp_mail filter.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WML_DISPOSABLE_TEST' ) ) {
	throw new RuntimeException( 'This fixture requires an explicitly designated disposable WordPress site.' );
}

global $wpdb;
$wml_table   = $wpdb->prefix . 'wml_emails';
$wml_action  = getenv( 'WML_PRIVACY_ACTION' );
$wml_path    = getenv( 'WML_PRIVACY_SNAPSHOT' );
$wml_runtime = getenv( 'WML_PRIVACY_RUNTIME' );
$wml_marker  = '{"wml_not_logged":"privacy"}';
$wml_offset  = 2147483648; // V1Id::OFFSET in both versions (D37).

function wml_privacy_assert( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( $message );
	}
}

wml_privacy_assert( is_string( $wml_path ) && '' !== $wml_path && is_dir( dirname( $wml_path ) ), 'Snapshot path missing.' );
wml_privacy_assert( in_array( $wml_runtime, array( 'candidate', 'beta3' ), true ), 'Set WML_PRIVACY_RUNTIME to candidate or beta3.' );

$admins = get_users(
	array(
		'role'   => 'administrator',
		'fields' => 'ID',
		'number' => 1,
	)
);
wml_privacy_assert( array() !== $admins, 'No administrator.' );
wp_set_current_user( (int) $admins[0] );
rest_get_server();

function wml_privacy_rest( $method, $route, $body = array(), $form = false ) {
	$request = new WP_REST_Request( $method, $route );
	if ( $form ) {
		$request->set_body_params( $body );
	} elseif ( array() !== $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
	}

	return rest_do_request( $request );
}

function wml_privacy_row( $table, $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email_id = %d', $table, $id ), ARRAY_A );
	wml_privacy_assert( is_array( $row ), "Email {$id} is missing." );

	return $row;
}

function wml_privacy_count( $table ) {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
}

function wml_privacy_settings() {
	global $wpdb;

	return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'wml_settings' ) );
}

if ( 'seed' === $wml_action ) {
	wml_privacy_assert( 'candidate' === $wml_runtime, 'Seed on the candidate.' );
	$file = wp_upload_dir()['basedir'] . '/wml-privacy-proof.txt';
	wml_privacy_assert( false !== file_put_contents( $file, 'synthetic' ), 'Cannot write the synthetic attachment.' );
	$last = static function () use ( $wml_table ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(email_id) FROM %i', $wml_table ) );
	};

	$saved = wml_privacy_rest(
		'POST',
		'/wml/v2/settings/privacy',
		array(
			'log_content' => false,
			'rules'       => array(),
		)
	);
	wml_privacy_assert( 200 === $saved->get_status(), 'Switch not saved.' );
	wml_privacy_assert( true === wp_mail( 'switch@example.test', 'Switch case', 'Secret body A', array( 'X-Secret-Header: hdr-A' ), array( $file ) ), 'Switch email not sent.' );
	$switch_id = $last();

	$saved = wml_privacy_rest(
		'POST',
		'/wml/v2/settings/privacy',
		array(
			'log_content' => true,
			'rules'       => array(
				array(
					'field'  => 'subject',
					'value'  => 'rulecase',
					'action' => 'no_content',
				),
			),
		)
	);
	wml_privacy_assert( 200 === $saved->get_status(), 'Rule not saved.' );
	wml_privacy_assert( true === wp_mail( 'rule@example.test', 'The rulecase email', 'Secret body B', array( 'X-Secret-Header: hdr-B' ), array( $file ) ), 'Rule email not sent.' );
	$rule_id = $last();

	wml_privacy_assert( true === wp_mail( 'empty@example.test', 'Empty control', '' ), 'Control email not sent.' );
	$empty_id = $last();

	wml_privacy_assert( count( array_unique( array( $switch_id, $rule_id, $empty_id ) ) ) === 3, 'Three emails expected.' );
	$snapshot = array(
		'ids'      => array(
			'switch' => $switch_id,
			'rule'   => $rule_id,
			'empty'  => $empty_id,
		),
		'rows'     => array(),
		'settings' => wml_privacy_settings(),
		'file'     => $file,
	);
	foreach ( $snapshot['ids'] as $key => $id ) {
		$snapshot['rows'][ $key ] = wml_privacy_row( $wml_table, $id );
	}
	foreach ( array( 'switch', 'rule' ) as $key ) {
		$row = $snapshot['rows'][ $key ];
		wml_privacy_assert( '' === $row['message'], "{$key}: message stored." );
		foreach ( array( 'headers', 'attachments', 'embeds' ) as $column ) {
			wml_privacy_assert( $wml_marker === $row[ $column ], "{$key}: {$column} is not the privacy marker." );
		}
		$text = implode( "\n", $row );
		foreach ( array( 'Secret body', 'hdr-', 'X-Secret-Header', 'wml-privacy-proof', $file ) as $needle ) {
			wml_privacy_assert( false === strpos( $text, $needle ), "{$key}: original content \"{$needle}\" stored." );
		}
	}
	$empty = $snapshot['rows']['empty'];
	wml_privacy_assert( '' === $empty['message'] && '[]' === $empty['headers'] && '[]' === $empty['attachments'] && '[]' === $empty['embeds'], 'The control email is not a plain empty email.' );
	wml_privacy_assert( false !== file_put_contents( $wml_path, wp_json_encode( $snapshot ) ), 'Cannot write snapshot.' );
	WP_CLI::success( 'Seeded switch, rule and empty emails.' );
	return;
}

wml_privacy_assert( 'check' === $wml_action, 'Set WML_PRIVACY_ACTION to seed or check.' );
$snapshot = json_decode( (string) file_get_contents( $wml_path ), true );
wml_privacy_assert( is_array( $snapshot ), 'Snapshot unreadable.' );

foreach ( $snapshot['ids'] as $key => $id ) {
	wml_privacy_assert( wml_privacy_row( $wml_table, $id ) === $snapshot['rows'][ $key ], "{$wml_runtime}: {$key} email row changed." );
}
wml_privacy_assert( wml_privacy_settings() === $snapshot['settings'], "{$wml_runtime}: wml_settings changed." );

$listed = wml_privacy_rest( 'GET', '/wml/v2/logs' );
wml_privacy_assert( 200 === $listed->get_status(), "{$wml_runtime}: the list failed." );

foreach ( array( 'switch', 'rule' ) as $key ) {
	$id     = $snapshot['ids'][ $key ];
	$before = wml_privacy_count( $wml_table );
	$detail = wml_privacy_rest( 'GET', "/wml/v2/logs/{$id}" );
	wml_privacy_assert( 200 === $detail->get_status() && false === $detail->get_data()['intact'], "{$wml_runtime}: {$key} is not shown as incomplete." );
	if ( 'candidate' === $wml_runtime ) {
		wml_privacy_assert( 'privacy' === $detail->get_data()['content_not_logged'], "{$key}: no privacy mark." );
	}
	$attempts = array(
		'v2 resend'  => wml_privacy_rest( 'POST', "/wml/v2/logs/{$id}/resend", array( 'recipients' => array( "{$key}@example.test" ) ) ),
		'v2 forward' => wml_privacy_rest( 'POST', "/wml/v2/logs/{$id}/forward", array( 'to' => 'forward@example.test' ) ),
		'v1 resend'  => wml_privacy_rest(
			'POST',
			'/wml/v1/wml_logs/send_mail',
			array(
				'id'       => (string) ( $id + $wml_offset ),
				'type'     => 'resend',
				'to_email' => "{$key}@example.test",
			),
			true
		),
		'v1 forward' => wml_privacy_rest(
			'POST',
			'/wml/v1/wml_logs/send_mail',
			array(
				'id'       => (string) ( $id + $wml_offset ),
				'type'     => 'forward',
				'to_email' => 'forward@example.test',
			),
			true
		),
	);
	foreach ( $attempts as $label => $response ) {
		wml_privacy_assert( 409 === $response->get_status(), "{$wml_runtime}: {$label} of {$key} was not refused (" . $response->get_status() . ').' );
	}
	wml_privacy_assert( wml_privacy_count( $wml_table ) === $before, "{$wml_runtime}: a refused replay of {$key} sent an email." );
}

$empty  = $snapshot['ids']['empty'];
$resent = wml_privacy_rest( 'POST', "/wml/v2/logs/{$empty}/resend", array( 'recipients' => array( 'empty@example.test' ) ) );
wml_privacy_assert( 200 === $resent->get_status() && true === $resent->get_data()['sent'], "{$wml_runtime}: the empty control email could not be resent." );

WP_CLI::success( "{$wml_runtime}: privacy rows refused for replay, unchanged; empty control resendable." );
