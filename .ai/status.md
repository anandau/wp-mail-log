# WP Mail Log status

Updated 2026-12-17. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: Phase 0B-2 companion storage and email correlation proofs (D19, [issue #4](https://github.com/anandau/wp-mail-log/issues/4)), branch `feature/phase-0b2-proofs`, [draft PR #11](https://github.com/anandau/wp-mail-log/pull/11) into modernization.
- Round: 2 of 3 (Codex round-1 review `changes_required` at `cf4509d`: F1 and F5 addressed; correlation guarantee withdrawn and blocked for production under D21, with two failed proofs pinned). CI-fix attempts: 0.
- Decided 2026-12-17 (recorded on PR #11 and in docs/DECISIONS.md): D15 B, D20 B, D21 C, D22 C, D23 A.
- Next: Codex re-reviews PR #11 at the round-1 handover SHA (`$ai-review 11`). Then Anand decides D20 (accept ADR-0002) and D21 (how Phase 1 may use outcome correlation, options in report §7), and decides on merge. Round 3 is the last automatic review round.
- Constraints: proofs are test-only; the runtime is unchanged; no production schema, migration or real email. Phase 1 is not authorized.
- Open: D13 review-reminder packaging.

## Recently done
- 2026-12-17: Review round 2 on PR #11: staged correlation checkpoints (pre entry, pre exit, phpmailer_init), two new bypass scenarios, two pinned failed proofs, a real pending-attempt finalization test; ADR-0003 guarantee withdrawn.
- 2026-12-17: Review round 1 on PR #11:
  - full length-framed identity key in list and detail;
  - strict schema and version verification;
  - reader fallback and bounded sweeper;
  - correlation arming (no depth-0 attribution), sink isolation and fixed diagnostics;
  - exact hook/value non-interference comparison;
  - core WP_Hook quirk pinned.
- 2026-12-17: Phase 0B-2 proofs opened as PR #11 (round 0).
- 2026-12-17: Phase 0B-1 merged to modernization (PR #9, `5d313ae`).
