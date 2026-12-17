# Implementation status

Updated 2026-12-17. Phase 0A baseline and Phase 0B-1 scaffold complete; not a new production plugin.

- [x] Audited current main at 2605662: PHP runtime, schema, settings, REST, Vue build, Composer prefixing and E2E tests.
- [x] Recorded user-confirmed clean-slate implementation, WP 6.9+, PHP 8.1+, React + TypeScript/native WordPress packages.
- [x] Documented product scope, architecture proposal, technical decisions, roadmap, upgrade tests and AI review workflow.
- [x] Verified baseline CI on commit 7f02d53baaa649df6e717cee16421c5ac2448e68: [run #2](https://github.com/anandau/wp-mail-log/actions/runs/50064575675). All five jobs passed: legacy npm ci/build, PHP 8.1 and 8.4 syntax, WP 6.9/PHP 8.1 and latest WP/PHP 8.4 synthetic upgrade/downgrade/re-upgrade smoke. First run failed before jobs due to workflow validation; fixed in 7f02d53. The passing current smoke compares the unchanged legacy runtime against the baseline, not the not-yet-built replacement.
- [x] Phase 0B-1 clean-slate scaffold and dev toolchain ([issue #4](https://github.com/anandau/wp-mail-log/issues/4)): complete. [PR #9](https://github.com/anandau/wp-mail-log/pull/9) squash-merged by Anand into modernization on 2026-12-17 as `5d313ae19e992990e47dc58c07859613053e368c`.
  - Independent review: Codex `approved` at `15e2c07e9a2fca386c4b555dddcf6f8ea065d131` (round 1). Round 0 at `fee4529` found F1 (legacy ignores), F2 (integration-test guard) and F3 (version format); all were fixed in round 1.
  - CI: all 10 jobs passed on the approved head ([run 50099858189](https://github.com/anandau/wp-mail-log/actions/runs/50099858189)) and on the merge commit ([run 50101828701](https://github.com/anandau/wp-mail-log/actions/runs/50101828701)). Jobs: legacy build and bundle reproducibility, admin JS checks, PHP 8.1/8.4 quality and syntax, WP 6.9/PHP 8.1 and latest/PHP 8.4 integration, and both upgrade/rollback smokes.
  - Decisions resolved: D16 B (0B-1 scaffold, toolchain and CI only), D17 A (legacy tooling in `legacy/`), D18 A (ADR-0004 pins: PHPUnit 9.6, `wp-6.9` @wordpress set). ADR-0004 accepted.
  - Delivered: legacy build tooling in `legacy/` (bundle reproduced byte-for-byte); inactive PSR-4 PHP (`Bootstrap\Requirements`, `Admin\AssetManifest`) and React/TypeScript admin entry; pinned toolchain with committed `composer.lock`/`package-lock.json`; guarded WordPress integration suite.
  - Not included: wiring into `wp-mail-log.php`, DI composition, and any capture, storage or REST code.
- [ ] Phase 0B-2 storage and correlation proofs (D19), [PR #11](https://github.com/anandau/wp-mail-log/pull/11). Review round 2 (Codex round 0 at `9d0e0db`: F1–F9 fixed; Codex round 1 at `cf4509d`: F1 and F5 addressed; Codex round 2 at `b898760`: split-sequence limitation documented and pinned at every split point, F10 failed-proof preconditions; correlation guarantee withdrawn and blocked for production under D21). Decided: D15 B, D20 B, D21 C, D22 C, D23 A. Awaiting re-review.
  - Test-only prototypes in `tests/Proofs/`; proofs in `tests/Integration/Proofs/` against disposable MySQL with real DDL, the unmodified v1.1.6 classes and a fake mailer.
  - 86 integration proofs (single-site and multisite), including 26 correlation scenarios and 4 pinned failed proofs (one per split point) with exact hook-order and filter-value comparison, plus mutation checks.
  - Results: [Phase 0B-2 report](proofs/PHASE_0B2_REPORT.md). The runtime is unchanged; no production schema or migration.
- [ ] Approved private dependency (review-reminder) packaging.
- [ ] Validate full data and behavior preservation, failure and correlation tests, secure preview and release gates.
- [ ] Phases 1–4: not begun ([#5](https://github.com/anandau/wp-mail-log/issues/5), [#6](https://github.com/anandau/wp-mail-log/issues/6), [#7](https://github.com/anandau/wp-mail-log/issues/7), [#8](https://github.com/anandau/wp-mail-log/issues/8)).

No production runtime changes or schema migrations in this checkpoint. No Docker, wp-cli or disposable database locally; WordPress integration and upgrade smoke run in CI only. Existing production code has known storage length, header, attachment, preview and filtering limitations; do not assume they are solved by these docs. Current version header/readme stable-tag mismatch recorded, not changed.
