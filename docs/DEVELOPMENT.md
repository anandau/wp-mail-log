# Development guide

## Repository layout (Phase 0B-1)
- `wp-mail-log.php`: the entry point (1F cutover). It checks for PHP 8.1+ and WordPress 6.9+ first (otherwise an admin notice, nothing loaded), registers its own PSR-4 autoloader for `src/`, and boots `Bootstrap\Plugin`. It must stay parseable by old PHP.
- `classes/`, `includes/`, `build/`: the v1.1.6 runtime, kept only for parity tests. Never loaded and never shipped (`.gitattributes` export-ignore).
- Package contents: `git archive` honours `.gitattributes`, so it gives the shipped source (`wp-mail-log.php`, `readme.txt`, `src/`, `assets/`); the release build adds `admin/build` and `vendor-prefixed/` (D13).
- `bin/build-package.sh`, `release/composer.json`, `tests/package/smoke.sh`: the ZIP build and its smoke test (never shipped). See [RELEASING.md](RELEASING.md).
- `legacy/`: legacy *build tooling only*. Vue 3/Pinia/Element Plus source (`legacy/src`), Vite config, legacy `package.json`/lock, Grunt release copy, legacy `composer.json` (private dev-main review-reminder + Strauss) and Vue-selector Playwright specs. Vite still writes to the root `build/`, and CI checks that the committed bundle is reproduced byte-for-byte (source map paths excluded).
- `src/` (PHP, PSR-4 `WPVibes\WPMailLog\`), `admin/src` (React + TypeScript), `tests/Unit`, `tests/Integration`: the plugin's code and tests. Composer is for development only: the plugin has no runtime Composer dependencies.
- `tests/compatibility/baseline.php`: synthetic upgrade/downgrade fixture used by CI.

## Clean-slate toolchain
Requirements: PHP 8.1+ (the lock is resolved for the `8.1.0` platform), Composer 2, Node 22.12+ and npm 10+.

```sh
composer install
composer check            # phpcs (WPCS 3 + PHPCompatibilityWP 8.1-), PHPStan level max, PHPUnit unit suite
npm ci
npm run check             # wp-scripts lint-js, tsc --noEmit (strict), Jest unit tests, build, verify:build
```

Integration tests use the WordPress core test suite (`wp-phpunit/wp-phpunit` 6.9.x) and **drop and recreate tables** in the configured database. Before loading any WordPress file, the bootstrap refuses to run unless `WML_DISPOSABLE_TEST=1` and every database and core setting is present. It always uses the vendored test library and `tests/Integration/wp-tests-config.php`, and refuses conflicting `WP_PHPUNIT__TESTS_CONFIG`, `WP_TESTS_DIR` or `WP_PHPUNIT__TABLE_PREFIX` overrides. `tests/Unit/IntegrationBootstrapGuardTest.php` proves each refusal in a subprocess without a database:

```sh
npm run build   # the integration suite checks the built admin manifest
WML_DISPOSABLE_TEST=1 WP_CORE_DIR=/path/to/disposable/wordpress \
WP_TESTS_DB_NAME=... WP_TESTS_DB_USER=... WP_TESTS_DB_PASSWORD=... WP_TESTS_DB_HOST=... \
composer test:integration
```

Never point them at a LocalWP, staging or production database.

Phase 0B-2 proofs (`tests/Integration/Proofs/`, prototypes in `tests/Proofs/`) run in the same suite with real DDL. Extra settings:
- `WP_TESTS_DB_RESTRICTED_USER` / `WP_TESTS_DB_RESTRICTED_PASSWORD`: a user with only SELECT, INSERT, UPDATE, DELETE on the test database, for the CREATE-denied proof. Without it the proof is skipped, unless `WML_REQUIRE_RESTRICTED_PROOF=1` (set in CI), which turns the skip into a failure.
- `WP_MULTISITE=1 WML_EXPECT_MULTISITE=1`: run everything as multisite (CI does this on WP 6.9).
- `WML_PROOF_EVIDENCE=/path/to/evidence.json`: write proof results and measurements as JSON.
- `composer test:measure`: 100k-row measurements (excluded from the default run).

A disposable local MySQL needs its own data directory and port, never a LocalWP site's server. For example, with any MySQL 8 binary: `mysqld --initialize-insecure --datadir=<dir>`, then `mysqld --datadir=<dir> --port=<port> --socket=<short relative name>`. CI runs them against a throwaway MySQL service.

Pinned versions and reasons are recorded in [ADR-0004](adr/0004-toolchain-and-layout.md). Summary:
- `@wordpress/*` packages and `@wordpress/scripts` use the npm `wp-6.9` dist-tag set (React 18.3), so the code is typed and tested against the oldest supported WordPress. At runtime these packages are externals provided by WordPress, so they are dev dependencies and nothing from `node_modules` ships. `verify:build` fails if the bundle contains React internals or lacks the expected WordPress script handles.
- PHPUnit 9.6, because the WordPress 6.9 core test suite and Yoast PHPUnit Polyfills (2.x–4.x) do not support PHPUnit 10.

End-to-end tests (`tests/e2e/`) need a built admin bundle and `composer install`. `tests/e2e/run-local.sh` runs them in disposable containers (MySQL, a PHP image with WP-CLI, and the official Playwright image), with nothing installed on the host, and removes them afterwards. The site is synthetic, logs only `example.test` addresses, and a test-only must-use plugin answers every `wp_mail()` call, so no email is sent. Reports and traces go to `.e2e/` (ignored).

## Legacy baseline commands
```sh
cd legacy
npm ci
npm run build             # writes ../build; do not commit a rebuilt bundle during baseline verification
```
The legacy `npm run lint` uses `--fix` and has no verified config. Its Composer setup needs access to the private `anandau/review-reminder` repository, and its paths were adjusted for the move but not re-run (packaging is out of scope; see D13). The Playwright specs assume Vue selectors and a configured disposable WordPress (`legacy/tests/e2e/.env`). Never run them against live data.

## CI
- Legacy JS: `npm ci` and build in `legacy/`, then `git diff --exit-code` on the committed bundle.
- Admin JS quality: `npm run check`.
- Admin end-to-end and accessibility: a disposable WordPress 6.9 site on PHP 8.1 (`tests/e2e/site/setup.sh`), served by PHP's built-in server, then `npm run test:e2e` (Playwright, Chromium, axe WCAG 2.1 A/AA).
- PHP quality on 8.1 and 8.4: `composer validate --strict`, `composer check`.
- WordPress integration: WP 6.9/PHP 8.1 and latest WP/PHP 8.4 against a disposable MySQL service.
- PHP syntax on 8.1 and 8.4 for legacy and new PHP.
- Disposable WordPress upgrade/rollback smoke: immutable v1.1.6 ↔ branch HEAD with synthetic data and short-circuited mail.

These gates check the scaffold and the unchanged legacy runtime. They do not establish compatibility of a new runtime, which does not exist yet. No release workflow or credentials.
