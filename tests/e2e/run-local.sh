#!/usr/bin/env bash
# Runs the end-to-end tests in disposable containers (no host PHP or browser
# needed): MySQL, a WordPress site served by PHP's built-in server, and the
# official Playwright image. Everything is removed afterwards.
#
# Usage, from the plugin repository root, with a built admin bundle and
# `composer install` done: tests/e2e/run-local.sh [php-image] [wp-version]
set -euo pipefail
php_image=${1:-wml-php81:latest}
wp_version=${2:-6.9}
pw_version=$(node -p "require('./package-lock.json').packages['node_modules/@playwright/test'].version" 2>/dev/null \
	|| docker run --rm -v "$PWD":/w -w /w "$php_image" node -p "require('./package-lock.json').packages['node_modules/@playwright/test'].version")
net=wml-e2e-$$
db=$net-db
web=$net-web
cleanup() {
	docker rm -f -v "$web" "$db" >/dev/null 2>&1 || true
	docker network rm "$net" >/dev/null 2>&1 || true
}
trap cleanup EXIT

rm -rf .e2e && mkdir -p .e2e
git archive 2605662bdc90b52e6a2f581e4e34d76078e006d4 > .e2e/legacy-1.1.6.tar
docker network create "$net" >/dev/null
docker run -d --name "$db" --network "$net" -e MYSQL_ROOT_PASSWORD=synthetic-root -e MYSQL_DATABASE=wordpress mysql:8.0 >/dev/null
for _ in $(seq 1 90); do
	docker exec "$db" mysqladmin ping -h 127.0.0.1 -uroot -psynthetic-root >/dev/null 2>&1 && break
	sleep 2
done
sleep 3

url="http://$web:8889"
docker run -d --name "$web" --network "$net" -v "$PWD":/w/repo -w /w/repo "$php_image" sleep infinity >/dev/null
docker exec -e WP_ROOT=/w/site -e WML_E2E_URL="$url" -e DB_HOST="$db" -e DB_NAME=wordpress -e DB_USER=root \
	-e DB_PASSWORD=synthetic-root -e WP_VERSION="$wp_version" -e WML_LEGACY_TAR=/w/repo/.e2e/legacy-1.1.6.tar -e WP="php -d memory_limit=1G /usr/local/bin/wp --allow-root" \
	"$web" bash tests/e2e/site/setup.sh
docker exec -d -e PHP_CLI_SERVER_WORKERS=4 "$web" php -S 0.0.0.0:8889 -t /w/site

docker run --rm --network "$net" --ipc=host -v "$PWD":/w/repo -w /w/repo -e CI=1 -e WML_E2E_URL="$url" \
	"mcr.microsoft.com/playwright:v$pw_version-noble" \
	bash -c 'npx playwright test -c tests/e2e/playwright.config.ts'
