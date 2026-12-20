# WP Mail Log status

Updated 2026-12-20. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: none in progress. Phase 1 checkpoints 1A–1E and 1G are merged into modernization (last: 1G-2, PR #28, `67460a0`). Only 1F (cutover) remains. Inactive runtime: not loaded by `wp-mail-log.php`.
- Authorization: D29 (`16585e4`). Claude Code proceeds through checkpoints 1A–1F and merges into modernization after Codex approves the exact head and CI passes. Hard stops: any DDL beyond the approved 1C proposal (D20), release and packaging (D13, D14), unresolved reviewer disputes or weakened gates, Free/Pro, pricing, scope, privacy and retention, live actions.
- Decided: D15 B, D19, D20, D21 (c), D23 A, D26 B, D27 A, D28 A, D29 (supersedes D24 A), D31 B, D32 A, D33 A, D34 A, D35 B, D36 B, D37 A, D38 B with amendments 1–3, D39 temporary local CI, D40 v1 filters search the stored email, D41 and D42 dev dependencies (delegated) (D05, D25 superseded; D30 withdrawn).
- CI: the repository is temporarily public and GitHub Actions runs again. GitHub CI passed on modernization `67460a0` (run 50589345793, 12/12), covering everything merged under D39. D39 has ended, as its policy says (Actions starts jobs again): required CI is GitHub CI. Substituting local runs again would need fresh authorization from Anand.
- Next: 1F, once Anand decides D14. D13 is decided (A); its key and CI secret are a live action for Anand at 1F.
- Open: D14 version number, timing and release packaging (Free/Pro decided: everything free, no Pro version).
- Constraints: no real email or customer data in tests; disposable databases only.

## Recently done
- 2026-12-20: D14 in part: no Pro version, every feature free, always.
- 2026-12-20: D13 A decided (review-reminder pinned and added at release build time); 1G-2 merged (PR #28, `67460a0`); GitHub CI green on modernization, so D39 has ended.
- 2026-12-20: PR #28 round-0 review (changes_required) addressed: F1 notice dismissal stored per site (user option); F2 the screen keeps stepping while a pause, resume or cancel waits to be applied, and announces it only once applied; F3 an unreadable old log is shown as unreadable with retry, not as absent (`old_log_absent`).
- 2026-12-20: 1G-1 merged (PR #27, `a9f8103`) after Codex approval (round 2); 1G-2 built: notice, screen, CSV link fix.
- 2026-12-20: PR #27 round-1 review (changes_required, F2 only) addressed: a lock query error (not contention) schedules a retry; an unreadable request on an active migration counts as pending.
- 2026-12-20: PR #27 round-0 review (changes_required) addressed: F1 control requests carry IDs and are acknowledged only if unchanged; F2 state changes saved before they take effect, failed saves, reads and exceptions retried; F3 the old-log delete is recorded before the DROP and a repeated delete finishes an interrupted clean-up.
- 2026-12-20: 1E-3 merged (PR #26, `7d03697`) after Codex approval (round 1); 1G-1 built: D36 migration, delete, CSV and routes; 100,000 rows copied in 160 s locally.
- 2026-12-20: PR #26 round-0 review (changes_required) addressed: F1 the editor API test now authenticates with the editor's REST nonce (control: users/me), expects 403 rest_forbidden; anonymous 401 tested separately.
- 2026-12-20: 1E-2 merged (PR #25, `91f27ca`) after Codex approval (round 1); 1E-3 built: 11 browser tests with axe; contrast fix for the default admin scheme.
- 2026-12-20: PR #25 round-0 review (changes_required) addressed: F1 replay notices state only the wp_mail() result, F2 "No active send identified" instead of "Outside any send".
- 2026-12-20: 1E-1 merged (PR #24, `8eb0e7c`) after Codex approval (round 1); 1E-2 started.
- 2026-12-19: PR #24 round-0 review (changes_required) addressed: F1 a full page always offers Older, F2 selections only from the loaded page and locked while loading, F3 per-cell D39 record, F4 D41 dependency record.
- 2026-12-19: 1D-2 merged (PR #23, `2a7a3b6`) after Codex approval (round 2); 1E-1 started.
- 2026-12-19: PR #23 round-1 review (changes_required, F1 remainder) addressed: pages that may hold old rows are placed from an exact count.
- 2026-12-19: PR #23 round-0 review (changes_required, F1) addressed: a cached total never skips reading new emails.
- 2026-12-19: 1D-2 built: preview routes, list measurements (`docs/proofs/PHASE_1D_LIST_MEASUREMENTS.md`); page 1 at 1.5M emails from 6.8 s to under 2 ms.
- 2026-12-19: 1D-1 merged (PR #22, `85d8c2a`) after Codex approval (round 2); 1D-2 started.
- 2026-12-19: PR #22 round-1 review (changes_required, F5) addressed: empty pages keep the counted totals.
- 2026-12-19: PR #22 round-0 review (changes_required) addressed: F1 old log readable without the email table, F2 cached total never hides rows, F3 no paths in attachment metadata, F4 implementation status.
- 2026-12-19: 1C-2 merged (PR #21, `06704a6`) after Codex approval (round 2); 1D-1 started.
- 2026-12-19: GitHub Actions blocked by account billing; Anand approved D39 (temporary local CI).
- 2026-12-19: 1C-1 merged (PR #20, `f76e8e2`) after Codex approval (round 2); 1C-2 started.
- 2026-12-19: PR #20 round-1 review (changes_required, F2 remainder) addressed: overlap tests, F12 failed capture, F11 unlogged-A with identical timestamps.
- 2026-12-19: PR #20 round-0 review (changes_required) addressed: F1 try/finally on every error-suppression change, F2 D32/D34/D38 acceptance tests and measurements.
- 2026-12-19: 1C proposal merged (PR #19, `2b720d6`) after Codex approval at `3554dd5` (round 8); 1C-1 implementation started.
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
