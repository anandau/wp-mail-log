# Human approval policy (initial proposal)

Mode: lightweight human-coordinated development, modeled after Webhook Craft.

## Routine within an authorized checkpoint
Small implementation choices consistent with accepted contracts, tests, bug fixes, refactoring, documentation of actual status, and CI fixes that do not weaken gates.

## Owner approval required
New checkpoint or phase; scope, architectural/ADR decisions, Free/Pro allocation, platform floor beyond WordPress 6.9+, runtime/dependency changes, privacy/security or retention behavior, changes affecting legacy logs or sending, release/packaging, weakening quality gates, live external actions and unresolved reviewer disputes.

## Scope of current authorization
- Repository preparation on a separate modernization branch and planning for Phase 0: authorized by Anand in conversation on 2026-12-17.
- WordPress 6.9+, PHP 8.1+, clean-slate PHP and React + TypeScript with native WordPress packages: explicitly agreed.
- Phase 0 implementation checkpoints (beyond baseline setup), production companion schema: require review/approval before proceeding.
- Later phases: not authorized. No public deployment, release or merge authorized.

## Operating rules
Independent review must identify the exact current SHA. CI must pass before owner merge. Any new push invalidates prior approval of the diff. No agent approves its own decisions. One active implementation task per repository. At most three review-fix rounds or three consecutive CI-fix attempts before escalation. Only Anand merges and records approval; never force-push. No unattended agents. This initial policy is proposed for owner confirmation; do not expand its permissions.
