# WP Mail Log status

Updated 2026-12-18. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: none. Phase 0B-2 is complete as proof evidence; no implementation is in progress.
- Last checkpoint: Phase 0B-2 companion storage and email correlation proofs (D19, [issue #4](https://github.com/anandau/wp-mail-log/issues/4)).
  - [PR #11](https://github.com/anandau/wp-mail-log/pull/11) was squash-merged by Anand as `dc013a5adbcc204e5fdf3a603e6aa7a3fded4e7c`.
  - Codex approved `3b47d585265f77750ae45dba12538f207eb703b6` in round 3 of 3.
  - CI passed 11/11 on the approved head and on the merge commit. CI-fix attempts: 0.
- Proof evidence: 86 proof tests (88-test integration suite), 26 passing correlation scenarios, and 4 known misattributions pinned as failed proofs (split-sequence limitation). The correlation guarantee is withdrawn and production use is blocked under D21.
- Decided: D15 B, D19, D22 C, D23 A.
- Next: Anand decides D20 (accept the ADR-0002 storage candidate) and D21 (Phase 1 use of outcome correlation; options in docs/proofs/PHASE_0B2_REPORT.md §7). Phase 1 ([issue #5](https://github.com/anandau/wp-mail-log/issues/5)) is **not authorized**, and Claude Code must not start it without explicit approval.
- Open: D13 review-reminder packaging; D22 incomplete payloads (Phase 1 planning).
- Constraints: proofs are test-only; the runtime is unchanged; no production schema, migration or real email.

## Recently done
- 2026-12-18: Phase 0B-2 merged to modernization (PR #11, `dc013a5`) after Codex approval at `3b47d58` (round 3); completion recorded (PR #12).
- 2026-12-17: Phase 0B-2 review rounds 1–3 on PR #11:
  - storage identity, schema and fallback fixes;
  - staged correlation checkpoints;
  - split-sequence limitation pinned at every split point.
- 2026-12-17: Phase 0B-1 merged (PR #9, `5d313ae`); completion recorded (PR #10).
