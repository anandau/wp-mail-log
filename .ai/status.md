# WP Mail Log status

Updated 2026-12-18. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: record D20 and D21 (docs only), PR #15 from `chore/record-d20-d21`. Review round 1: corrections for F1 and F2 pushed. No implementation is in progress.
- Last checkpoint: Phase 0B-2 proofs (D19, [issue #4](https://github.com/anandau/wp-mail-log/issues/4)), merged as `dc013a5` (PR #11). Completion recorded in PR #12 (`a89cdce`).
- Decided: D15 B, D19, D22 C, D23 A.
  - D20 (2026-12-18): ADR-0002 storage design accepted. Each production schema change or migration still needs Anand's approval.
  - D21 (2026-12-18): option (c). Phase 1 shows no per-email send outcomes. Passive correlation (ADR-0003) is not adopted; option (b) may come back as a separate architecture decision.
- Next: Codex reviews PR #15 at the round-1 head, then Anand merges. Phase 1 ([issue #5](https://github.com/anandau/wp-mail-log/issues/5)) is **not authorized**, and Claude Code must not start it without explicit approval.
- Open: D13 review-reminder packaging; D22 incomplete payloads (Phase 1 planning).
- Constraints: proofs are test-only; the runtime is unchanged; no production schema, migration or real email.

## Recently done
- 2026-12-18: PR #15 round 1: clarified the D20 authorization boundary in ADR-0002 and synced the ADR register (review F1, F2).
- 2026-12-18: Anand decided D20 (accept ADR-0002) and D21 (option c), recorded on issue #4. Phase 0B-2 completion merged (PR #12, `a89cdce`).
- 2026-12-18: Phase 0B-2 merged to modernization (PR #11, `dc013a5`) after Codex approval at `3b47d58` (round 3).
- 2026-12-17: Phase 0B-1 merged (PR #9, `5d313ae`); completion recorded (PR #10).
