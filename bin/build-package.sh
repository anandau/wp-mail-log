#!/usr/bin/env bash
# Builds the plugin ZIP (checkpoint 1F-2, D13 A, D14 A).
#
# Usage, from the repository root after `npm ci && npm run build`:
#   bin/build-package.sh <empty-or-new-output-dir> [--with-reminder] [--release <version>]
#
# - The plugin source is `git archive HEAD`, so .gitattributes decides what
#   ships; the compiled admin bundle (admin/build, no source maps) is added.
# - --with-reminder installs release/composer.lock: the private review-reminder
#   at the commit pinned in release/composer.json (read access must already be set up, for example an
#   SSH deploy key in the agent) and Strauss-prefixes it into vendor-prefixed/,
#   as v1.1.6 did. The repository never keeps a copy.
# - --release <version> also requires the plugin header Version, WML_VERSION
#   and readme.txt Stable tag to equal <version>.
#
# Output: <dir>/wp-mail-log/ (staged files), <dir>/wp-mail-log.zip and
# <dir>/wp-mail-log.zip.sha256.
set -euo pipefail

out=${1:?output directory required}
shift
with_reminder=0
release_version=
while [ $# -gt 0 ]; do
	case "$1" in
		--with-reminder) with_reminder=1 ;;
		--release) release_version=${2:?version required}; shift ;;
		*) echo "Unknown option: $1" >&2; exit 2 ;;
	esac
	shift
done

repo=$(git rev-parse --show-toplevel)
cd "$repo"
if [ -e "$out" ] && [ -n "$(ls -A "$out")" ]; then
	echo "Output directory $out is not empty." >&2
	exit 2
fi
mkdir -p "$out"
out=$(cd "$out" && pwd)
stage="$out/wp-mail-log"
mkdir -p "$stage"

fail() { echo "Package check failed: $*" >&2; exit 1; }

git diff --quiet HEAD -- || echo "Note: uncommitted changes are not packaged (git archive HEAD)." >&2
git archive HEAD | tar -x -C "$stage"

[ -f admin/build/index.js ] && [ -f admin/build/index.asset.php ] || fail "admin/build missing: run npm run build first."
mkdir -p "$stage/admin"
cp -R admin/build "$stage/admin/build"
find "$stage/admin/build" -name '*.map' -delete

if [ "$with_reminder" = 1 ]; then
	work="$out/.reminder"
	mkdir -p "$work"
	cp release/composer.json release/composer.lock "$work/"
	# The committed lock fixes the whole graph (review-reminder and Strauss with its
	# dependencies); a missing or stale lock fails the build.
	( cd "$work" && composer validate --no-check-publish --no-check-all ) || fail "release/composer.lock is missing or not up to date."
	pinned=$(php -r '$c = json_decode( file_get_contents( "release/composer.json" ), true ); echo explode( "#", $c["require"]["wpvibes/review-reminder"] )[1] ?? "";')
	locked=$(php -r '$l = json_decode( file_get_contents( "release/composer.lock" ), true ); foreach ( $l["packages"] as $p ) { if ( "wpvibes/review-reminder" === $p["name"] ) { echo $p["source"]["reference"]; } }')
	[ -n "$pinned" ] && [ "$pinned" = "$locked" ] || fail "locked review-reminder ($locked) is not the pinned commit ($pinned)."
	( cd "$work" && composer install --no-interaction --no-progress --no-scripts \
		&& php vendor/bin/strauss )
	installed=$(git -C "$work/vendor/wpvibes/review-reminder" rev-parse HEAD)
	[ "$installed" = "$pinned" ] || fail "installed review-reminder ($installed) is not the pinned commit ($pinned)."
	echo "review-reminder $installed"

	[ -f "$work/vendor-prefixed/autoload.php" ] || fail "Strauss did not write vendor-prefixed/autoload.php."
	cp -R "$work/vendor-prefixed" "$stage/vendor-prefixed"
	# The reminder's CSS and JS, which Strauss does not copy (as in v1.1.6).
	cp -R "$work/vendor/wpvibes/review-reminder/assets" "$stage/vendor-prefixed/wpvibes/review-reminder/assets"
	grep -rq 'namespace WPVibes\\WPMailLog\\Vendor\\WPVibes\\ReviewReminder' "$stage/vendor-prefixed" \
		|| fail "review-reminder is not prefixed."
fi

# Contents: what the runtime needs, and nothing development-only.
for required in wp-mail-log.php readme.txt src/Bootstrap/Plugin.php assets/css/admin.css \
	assets/images/wp-mail-log-logo.svg admin/build/index.js admin/build/index.asset.php; do
	[ -f "$stage/$required" ] || fail "missing $required"
done
for forbidden in classes includes build legacy tests docs bin release node_modules vendor admin/src \
	.github .ai composer.json composer.lock package.json package-lock.json AGENTS.md CLAUDE.md; do
	[ ! -e "$stage/$forbidden" ] || fail "development-only $forbidden is in the package"
done
if find "$stage" -name '*.map' -o -name '.DS_Store' -o -name '.git*' | grep -q .; then
	fail "source maps, .DS_Store or git files in the package"
fi
if [ "$with_reminder" = 0 ] && [ -e "$stage/vendor-prefixed" ]; then
	fail "vendor-prefixed present without --with-reminder"
fi

header_version=$(sed -n 's/^ \* Version: *//p' "$stage/wp-mail-log.php" | head -1)
constant_version=$(sed -n "s/^define( 'WML_VERSION', '\\([^']*\\)' );/\\1/p" "$stage/wp-mail-log.php")
stable_tag=$(sed -n 's/^Stable tag: *//p' "$stage/readme.txt" | head -1)
echo "Version $header_version, WML_VERSION $constant_version, Stable tag $stable_tag"
if [ -n "$release_version" ]; then
	[ "$header_version" = "$release_version" ] || fail "plugin header Version $header_version is not $release_version"
	[ "$constant_version" = "$release_version" ] || fail "WML_VERSION $constant_version is not $release_version"
	[ "$stable_tag" = "$release_version" ] || fail "readme.txt Stable tag $stable_tag is not $release_version"
fi

( cd "$out" && zip -q -r -X wp-mail-log.zip wp-mail-log )
( cd "$out" && sha256sum wp-mail-log.zip > wp-mail-log.zip.sha256 2>/dev/null || shasum -a 256 wp-mail-log.zip > wp-mail-log.zip.sha256 )
echo "Built $out/wp-mail-log.zip ($(du -k "$out/wp-mail-log.zip" | cut -f1) KB)"
