# ADR-0004: Clean-slate toolchain pins and repository layout

Status: Accepted, 2026-12-17 (Phase 0B-1). Layout accepted by Anand as D17 option A; version pins accepted as D18 option A, after independent review of PR #9.

## Context
ADR-0001 places the new PHP under root `src/` and the admin under `admin/src`. Root `src/`, `package.json` and `composer.json` belonged to the legacy Vue build and the private review-reminder. Sharing them would mix ESLint 8/Vue tooling with `@wordpress/scripts`, and would make `composer install` depend on the private dev-main repository.

## Decision
1. **Layout.** Move legacy build tooling (Vue source, Vite, legacy npm and Composer manifests, Grunt, Playwright config and specs) into `legacy/`. The legacy PHP runtime and committed `build/` stay at the root, so the plugin as loaded does not change. CI checks that `legacy/` reproduces the committed bundle.
2. **PHP.** Root `composer.json` requires only `php >=8.1`, with `config.platform.php = 8.1.0` and a committed `composer.lock`. Dev tools: WPCS 3.4, PHPCompatibilityWP 2.1 (testVersion `8.1-`), PHPStan 2.x at level max with `szepeviktor/phpstan-wordpress`, PHPUnit 9.6, `wp-phpunit/wp-phpunit` 6.9.x and Yoast PHPUnit Polyfills 4.
   - PHPUnit 9.6 rather than the 10.5 suggested from Webhook Craft: Yoast Polyfills 2.x–4.x skip PHPUnit 10, and the WordPress 6.9 core test suite requires the polyfills. PHPUnit 11+ needs PHP 8.2, which is above the CI floor.
3. **JS.** Exact pins from the npm `wp-6.9` dist-tag set: `@wordpress/scripts` 30.26.2, `@wordpress/element` 6.33.1, `@wordpress/components` 30.6.5, `@wordpress/i18n` 6.6.1, React 18.3 types, TypeScript 5.9.3 (strict), `@types/jest` 29.5.14 matching the bundled Jest 29.7. The WordPress packages are dev dependencies because the dependency-extraction plugin turns them into WordPress script handles and nothing from `node_modules` ships. `verify:build` checks this.
   - Not `@wordpress/scripts` 38 (current latest): it requires Node ^22.22.2 and targets newer package majors than WordPress 6.9 provides. Revisit when the floor rises.
4. **Inactive code.** `wp-mail-log.php` does not load the Composer autoloader or anything in `src/`/`admin/`. The new code is exercised only by tests.

## Consequences
- Legacy commands run from `legacy/`. `.gitignore` keeps the old root rules and adds anchored `legacy/` rules for Playwright auth state and `.env`, reports, `vendor/`, `vendor-prefixed/` and the legacy `composer.lock`. Legacy Composer/Strauss paths were adjusted (`../vendor-prefixed`) but not executed, and review-reminder packaging remains open (D13).
- The `wp-6.9` pins must move together when the WordPress floor changes.
- Integration tests download WordPress core and need a disposable MySQL. The latest-WP CI job uses the 6.9.x test library against newer core; a mismatch failure there is a signal to add a matching test library, not to weaken the job.

## Verification
`composer check`, `npm run check`, `composer test:integration` (CI), the legacy bundle reproducibility diff, and the existing upgrade/rollback smoke.
