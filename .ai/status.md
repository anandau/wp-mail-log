# WP Mail Log status

Updated 2026-12-18. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: Phase 1 checkpoint 1A, legacy parity harness ([issue #5](https://github.com/anandau/wp-mail-log/issues/5)), [PR #17](https://github.com/anandau/wp-mail-log/pull/17) on `feature/phase-1a-parity-harness`, review round 1 (Codex F1–F7 addressed). Test-only; the runtime is unchanged.
- Authorization: D29 (`16585e4`). Claude Code proceeds through checkpoints 1A–1F and merges into modernization after Codex approves the exact head and CI passes. Hard stops: 1C production schema (D20), release and packaging (D13, D14), unresolved reviewer disputes or weakened gates, Free/Pro, pricing, scope, privacy and retention, live actions.
- Decided: D15 B, D19, D20, D21 (c), D23 A, D25 D (resolves D22), D26 B, D27 A, D28 A, D29 (supersedes D24 A).
- Next: Codex reviews the 1A PR; after approval and green CI, Claude Code merges and starts 1B (core services and v1 adapter, inactive).
- Open: D13 review-reminder packaging; D14 release and packaging.
- Constraints: no real email or customer data in tests; disposable databases only.

## Recently done
- 2026-12-18: D29 approved (policy `16585e4`): progression and modernization merges delegated to Claude Code within hard stops.
- 2026-12-18: Phase 1 plan merged (PR #16, `e37d425`) after Codex approval at `c8a6338`; D24–D28 decided.
- 2026-12-18: D20 and D21 recorded (PR #15, `c96db39`); Phase 0B-2 completed (PR #11, PR #12).
