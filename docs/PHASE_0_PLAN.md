# Phase 0: engineering baseline and proofs

## Checkpoint A: repository setup (this change)
- Separate branch at released main commit, documentation and policies modeled on Webhook Craft.
- Confirm WordPress 6.9+, PHP 8.1+ and clean React/WordPress target in platform contract.
- Do not modify existing database classes, capture filter, REST behavior or Vue admin in the repository setup checkpoint; the next checkpoint replaces code from scratch, with legacy files as temporary baseline only.
- Add deterministic synthetic baseline upgrade/re-upgrade smoke checks and CI. No real SMTP.
- Preserve existing dependency files and committed bundle. Check package build independently.

Acceptance: reviewed diff and branch isolation; CI attempts visible; legacy schema/rows and settings verified in synthetic environment. Existing runtime functionality is not redesigned.

## Checkpoint B: toolchain + contract proofs (separate approval)
1. Scaffold a clean PHP 8.1+ entry point/compatibility guard and PSR-4 tree src/, with Composer scripts and WPCS/PHPStan/PHPUnit. Scaffold admin/src using React, TypeScript, native WordPress packages and @wordpress/scripts generated dependency manifest. Pin fresh Composer and npm locks; verify on 6.9. Treat private review reminder separately and keep it optional until equivalent behavior and reproducible packaging are approved. Do not port legacy PHP, Vue, Vite or Element Plus. The new entry point cannot replace the legacy one in a distributable build until parity gates are met.
2. Companion schema PoC on disposable site: create separate table, verify DDL, version only after verification; test missing CREATE permission, interrupted/parallel provisioning and site prefixes. No alteration of legacy table. Compare fixture records/schema/settings across legacy -> candidate -> legacy -> candidate; test stale ID after restore/delete. Prototype recoverable readiness and bounded orphan handling.
3. Outcome PoC: inspect actual WP 6.9 mail hooks and payloads; use request-local token and call-frame matching candidates. Compare original args, return values and actual hook order for nested, identical, changed, thrown, short-circuited, missing outcome and third-party adapter events. Unknown is preferable to false correlation. No custom outgoing headers. Use test fake transport; no real emails.
4. Source PoC: bounded backtrace without args, origin vs transport vs event context; no absolute paths or PII in diagnostic logs.
5. Assess existing attachment and HTML preview issues, performance of list/detail and migration paths. Record failures and ADRs; implement no production schema/capture feature until accepted.

Acceptance: reproducible check commands established, PoC tests and measurement report, explicit identity/correlation decisions and independent review. Stop for owner approval.
