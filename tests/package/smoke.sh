#!/usr/bin/env bash
# Package smoke on the built ZIP (checkpoint 1F-2). Disposable sites and
# synthetic data only; a must-use plugin answers every wp_mail() call, so no
# email leaves the site.
#
# Required environment: WML_DISPOSABLE_TEST=1, WML_ZIP (the built ZIP),
# WML_LEGACY_TAR (`git archive` of v1.1.6, 2605662), DB_HOST, DB_USER,
# DB_PASSWORD, and two empty databases DB_NAME_FRESH and DB_NAME_UPGRADE.
# Optional: WP_VERSION (default 6.9), WML_EXPECT_REMINDER=1 when the ZIP
# was built --with-reminder, WORK (scratch directory, default mktemp).
#
# 1. Fresh install: the ZIP installs and activates, creates its tables, logs
#    one email into wml_emails, serves v1 and v2 to admins only, never creates
#    the old table, and loads the review reminder when it was packaged.
# 2. Update in place: v1.1.6 with a synthetic old log is updated to the ZIP the
#    way WordPress updates an active plugin; the compatibility fixture then
#    checks both tables, both APIs and one capture, then deactivates and
#    reactivates.
set -euo pipefail
: "${WML_ZIP:?}" "${WML_LEGACY_TAR:?}" "${DB_HOST:?}" "${DB_USER:?}" "${DB_PASSWORD:?}" "${DB_NAME_FRESH:?}" "${DB_NAME_UPGRADE:?}"
[ "${WML_DISPOSABLE_TEST:-}" = 1 ] || { echo "Set WML_DISPOSABLE_TEST=1 and use disposable databases." >&2; exit 2; }
repo=$(cd "$(dirname "$0")/../.." && pwd)
work=${WORK:-$(mktemp -d)}
WP_CMD=${WP:-wp}
fixture="$repo/tests/compatibility/baseline.php"

site() { # site <dir> <db>
	local root=$1 db=$2
	mkdir -p "$root"
	$WP_CMD --path="$root" core download --version="${WP_VERSION:-6.9}" --quiet
	$WP_CMD --path="$root" config create --dbname="$db" --dbuser="$DB_USER" --dbpass="$DB_PASSWORD" --dbhost="$DB_HOST" --skip-check --quiet
	$WP_CMD --path="$root" core install --url=http://example.test --title='Synthetic WP Mail Log' --admin_user=admin \
		--admin_password=synthetic-test-password --admin_email=admin@example.test --skip-email --quiet
	mkdir -p "$root/wp-content/mu-plugins"
	printf '%s\n' '<?php add_filter("pre_wp_mail", "__return_true", 1);' > "$root/wp-content/mu-plugins/no-real-mail.php"
}

echo "== Fresh install from the ZIP"
fresh="$work/fresh"
site "$fresh" "$DB_NAME_FRESH"
w() { $WP_CMD --path="$fresh" "$@"; }
w plugin install "$WML_ZIP" --activate
WML_EXPECT_REMINDER=${WML_EXPECT_REMINDER:-0} w eval '
	global $wpdb;
	$fail = static function ( $m ) { WP_CLI::error( $m ); };
	foreach ( array( "wml_emails", "wml_mail_failures", "wml_replays" ) as $t ) {
		if ( $wpdb->prefix . $t !== $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->prefix . $t ) ) ) { $fail( "Table $t not created." ); }
	}
	if ( null !== $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->prefix . "wml_entries" ) ) ) { $fail( "The old table was created." ); }
	if ( true !== wp_mail( "fresh@example.test", "Package smoke", "Body" ) ) { $fail( "Mail result changed." ); }
	$row = $wpdb->get_row( "SELECT subject, recipients FROM {$wpdb->prefix}wml_emails ORDER BY email_id DESC LIMIT 1", ARRAY_A );
	if ( ! $row || "Package smoke" !== $row["subject"] || false === strpos( $row["recipients"], "fresh@example.test" ) ) { $fail( "Email not logged." ); }
	foreach ( array( array( "GET", "/wml/v2/logs" ), array( "POST", "/wml/v1/wml_logs" ) ) as $r ) {
		wp_set_current_user( 0 );
		$denied = rest_do_request( new WP_REST_Request( $r[0], $r[1] ) );
		if ( ! in_array( $denied->get_status(), array( 401, 403 ), true ) ) { $fail( "$r[1] served to a visitor." ); }
		wp_set_current_user( 1 );
		$req = new WP_REST_Request( $r[0], $r[1] );
		if ( "POST" === $r[0] ) {
			$req->set_header( "Content-Type", "application/json" );
			$req->set_body( wp_json_encode( array( "startDate" => "2020-01-01", "endDate" => "2099-12-31", "pageSize" => 20, "pageIndex" => 0, "filter" => array() ) ) );
		}
		$ok = rest_do_request( $req );
		if ( 200 !== $ok->get_status() ) { $fail( "$r[1] returned " . $ok->get_status() ); }
	}
	$reminder = class_exists( "WPVibes\\WPMailLog\\Vendor\\WPVibes\\ReviewReminder\\ReviewReminder" );
	if ( ( "1" === getenv( "WML_EXPECT_REMINDER" ) ) !== $reminder ) { $fail( "Review reminder loaded: " . var_export( $reminder, true ) ); }
	WP_CLI::success( "Fresh install: tables, capture, v1 and v2, reminder " . ( $reminder ? "loaded" : "absent" ) . "." );
'
w plugin deactivate wp-mail-log
w plugin activate wp-mail-log

echo "== v1.1.6 updated in place to the ZIP"
upgrade="$work/upgrade"
site "$upgrade" "$DB_NAME_UPGRADE"
u() { $WP_CMD --path="$upgrade" "$@"; }
mkdir -p "$upgrade/wp-content/plugins/wp-mail-log"
tar -x -C "$upgrade/wp-content/plugins/wp-mail-log" -f "$WML_LEGACY_TAR"
u plugin activate wp-mail-log
check() { WML_DISPOSABLE_TEST=1 WML_COMPAT_SNAPSHOT="$work/state.json" WML_COMPAT_ACTION="$1" WML_COMPAT_RUNTIME="$2" u eval-file "$fixture"; }
check seed legacy
check capture legacy
u plugin install "$WML_ZIP" --force
u plugin is-active wp-mail-log
check check candidate
check capture candidate
u plugin deactivate wp-mail-log
u plugin activate wp-mail-log
check check candidate
echo "Package smoke passed."
