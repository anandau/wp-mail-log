# Start here: WP Mail Log modernization

WP Mail Log is an established WPVibes plugin, not a greenfield project. This branch starts from the released v1.1.6 code at `2605662`. The goal is a clean-slate WordPress-native email observability implementation, independent of the SMTP provider. The released files in this initial branch are temporary reference/baseline only, not the target implementation. New code uses PHP 8.1+ and React + TypeScript with native WordPress packages.

Read `AGENTS.md`, `ARCHITECTURE.md`, `docs/PRODUCT_SPEC.md`, `docs/ROADMAP.md`, `docs/DECISIONS.md`, `docs/PHASE_0_PLAN.md`, `docs/DEVELOPMENT.md`, `docs/UPGRADE_TEST_PLAN.md` and all relevant ADRs. Read `.ai/project.md`, `.ai/policy.md`, `.ai/status.md` at the start of each session.

The modernization branch is the integration target for focused task branches. Do not merge into main or develop, package a production release or change real websites without Anand's approval.

Suggested prompt for the implementer:

> Read the project documents in full and inspect the current repository and CI. Complete only the authorized Phase 0 checkpoint. Reproduce the baseline checks and test the actual v1.1.6 upgrade and downgrade using synthetic data. Propose and validate the non-destructive companion schema and conservative outcome-correlation experiments before implementing production features. Update implementation status and request independent review at the exact commit; report failures honestly and stop before the next checkpoint. Never send real emails or use live site data.

Subsequent prompts: "Implement the next authorized checkpoint only, with its documented acceptance tests; hand over for independent review." No auto-orchestration or autonomous merges.
