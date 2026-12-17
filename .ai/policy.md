# Human approval policy

Mode: lightweight human-coordinated development, modeled after Webhook Craft.

## Routine within an authorized checkpoint
Small implementation choices consistent with accepted contracts, tests, bug fixes, refactoring, documentation of actual status, and CI fixes that do not weaken gates.

## Owner approval required
New checkpoint or phase; scope, architectural/ADR decisions, Free/Pro allocation, platform floor beyond WordPress 6.9+, runtime/dependency changes, privacy/security or retention behavior, changes affecting legacy logs or sending, release/packaging, weakening quality gates, live external actions and unresolved reviewer disputes.

## Scope of current authorization
- Repository preparation on a separate modernization branch and planning for Phase 0: authorized by Anand in conversation on 2026-12-17.
- WordPress 6.9+, PHP 8.1+, clean-slate PHP and React + TypeScript with native WordPress packages: explicitly agreed.
- Phase 0B-1 (clean-slate scaffold and dev toolchain, issue #4): authorized by Anand on 2026-12-17 (D16). Scope: inactive PSR-4 PHP scaffold under src/, React + TypeScript admin scaffold under admin/src, pinned dev-only toolchain and lockfiles, CI wiring for the new checks, and status/ADR documentation. Legacy runtime, data, schema and sending behavior stay untouched.
- Phase 0B-2 (companion storage and attempt-correlation proofs): requires separate approval after 0B-1 review.
- Production companion schema, any migration, and later Phase 0 checkpoints: require review/approval before proceeding.
- Later phases: not authorized. No public deployment, release or merge authorized.

## Operating rules
Independent review must identify the exact current SHA. CI must pass before owner merge. Any new push invalidates prior approval of the diff. No agent approves its own decisions. One active implementation task per repository. At most three review-fix rounds or three consecutive CI-fix attempts before escalation. Only Anand merges and records approval; never force-push. Agents must not expand their permissions.

## Optional automatic Codex review

<!-- aiw:allow-codex-review -->

Anand may authorize the local workflow coordinator to run independent, read-only Codex reviews and post SHA-bound review comments. This exception takes effect only after owner merge into modernization. It does not authorize a review of this policy change itself.

- Default to monitoring. Anand selects the PR, the required check names and the review allowance explicitly. Start with one call. Allow at most four calls per grant, including the initial review and up to three correction rounds.
- Only review Anand's same-repository PRs targeting modernization after a current-SHA handover to the reviewer and successful required CI. Use the standard v1 markers in AGENTS.md. Apply all project privacy, protected-path and approval rules. Never submit credentials, real mail or customer data.
- The coordinator may read GitHub and publish a validated review comment only. Recheck the base, head, authority and checks before posting. Stop for missing permission, stale context, exhausted allowance, a blocker or an owner decision.
- The review grant alone permits no writes beyond the review comment. The separate correction grant below is required for any automated commit.

## Optional automatic corrections on selected task PRs

<!-- aiw:allow-claude-fixes -->

This exception takes effect only after Anand merges this policy into modernization. It cannot authorize work on its own policy PR.

- Anand explicitly selects the task PR, branch, production source files, trusted verification image, checks, time limit and paid-call allowances. Require a current handover. Default to monitoring. Only allow same-repository PRs by Anand targeting modernization. A push outside the coordinator invalidates the correction grant.
- Claude may propose narrow corrections for validated changes-required findings and diagnosed failures of required CI jobs in an authorized checkpoint. No shell, credentials in prompts, raw CI logs, customer records, live mail or external side effects. The coordinator may transmit only non-sensitive project context to the authorized provider.
- The coordinator verifies edits against the file grant and runs offline checks in an isolated, unprivileged container. Only after passing checks and revalidating the policy, PR and exact head may it commit to that task branch and post a new SHA-bound handover. Require fresh independent Codex review and all required GitHub checks on the resulting commit.
- Limit each PR to three review corrections and three CI repairs. Pause on failed verification, exhausted limits, ambiguity, protected work, disagreement or a required decision. No changes to tests, CI, dependencies, policies, architecture, sensitive behavior or scope under this exception.
- All other unattended operations remain prohibited. Anand alone authorizes tasks, resolves decisions, merges, releases and deploys. Existing checkpoint approvals are unchanged.
