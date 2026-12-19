# Human approval policy

Mode: lightweight human-coordinated development, modeled after Webhook Craft.

## Delegated to Claude Code (D29, Anand 2026-12-18)
- Claude Code proceeds through the checkpoints and phases in ROADMAP.md and the phase plans in order, without waiting for owner permission between them. It writes each phase plan itself and has it reviewed like any other PR.
- Claude Code may squash-merge its own PR into modernization only when all of these hold: the latest Codex review is `approved` at the exact current head; all required CI checks pass on that head; no decision request in the PR is unanswered; and the PR does not touch a hard stop below. Never merge into main or develop, never force-push, never change branch rules.
- Routine choices include implementation details, tests, refactoring, bug fixes, status documentation, CI fixes that do not weaken gates, architecture and ADR decisions consistent with ROADMAP.md and accepted ADRs, and dev or runtime dependency changes. Each such ADR or dependency decision is recorded in docs/DECISIONS.md as "Claude Code (delegated, D29)" and must survive Codex review.

## Temporary: local CI while GitHub Actions is unavailable (D39, Anand 2026-12-19)
- While GitHub Actions refuses to start jobs for billing reasons, a full local run of every `.github/workflows/ci.yml` job and matrix cell at the exact head replaces "all required CI checks pass" for starting Codex reviews and for D29 merges into modernization.
- Local runs use disposable containers, a clean copy of the commit, fresh dependency installs, disposable databases and synthetic data only. Each handover lists the head SHA and one line per job and cell with its command and real result, marked as a local run under D39. Any cell not run locally blocks the merge. A new push needs a new local run.
- Full GitHub CI must pass on modernization before 1F, release, packaging or any activation. Code merged under D39 is re-checked then, and any failure is fixed before 1F.
- D39 ends as soon as GitHub Actions starts jobs again. Every other gate, review rule and hard stop is unchanged.

## Owner approval required (hard stops)
Claude Code stops and posts a decision request for:
- release, packaging, version numbers, WordPress.org publishing and any public deployment (D13, D14);
- production database schema and migrations: the exact DDL and provisioning before implementation (D20);
- reviewer disputes still open after three review rounds, and any weakening of tests, lint, analysis or CI gates;
- Free/Pro allocation, pricing and licensing; user-facing scope beyond ROADMAP.md; privacy, security-policy and retention behavior;
- live external actions; real email, credentials, customer or production data (never used in tests).

## Scope of current authorization
- Repository preparation on a separate modernization branch and planning for Phase 0: authorized by Anand in conversation on 2026-12-17.
- WordPress 6.9+, PHP 8.1+, clean-slate PHP and React + TypeScript with native WordPress packages: explicitly agreed.
- Phase 0B-1 (clean-slate scaffold and dev toolchain, issue #4): authorized by Anand on 2026-12-17 (D16). Scope: inactive PSR-4 PHP scaffold under src/, React + TypeScript admin scaffold under admin/src, pinned dev-only toolchain and lockfiles, CI wiring for the new checks, and status/ADR documentation. Legacy runtime, data, schema and sending behavior stay untouched.
- Phase 0B-2 (companion storage and attempt-correlation proofs): requires separate approval after 0B-1 review.
- Production companion schema, any migration, and later Phase 0 checkpoints: require review/approval before proceeding.
- Later phases: authorized, with checkpoint-by-checkpoint progression delegated under D29 (supersedes D24 A).

## Operating rules
Independent review must identify the exact current SHA. CI must pass before any merge. Any new push invalidates prior approval of the diff. No agent approves its own decisions. One active implementation task per repository. At most three review-fix rounds or three consecutive CI-fix attempts before escalation. Anand merges; Claude Code may also merge into modernization under D29. Only Anand records owner decisions; never force-push. Agents must not expand their permissions.

## Optional automatic Codex review

aiw:allow-codex-review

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
