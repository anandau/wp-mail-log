# WP Mail Log status

Updated 2026-12-19. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: Phase 1 checkpoint 1C, production storage ([issue #5](https://github.com/anandau/wp-mail-log/issues/5)), on `feature/phase-1c-schema-decision`, [PR #19](https://github.com/anandau/wp-mail-log/pull/19): [proposal](../docs/PHASE_1C_STORAGE.md) revision 2 after Anand's 2026-12-19 storage direction (new primary table `wml_emails`, read-only old log, opt-in migration and delete), decision requests D31–D37 (D30 withdrawn), proposed ADR-0005. Hard stop under D20: nothing is implemented until Anand decides.
- Authorization: D29 (`16585e4`). Claude Code proceeds through checkpoints 1A–1F and merges into modernization after Codex approves the exact head and CI passes. Hard stops: 1C production schema (D20), release and packaging (D13, D14), unresolved reviewer disputes or weakened gates, Free/Pro, pricing, scope, privacy and retention, live actions.
- Decided: D15 B, D19, D20, D21 (c), D23 A, D25 D (resolves D22), D26 B, D27 A, D28 A, D29 (supersedes D24 A).
- Next: Codex review round 8 (authorized by Anand 2026-12-19) of the F12 correction (D38 amendment 3); after approval and green CI, Claude Code implements 1C on PR #19.
- Open: D13 review-reminder packaging; D14 release and packaging.
- Constraints: no real email or customer data in tests; disposable databases only.

## Recently done
- 2026-12-19: round-7 F12 corrected; Anand approved D38 amendment 3.
- 2026-12-19: round-6 F11 corrected; Anand approved D38 amendment 2 (`call_no`, `mail_calls` dropped).
- 2026-12-19: round-5 F9/F10 corrected (open_call send-order tracking; created_gmt, email_id total order).
- 2026-12-19: Anand decided D38 B (request-linked failure markers); round 5 authorized.
- 2026-12-19: Anand decided D31 B, D32 A, D33 A; all 1C storage decisions made.
- 2026-12-19: Anand decided D34 A, D35 B, D36 B, D37 A; ADR-0005 accepted, ADR-0002 superseded, AGENTS.md storage rule updated; round-4 F4/F6 corrected.
- 2026-12-19: Codex round-3 findings F4–F8 on PR #19 corrected (content-keyed migration identity, embeds column, offset v1 IDs, narrowed capture claim, exact migration completion).
- 2026-12-19: 1C proposal revision 2 on PR #19 (Anand's direction: every email in a new table, old log read-only, opt-in copy or delete); D30 withdrawn, D34–D37 added, ADR-0005 proposed.
- 2026-12-18: 1C storage proposal on PR #19 revised after Codex rounds 0–2 (failure codes, retention from actual rows, batch-limited pruning, D33 first-visit limit).
- 2026-12-18: Phase 1B merged (PR #18, `33dca05`) after Codex approval at `f2dc9b6` (round 3).
- 2026-12-18: Phase 1A merged (PR #17, `71943df`) after Codex approval at `8c4a7f6`.
- 2026-12-18: D29 approved (policy `16585e4`): progression and modernization merges delegated to Claude Code within hard stops.
- 2026-12-18: Phase 1 plan merged (PR #16, `e37d425`) after Codex approval at `c8a6338`; D24–D28 decided.
