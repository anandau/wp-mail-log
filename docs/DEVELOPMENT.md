# Development guide

## Temporary baseline
The branch initially contains unchanged legacy v1.1.6 runtime for comparative testing. It uses WML singleton/autoloader (includes/bootstrap.php), classes/capture-mail.php, db-table.php, api.php, settings.php, optional prefixed review reminder, and Vue 3/Pinia/Element Plus (src/). build/ is committed; npm ci and npm run build compile Vite. Existing npm run lint uses --fix and has no verified config. Do not overwrite existing bundle during baseline verification. Existing Composer scripts use private dev-main review-reminder, Strauss and generated vendor-prefixed/; no tracked composer.lock. The legacy Grunt release allowlist contains runtime files only. Existing Playwright specs assume Vue selectors; no E2E against live data. No production baseline rebuild from private vendor needed for smoke because library is optional at runtime.

## Target clean scaffold (next approved checkpoint)
PHP >=8.1, Composer PSR-4 WPVibes\\WPMailLog to src/, PHPStan, PHPUnit, WPCS and PHPCompatibilityWP, separate php scripts for pure unit and WordPress integration. React in admin/src via @wordpress/element, @wordpress/components, @wordpress/data, @wordpress/i18n, @wordpress/scripts and TypeScript strict; lock dependencies after actual install. Evaluate pinned Webhook Craft toolchain (Node 22.22+, npm 10+, PHPStan 2, PHPUnit 10.5, WPCS 3, @wordpress/scripts 38) against WP 6.9 before accepting exact versions. Rebuild package and verify generated asset manifest; no bundled second React. Use `composer check` and `npm run check` as eventual all-gates commands. Do not claim they exist until implemented. Preserve existing slug/domain/route/contracts; old Vue code is not carried into target.
Use a disposable WordPress (wp-env or CI service), synthetic fixtures and intercepted mail. No real mail/external API. Test on WP 6.9/PHP 8.1 and current WP/PHP 8.4, extend matrix based on verified requirements.

## Current baseline CI
- JS legacy npm ci + build (no deployment).
- PHP syntax on 8.1 and 8.4.
- Disposable WP upgrade/rollback smoke using MySQL and WP-CLI, legacy git snapshot, candidate and synthetic assertions.
These checks establish baseline, not modern code lint/static analysis or broad runtime proof. The clean scaffold checkpoint adds reproducible quality gates and a full compatibility strategy. Review the workflow logs and record actual results. No release workflow or credentials.
