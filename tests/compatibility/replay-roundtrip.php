<?php
/**
 * Run only with WP-CLI on a disposable synthetic WordPress installation.
 * Usage: WML_REPLAY_ACTION=seed|beta3|check WML_REPLAY_SNAPSHOT=/tmp/file wp eval-file tests/compatibility/replay-roundtrip.php
 *
 * Phase 2 checkpoint 2F (D56), plan "Tests and gates": resend history across
 * a downgrade to 2.0.0-beta.3 and the re-upgrade.
 * - seed (this version): A is resent as B and C as D; the history links both.
 * - beta3: the history table and its rows are left alone; beta.3 deletes B,
 *   C and D through its own wml/v2 delete route, which does not know history.
 * - check (this version again): A's history shows its resend as "deleted",
 *   with no link; the hourly maintenance removes C → D, whose two ends are
 *   gone, and keeps A → B; deleting A through this version removes its row.
 * At every step `wpv_wml_settings`, `wml_settings` and the old table are
 * unchanged. No mail leaves the site: the job's must-use plugin
 * short-circuits pre_wp_mail, after capture has run on the wp_mail filter.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'WML_DISPOSABLE_TEST' ) ) {
	throw new RuntimeException( 'This fixture requires an explicitly designated disposable WordPress site.' );
}

global $wpdb;
$wml_emails  = $wpdb->prefix . 'wml_emails';
$wml_replays = $wpdb->prefix . 'wml_replays';
$wml_action  = getenv( 'WML_REPLAY_ACTION' );
$wml_path    = getenv( 'WML_REPLAY_SNAPSHOT' );

function wml_replay_assert( $condition, $message ) {
	if ( ! $condition ) {
		WP_CLI::error( $message );
	}
}

wml_replay_assert( is_string( $wml_path ) && '' !== $wml_path && is_dir( dirname( $wml_path ) ), 'Snapshot path missing.' );

$admins = get_users(
	array(
		'role'   => 'administrator',
		'fields' => 'ID',
		'number' => 1,
	)
);
wml_replay_assert( array() !== $admins, 'No administrator.' );
wp_set_current_user( (int) $admins[0] );
rest_get_server();

function wml_replay_rest( $method, $route, $body = array() ) {
	$request = new WP_REST_Request( $method, $route );
	if ( array() !== $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
	}

	return rest_do_request( $request );
}

function wml_replay_rows( $table ) {
	global $wpdb;

	return $wpdb->get_results( $wpdb->prepare( 'SELECT original_uuid, new_uuid, kind FROM %i ORDER BY replay_id', $table ), ARRAY_A );
}

/*
 * What Phase 2 must not change: the 1.1.6 settings, Phase 2 settings and
 * the old table's rows (null when that table does not exist).
 */
function wml_replay_unowned() {
	global $wpdb;
	$old    = $wpdb->prefix . 'wml_entries';
	$exists = $old === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) );

	return array(
		'wpv_wml_settings' => $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'wpv_wml_settings' ) ),
		'wml_settings'     => $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'wml_settings' ) ),
		'old_table'        => $exists ? md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $old ), ARRAY_A ) ) ) : null,
	);
}

function wml_replay_send( $subject ) {
	global $wpdb;
	wml_replay_assert( true === wp_mail( 'history@example.test', $subject, 'Synthetic body' ), "{$subject} not sent." );

	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(email_id) FROM %i', $wpdb->prefix . 'wml_emails' ) );
}

function wml_replay_uuid( $id ) {
	global $wpdb;

	return $wpdb->get_var( $wpdb->prepare( 'SELECT attempt_uuid FROM %i WHERE email_id = %d', $wpdb->prefix . 'wml_emails', $id ) );
}

if ( 'seed' === $wml_action ) {
	wml_replay_assert( $wml_replays === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wml_replays ) ), 'The history table was not created.' );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wml_replays ) );
	$ids = array();
	foreach ( array( 'a' => 'History A', 'c' => 'History C' ) as $key => $subject ) {
		$ids[ $key ] = wml_replay_send( $subject );
		$resent      = wml_replay_rest( 'POST', "/wml/v2/logs/{$ids[ $key ]}/resend", array( 'recipients' => array( 'history@example.test' ) ) );
		wml_replay_assert( 200 === $resent->get_status(), 'Resend refused: ' . wp_json_encode( $resent->get_data() ) );
		$ids[ 'a' === $key ? 'b' : 'd' ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(email_id) FROM %i', $wml_emails ) );
	}
	$uuids = array_map( 'wml_replay_uuid', $ids );
	$rows  = wml_replay_rows( $wml_replays );
	wml_replay_assert(
		array(
			array(
				'original_uuid' => $uuids['a'],
				'new_uuid'      => $uuids['b'],
				'kind'          => 'resend',
			),
			array(
				'original_uuid' => $uuids['c'],
				'new_uuid'      => $uuids['d'],
				'kind'          => 'resend',
			),
		) === $rows,
		'History not recorded as expected: ' . wp_json_encode( $rows )
	);
	$history = wml_replay_rest( 'GET', "/wml/v2/logs/{$ids['a']}" )->get_data()['history'] ?? null;
	wml_replay_assert( 'linked' === ( $history['replays'][0]['state'] ?? null ) && $ids['b'] === ( $history['replays'][0]['id'] ?? null ), 'A does not link to B.' );
	file_put_contents(
		$wml_path,
		wp_json_encode(
			array(
				'ids'     => $ids,
				'rows'    => $rows,
				'unowned' => wml_replay_unowned(),
			)
		)
	);
	WP_CLI::success( 'Seeded resend history.' );
	return;
}

$snapshot = json_decode( (string) file_get_contents( $wml_path ), true );
wml_replay_assert( is_array( $snapshot ), 'Snapshot unreadable.' );
$ids = $snapshot['ids'];
wml_replay_assert( $snapshot['unowned'] === wml_replay_unowned(), 'Settings or the old table changed.' );

if ( 'beta3' === $wml_action ) {
	wml_replay_assert( $snapshot['rows'] === wml_replay_rows( $wml_replays ), 'beta.3 changed the history table.' );
	foreach ( array( 'b', 'c', 'd' ) as $key ) {
		$deleted = wml_replay_rest( 'DELETE', "/wml/v2/logs/{$ids[ $key ]}" );
		wml_replay_assert( 200 === $deleted->get_status(), "beta.3 could not delete {$key}: " . wp_json_encode( $deleted->get_data() ) );
	}
	wml_replay_assert( $snapshot['rows'] === wml_replay_rows( $wml_replays ), 'beta.3 deleted history rows.' );
	wml_replay_assert( $snapshot['unowned'] === wml_replay_unowned(), 'beta.3 deletes changed settings or the old table.' );
	WP_CLI::success( 'beta.3 deleted B, C and D and left the history alone.' );
	return;
}

wml_replay_assert( 'check' === $wml_action, 'Set WML_REPLAY_ACTION to seed, beta3 or check.' );
$detail  = wml_replay_rest( 'GET', "/wml/v2/logs/{$ids['a']}" );
$history = $detail->get_data()['history'] ?? null;
wml_replay_assert( 200 === $detail->get_status() && is_array( $history ), 'A has no history.' );
wml_replay_assert( 1 === count( $history['replays'] ) && 'deleted' === $history['replays'][0]['state'] && null === $history['replays'][0]['id'], 'A must show its resend as deleted, with no link: ' . wp_json_encode( $history ) );

delete_option( 'wml_replay_prune_cursor' );
do_action( 'wml_store_maintenance' );
wml_replay_assert( array( $snapshot['rows'][0] ) === wml_replay_rows( $wml_replays ), 'Maintenance must remove only C → D: ' . wp_json_encode( wml_replay_rows( $wml_replays ) ) );

wml_replay_assert( 200 === wml_replay_rest( 'DELETE', "/wml/v2/logs/{$ids['a']}" )->get_status(), 'A could not be deleted.' );
wml_replay_assert( array() === wml_replay_rows( $wml_replays ), 'Deleting A must remove its history.' );
wml_replay_assert( $snapshot['unowned'] === wml_replay_unowned(), 'Settings or the old table changed.' );
WP_CLI::success( 'Resend history survived beta.3 and its deletions.' );
