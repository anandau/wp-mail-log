# Project: WP Mail Log

## Purpose and stack
Standalone WordPress email observability for WPVibes; no mandatory SMTP, WooCommerce or cloud service. WordPress 6.9+ and PHP 8.1+ confirmed. Clean-slate PHP PSR-4 under src/, constructor DI, Composer, WPCS, PHPStan and PHPUnit. React + TypeScript using WordPress-native packages and @wordpress/scripts under admin/src. The existing Vue/Vite code, lockfile and Playwright tests are baseline evidence only until the new runtime is ready; do not carry Vue into the target.

## Branch and commands
- Integration: modernization (based on main at 2605662); main/develop unchanged.
- Work: feature/phase-N-slug, fix/slug, chore/slug; draft PR into modernization.
- Baseline only: npm ci, npm run build (existing Vue). Future clean rebuild uses npm ci and npm run check (lint, typecheck, unit tests, build); pin a fresh lockfile in the scaffold checkpoint.
- PHP baseline: lint wp-mail-log.php, classes/, includes/, tests/compatibility/; clean rebuild composer check for WPCS, PHPStan, PHPUnit after installing and pinning the new toolchain.
- CI: JS build, PHP syntax matrix and isolated WordPress baseline upgrade/rollback. See docs/DEVELOPMENT.md.
- Existing npm run test:e2e requires a disposable configured WordPress instance; never use a production URL or credentials.

## Protected changes
Architecture/ADRs, scope/roadmap, PHP floor, dependencies/lockfiles, security/privacy, persistence and retention, Free/Pro allocation, CI/lint/test gates, packaging/version/WordPress.org release, user data and AI permissions require explicit owner decisions. No weakening tests.

Authoritative docs: ARCHITECTURE.md and accepted ADRs; docs/PRODUCT_SPEC.md, ROADMAP.md, DECISIONS.md, PHASE_0_PLAN.md, UPGRADE_TEST_PLAN.md and IMPLEMENTATION_STATUS.md. Proposed ADRs do not imply approval.
