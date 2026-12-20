#!/usr/bin/env bash
# Builds the disposable end-to-end site (checkpoint 1E-3). Synthetic data only.
#
# Required environment: WP_ROOT (empty or missing directory), WML_E2E_URL,
# DB_HOST, DB_NAME, DB_USER, DB_PASSWORD, WML_LEGACY_TAR (`git archive` of the
# immutable v1.1.6 baseline 2605662). Optional: WP_VERSION (default 6.9),
# WP (WP-CLI command, default "wp"). Run from the plugin repository root after
# `npm ci && npm run build` and `composer install`.
set -euo pipefail
: "${WP_ROOT:?}" "${WML_E2E_URL:?}" "${DB_HOST:?}" "${DB_NAME:?}" "${DB_USER:?}" "${DB_PASSWORD:?}" "${WML_LEGACY_TAR:?}"
WP_CMD=${WP:-wp}
w() { $WP_CMD --path="$WP_ROOT" "$@"; }
repo=$(pwd)

mkdir -p "$WP_ROOT"
w core download --version="${WP_VERSION:-6.9}"
w config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASSWORD" --dbhost="$DB_HOST" --skip-check
w core install --url="$WML_E2E_URL" --title='Synthetic WP Mail Log' --admin_user=admin --admin_password=synthetic-admin-password --admin_email=admin@example.test --skip-email
w user create editor editor@example.test --role=editor --user_pass=synthetic-editor-password
w option update permalink_structure ''

plugin="$WP_ROOT/wp-content/plugins/wp-mail-log"
mkdir -p "$WP_ROOT/wp-content/mu-plugins" "$plugin"
cp tests/e2e/site/wml-e2e.php "$WP_ROOT/wp-content/mu-plugins/wml-e2e.php"

# The old log: two emails logged by v1.1.6 itself.
tar -C "$plugin" -xf "$WML_LEGACY_TAR"
w plugin activate wp-mail-log
w eval 'wp_mail( "welcome@example.test", "Old welcome", "Welcome from the old log." );'
w eval 'wp_mail( "buyer@example.test", "Old receipt", "Receipt from the old log." );'

# Then the upgrade: this checkout replaces v1.1.6 in place, without the
# development-only and v1.1.6 files the package leaves out (.gitattributes),
# Composer's vendor/ included, so the plugin's own autoloader is what runs.
rm -rf "$plugin" && mkdir -p "$plugin"
tar -C "$repo" --exclude=./node_modules --exclude=./.e2e --exclude=./.git --exclude=./vendor \
	--exclude=./legacy --exclude=./classes --exclude=./includes --exclude=./build --exclude=./tests --exclude=./docs \
	-cf - . | tar -C "$plugin" -xf -
w plugin deactivate wp-mail-log
w plugin activate wp-mail-log
w eval-file "$repo/tests/e2e/site/seed-new.php"
# A separate request whose only email fails while it is being sent (D38 "Failed").
w eval 'wp_mail( "customer@example.test", "Order confirmation [fail]", "Your order." );'
w eval 'echo $GLOBALS["wpdb"]->get_var( "SELECT COUNT(*) FROM {$GLOBALS["wpdb"]->prefix}wml_entries" ), " old, ", $GLOBALS["wpdb"]->get_var( "SELECT COUNT(*) FROM {$GLOBALS["wpdb"]->prefix}wml_emails" ), " new\n";'
