# Decision register

| ID | Decision | Status |
|---|---|---|
| D01 | Minimum WordPress 6.9+ for modernization | Accepted explicitly by Anand |
| D02 | Maintain existing user data and compatibility; no required historical migration | Required product constraint |
| D03 | New integration branch separate from main/develop | Authorized; branch named modernization |
| D04 | Clean-slate SMTP-independent email observability; React + TypeScript + native WordPress packages; Composer PSR-4 PHP | Rebuild and admin stack accepted explicitly by Anand |
| D05 | Keep original table/schema option, companion details keyed by legacy ID | Superseded 2026-12-19 by D34–D36 (ADR-0005) |
| D06 | PHP minimum 8.1+ in rebuilt plugin | Accepted explicitly by Anand |
| D07 | Preserve wml/v1 contract and introduce v2 incrementally | Proposed; secure fixes documented |
| D08 | Retention disabled on upgrade even if dormant old setting is true | Mandatory safety gate for proposed retention |
| D09 | Scope of extended payload and downgrade-safe replay | Open; no silent truncation or replay |
| D10 | Analytics outcome coverage, no historical inference | Required truthfulness rule |
| D11 | Read-only abilities first, opt-in, no raw PII by default | Proposed; separate permission design |
| D12 | Human-coordinated Claude/Codex PR review, owner merge | Proposed based on Webhook Craft |
| D13 | Composer/PSR-4 under src/, dev dependency pinning and review-reminder packaging | PSR-4 and pinned dev toolchain with committed locks accepted (D18, [ADR-0004](adr/0004-toolchain-and-layout.md)); review-reminder packaging still open |
| D14 | Free/Pro allocation, version numbering, timing and release packaging | Open |
| D15 | How to identify stale companion records after IDs reused/restores | Decided by Anand 2026-12-17: **B**, verify full identity on list rows as well as detail. Implemented in 0B-2 round 1 as one length-framed key over all stored columns ([report](proofs/PHASE_0B2_REPORT.md) §2) |
| D16 | Authorize Phase 0B as two checkpoints: 0B-1 scaffold and dev toolchain now, 0B-2 storage/correlation proofs after 0B-1 review | Accepted by Anand 2026-12-17: option B (scaffold, dev toolchain and CI only; 0B-2 stays gated). Recorded on PR #9 |
| D17 | Move legacy build tooling (Vue source, Vite, legacy npm/Composer manifests, Grunt, Playwright) to `legacy/`; root holds the clean-slate manifests | Accepted by Anand 2026-12-17: option A (keep `legacy/` with ignore protections for moved secrets and private dependencies). Recorded on PR #9; see ADR-0004 |
| D18 | Dev toolchain pins: PHPUnit 9.6 and the npm `wp-6.9` @wordpress package set (`@wordpress/scripts` 30.26.2) | Accepted by Anand 2026-12-17: option A. Recorded on PR #9; see ADR-0004 |
| D19 | Authorize Phase 0B-2 storage and correlation proofs (disposable DBs, synthetic fixtures, fake mail; runtime unchanged) | Authorized by Anand 2026-12-17 (issue #4) |
| D20 | Accept ADR-0002 candidate: companion `wml_entry_details` schema, locked verify-then-version provisioning, identity-keyed details, deferred-join reads | Anand 2026-12-17: **B**, require revised schema, fallback and sweep proofs before acceptance. Revised proofs delivered in 0B-2 round 1. Anand 2026-12-18: **accepted** ([D20](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891537)); production schema changes still need approval each time |
| D21 | Accept ADR-0003 candidate: depth + fingerprint correlation on core mail hooks, `unknown` on any ambiguity | Anand 2026-12-17: **C**, defer acceptance pending corrected proofs. After rounds 2–3: staged checkpoints added, but the split-sequence limitation (an aborted attempt completed by a later identical call that bypasses the matching prefix) holds at every split point (4 pinned failed proofs); **guarantee withdrawn, blocked for production**; Phase 1 options in [report](proofs/PHASE_0B2_REPORT.md) §7. Anand 2026-12-18: **option (c)**, no per-email outcomes in Phase 1; passive correlation not shipped; (b) may return as a separate architecture decision ([D21](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891922)) |
| D22 | Phase 1 handling of attempts v1.1.6 cannot store (subject > 250, recipients > 100, array headers lost, non-uploads attachment paths mangled) | Anand 2026-12-17: **C**, decide during Phase 1 planning, keeping payload work gated; relates to D09; resolved by D25 (option D) |
| D23 | Proof CI: restricted DB user, WP 6.9 multisite job, 100k-row measurements, 30-day synthetic `proof-evidence-*` artifacts | Approved by Anand 2026-12-17: **A** |
| D24 | Scope of Phase 1 authorization | Anand 2026-12-18: **A**, Phase 1 plan only; each implementation checkpoint 1A–1F is authorized separately ([PR #16](https://github.com/anandau/wp-mail-log/pull/16)) |
| D25 | Phase 1 capture of payloads v1.1.6 cannot represent (resolves D22) | Superseded 2026-12-19 by D34–D35 (nothing is omitted for size). Was: Anand 2026-12-18: **D**, omit unrepresentable attempts, count omissions without payloads, sending unchanged; refuse replay of known-incomplete records; extended storage deferred to Phase 2 (D09) |
| D26 | Failure visibility without per-email correlation | Anand 2026-12-18: **B**, site-level observed-failure panel, allowlisted codes and timestamps only, not linked to entries; storage needs separate approval |
| D27 | v1 contract defects | Anand 2026-12-18: **A**, fix filter grouping, paging bounds and replay safety with documented tests; preserve v1 request and response fields |
| D28 | Issue #5 wording | Anand 2026-12-18: **A**, Claude updates issue #5 to match D21 (c) and D24–D27 |
| D29 | Delegate checkpoint and phase progression and modernization merges to Claude Code | Approved by Anand 2026-12-18 (`.ai/policy.md`, `AGENTS.md`, commit `16585e4`; [issue #5](https://github.com/anandau/wp-mail-log/issues/5#issuecomment-7832955604)). Merge only after Codex approval of the exact head and green CI; hard stops: release/packaging, production schema and migrations, unresolved reviewer disputes or weakened gates, Free/Pro, pricing, scope, privacy and retention, live actions. Supersedes D24 A |
| D30 | 1C companion details table `{prefix}wml_entry_details` | Withdrawn 2026-12-19 by Claude Code after Anand's storage direction (new table holds everything); never decided. See D34 on [PR #19](https://github.com/anandau/wp-mail-log/pull/19) |
| D31 | 1C counters for emails that could not be logged | Anand 2026-12-19: **B**, a non-autoloaded option, no table ("Don't need table for such extremely rare case"); counts are a lower bound ([PR #19](https://github.com/anandau/wp-mail-log/pull/19)) |
| D32 | 1C storage and cap of D26 observed mail failures | Anand 2026-12-19: **A**, table with codes and times, newest 100 shown, batch-limited pruning ([PR #19](https://github.com/anandau/wp-mail-log/pull/19)) |
| D33 | 1C provisioning and its trigger | Anand 2026-12-19: **A**, activation, first request after an update, admin visits and hourly maintenance ([PR #19](https://github.com/anandau/wp-mail-log/pull/19)) |
| D34 | New primary table `{prefix}wml_emails`: every email stored in full, raw, at a `PHP_INT_MAX` `wp_mail` callback (with embeds, content-keyed migration identity) | Anand 2026-12-19: **A** ([PR #19](https://github.com/anandau/wp-mail-log/pull/19#issuecomment-7860446387)); exact DDL as corrected in review rounds 3–4 |
| D35 | Legacy `wml_entries` read-only after cutover; supersedes D05 and D25 D | Anand 2026-12-19: **B**, old rows that were not copied shown read-only in the main list after the new emails ([PR #19](https://github.com/anandau/wp-mail-log/pull/19#issuecomment-7860446387)) |
| D36 | Upgrade screen: opt-in copy (all, 30 or 7 days) and explicit, confirmed drop of the old table; AGENTS.md rule change; checkpoint 1G | Anand 2026-12-19: **B**, including a CSV download of the old log before deleting ([PR #19](https://github.com/anandau/wp-mail-log/pull/19#issuecomment-7860446387)) |
| D37 | `wml/v1` routes after cutover serve the new table with unchanged fields | Anand 2026-12-19: **A** ([PR #19](https://github.com/anandau/wp-mail-log/pull/19#issuecomment-7860446387)); v1 IDs offset beyond the legacy range, exact range, 64-bit PHP for v1 |
| D38 | Failures shown on emails through the PHP request they happened in (`request_id` on `wml_emails` and `wml_mail_failures`, `mail_calls` on failures) | Anand 2026-12-19: **B**, request markers plus a "Failed" label when the request logged exactly one email; not the "last logged email" approach ([PR #19](https://github.com/anandau/wp-mail-log/pull/19)) |

Accepted decisions and required constraints must not be silently changed. Design candidates are not authorization to implement later phases. Record changes with date and owner rationale in docs/adr/.
