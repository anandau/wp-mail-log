# Implementation status

Updated 2026-12-18. Phase 0A baseline, Phase 0B-1 scaffold and Phase 0B-2 proofs complete; not a new production plugin.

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
- [x] Phase 0B-2 companion storage and email correlation proofs (D19, [issue #4](https://github.com/anandau/wp-mail-log/issues/4)): complete as **proof evidence only**. [PR #11](https://github.com/anandau/wp-mail-log/pull/11) squash-merged by Anand into modernization on 2026-12-18 as `dc013a5adbcc204e5fdf3a603e6aa7a3fded4e7c`.
  - Independent review: Codex `approved` at `3b47d585265f77750ae45dba12538f207eb703b6` (**round 3 of 3**). Rounds:
    - round 0 at `9d0e0db`: F1–F9;
    - round 1 at `cf4509d`: F1 and F5;
    - round 2 at `b898760`: F1 (split-sequence limitation) and F10.

    All addressed. Round 3 raised only F11 (this status entry), fixed here.
  - CI: all 11 jobs passed on the approved head ([run 50125587582](https://github.com/anandau/wp-mail-log/actions/runs/50125587582)) and on the merge commit ([run 50127456151](https://github.com/anandau/wp-mail-log/actions/runs/50127456151)). That includes WP 6.9/PHP 8.1 single-site with measurements, WP 6.9 multisite, and latest WordPress (7.2)/PHP 8.4.
  - Test counts on the approved head:
    - integration suite: 88 tests, of which **86 are proof tests** (`tests/Integration/Proofs/`) and 2 are the Phase 0B-1 admin-asset tests; single-site skips 1 (the multisite-only proof), and multisite runs all 88;
    - unit suite: 48 tests.
  - Correlation evidence is kept separate:
    - **26 passing scenarios** in the matrix, with zero wrong correlations and identical hook order, filter values and messages with logging off and on;
    - **4 known misattributions**, pinned as failed proofs in `CorrelationLimitsTest`, one per split point (the split-sequence limitation).

    The ADR-0003 guarantee for positive statuses is withdrawn, and production use is blocked under D21.
  - Decisions resolved: D15 B (full identity in lists), D19 (authorization), D22 C, D23 A (proof CI).
  - Delivered: test-only prototypes (`tests/Proofs/`), the proofs, the [Phase 0B-2 report](proofs/PHASE_0B2_REPORT.md), and the ADR-0002/0003 appendices. The runtime is unchanged; no production schema, migration or real email.
- [x] Owner decisions after 0B-2 (Anand, 2026-12-18):
  - **D20**: ADR-0002 storage design accepted ([D20](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891537)); production schema changes still need approval each time;
  - **D21**: option (c), no per-email send outcomes in Phase 1 ([D21](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891922)); ADR-0003 is not adopted for Phase 1.
- [x] Phase 1 ([#5](https://github.com/anandau/wp-mail-log/issues/5)): authorized in `.ai/policy.md`; progression delegated under D29 (`16585e4`). [Phase 1 plan](PHASE_1_PLAN.md) merged (PR #16, `e37d425`).
  - [x] 1A legacy parity harness (test-only): 55 characterization tests in `tests/Integration/Parity/` against the unchanged v1.1.6 runtime (capture and the conditional review-reminder counter, the four `wml/v1` routes including every filter field and operator and the failure envelopes, permissions, admin menu, navigation and assets, table lifecycle). Each assertion group is mutation-checked against the legacy code. Fixtures are created outside the test transaction, so no test state leaks. Behavior that D25 or D27 changes is pinned in `parity-change-d25` / `parity-change-d27` groups. Accepted multipart uploads in `send_mail` are not characterized in-process (`move_uploaded_file()` needs a real upload); the extension check before the move is pinned, and upload handling is replaced under D27. Runtime unchanged. Merged (PR #17, `71943df`) after Codex approval at `8c4a7f6` (round 1).
  - [x] 1B core services and v1 adapter (inactive), [PR #18](https://github.com/anandau/wp-mail-log/pull/18), `src/` capture, legacy repository, v1 routes, D25 omissions (in-memory counters until 1C) and D27 fixes. Site-scoped uploads resolution, core-equivalent header filtering, verified table provisioning. All parity tests pass against both runtimes, except 12 legacy-only cases: 9 replaced by D25/D27 decision tests, 3 admin cases deferred to 1E. Each review fix with an independent code path was mutation-checked by reverting it; the restored `totalRows` assertion for escaped `LIKE` filters (round 1 F5) was not, because the list and count queries share one filter clause. Not wired into `wp-mail-log.php`. Merged (PR #18, `33dca05`) after Codex approval at `f2dc9b6` (round 3).
  - [x] 1C production storage: [proposal](PHASE_1C_STORAGE.md) merged (PR #19, `2b720d6`) after Codex approval at `3554dd5`; all decisions made (D31 B, D32 A, D33 A, D34 A, D35 B, D36 B, D37 A, D38 B with amendments 1–3; [ADR-0005](adr/0005-primary-email-store.md) accepted). 1C-1 (store tables, provisioning, raw capture, omission counts, failure observation; inactive) merged (PR #20, `f76e8e2`) after Codex approval (round 2). 1C-2 (v1 routes over `wml_emails` with offset IDs, legacy repository read-only, D25 size checks removed; inactive) merged (PR #21, `06704a6`) after Codex approval (round 2).
  - [x] 1D v2 read API and isolated preview, in two parts (both inactive):
    - [x] 1D-1, the `wml/v2` read routes (list of new emails then old rows not copied, detail, delete, read-only old-row detail, D38 marks and filters, failure panel with D31 counts): merged (PR #22, `85d8c2a`) after Codex approval (round 2). GitHub Actions is blocked by account billing; checks ran locally under D39.
    - [x] 1D-2, the isolated preview (sandboxed `text/html` document with a strict CSP) and the `EXPLAIN` plans at 100,000 and 1,000,000 rows, with the list paged through a deferred join on `created_gmt` ([measurements](proofs/PHASE_1D_LIST_MEASUREMENTS.md)): merged (PR #23, `2a7a3b6`) after Codex approval (round 2), with a full local CI run under D39.
  - [x] 1E React admin, in three parts (all inactive):
    - [x] 1E-1, the admin page (v1.1.6 menu, top bar and stylesheet; the React bundle on its own screen) and the list, filters, "Newer"/"Older" paging, full view with the sandboxed preview, and delete: merged (PR #24, `8eb0e7c`) after Codex approval (round 1), with a full local CI run under D39.
    - [x] 1E-2, resend and forward (v2 routes), the failure panel and D31 counts, the failure filter and the readme note: merged (PR #25, `91f27ca`) after Codex approval (round 1), with a full local CI run under D39.
    - [x] 1E-3, Playwright end-to-end and accessibility tests in CI (new `e2e` job; D42 dependencies): merged (PR #26). axe found the components' default accent below 4.5:1 on the admin's grey backgrounds; the screen now uses core's link colours in the default scheme.
  - [x] 1G (upgrade screen, migration, delete), in two parts:
    - [x] 1G-1, backend: migration service with cron and screen runners, pause, resume and cancel, confirmed delete of the old table, CSV download, screen numbers, `wml/v2` routes, and the D36 tests: merged (PR #27, `a9f8103`) after Codex approval in round 2. Old-table reads now report a failed query as a failure (`wpdb::get_results()` returns an empty array for both). Measured locally (MySQL 8.0 with default settings, Colima VM, each statement committed as in production): 100,000 old rows of about 1 KB copied in 160 s (about 620 rows per second), in 9 cron runs of 20 s.
    - [x] 1G-2, the admin notice and upgrade screen: merged (PR #28, `67460a0`) after Codex approval in round 1. Also fixes the 1G-1 CSV link, which `wp_nonce_url()` HTML-escaped (`&amp;`) so the download was refused; found by the new browser test.
  - [x] 1F cutover and release build, in two parts:
    - [x] 1F-1, the cutover: `wp-mail-log.php` checks PHP 8.1+ and WordPress 6.9+ (otherwise an admin notice; nothing loaded, mail and the old log untouched), then loads the rebuilt runtime with its own autoloader (D44). The v1.1.6 runtime stays in the repository for parity tests but is never shipped (`.gitattributes`). Merged (PR #33, `3f7cacf`) after Codex approval in round 0 at `354d220`, GitHub CI 14/14 (run 50602917143): upgrade v1.1.6 → 2.0 in place, downgrade and re-upgrade on WP 6.9/PHP 8.1 and latest/PHP 8.4; unsupported-platform guard on WP 6.9/PHP 7.4 and WP 6.8/PHP 8.1; e2e on a real v1.1.6 upgrade. **From here the runtime described above is the one the plugin loads**; the "inactive" notes on earlier checkpoints describe them when they merged.
    - [x] 1F-2, the release build: `bin/build-package.sh` (ZIP from `git archive` plus the compiled admin bundle; with the D13 pinned review reminder in the release job), package smoke on the built ZIP (fresh install, and v1.1.6 updated in place), a `package` CI job on every PR, and the tag-triggered `release` workflow that attaches the ZIP to a GitHub release. Anand tags, runs the beta and publishes to WordPress.org (D14). Merged (PR #34, `33d574d`) after Codex approval in round 1 (round 0 asked for a committed `release/composer.lock`).
    - [x] Release: `release-check-3` dry run passed after PR #36 (`bcc1e97`: Composer fetches the private reminder over SSH with the deploy key). `v2.0.0-beta.1` tagged by Anand's instruction and released on GitHub as a pre-release; beta running.
    - [x] `2.0.0-beta.2` (D47, PR #44, `45fa409`), without the side panel; Anand tags `v2.0.0-beta.2`. It contains:
      - [x] PR #37 (`a62f26b`): the old-log screen says when every old email is in the new log and stops offering a copy; deleting a copy clears the cached old-log numbers.
      - [x] PR #38 (`cef8774`): a browser test screenshots every screen and state (37) as a CI artifact; two of the 17 test-only states use a cookie that pretends the site runs WordPress 6.8.3.
      - [x] D46, PR #39 (`71fcdbf`): the on-screen "Logged" delivery note is removed; the readme FAQ keeps the explanation.
      - [x] D45 new email list layout, in slices:
        - [x] PR #40 (`917d35c`): `wml/v2/logs` `search` (To or Subject contains, AND-ed with the rest) and `status` (`all`, `logged`, `failed`, `old`); Codex approved in round 1.
        - [x] PR #41 (`57d147f`): the screen: search box, status tabs, folded filter builder with every 1.1.6 date preset and chips, row actions, Bulk actions menu, failure banner, filters in the page address, menu label "Email Logs"; Codex approved in round 1.
        - [x] PR #42 (`d68bcff`), bulk resend: Resend in the Bulk actions menu, at most 50 at once; every recipient starts unticked, one "Send to all original recipients" box, any address can be unticked (D27 still applies); skipped emails say why; sent one at a time through the single-resend route, with a result per email.
        - The side panel is not in beta.2 (see the next item).
    - [x] After beta.2 (beta.3):
      - [x] PR #43 (`e2bbdc8`): side panel, the last D45 slice; Codex approved in round 1.
      - [x] PR #45 (`52b6714`): screenshots of the bulk resend dialog and its results.
      - [x] PR #46 (`5f2ba0b`): tab separators and row checkbox alignment; Codex approved in round 0.
      - [x] PR #47 (`1a3e286`): D48 old-table migration wizard (Review, Migrate, Clean up, Done; "old table" / "new table" wording); Codex approved in round 1.
      - [x] `2.0.0-beta.3` (D49, PR #48, `854b26f`); Anand tagged `v2.0.0-beta.3`, released on GitHub as a pre-release.
- [x] Private dependency (review-reminder) packaging: D13 A decided 2026-12-20 (pinned version added at release build time); built in 1F-2. Needs Anand's read-only deploy key (docs/RELEASING.md).
- [ ] Before 2.0.0 final (after Phase 2, D51 C): Anand's beta testing on real sites (`docs/UPGRADE_TEST_PLAN.md`), then the 2.0.0 bump, merge to `main` and WordPress.org upload (Anand).
- [x] Phase 2 ([#6](https://github.com/anandau/wp-mail-log/issues/6)): built and complete 2026-12-22 (PR #56); the items after it are beta feedback. Authorized (D50, 2026-12-21); [plan](PHASE_2_PLAN.md) merged (PR #49, `5d4a705`); D51 C (2.0.0 ships after Phase 2), D52–D57 A, D56 DDL amendment approved.
  - [x] 2A + 2B: Settings screen with the test email (PR #50, `26a553f`).
  - [x] 2C: CSV export of the email log (PR #51, `aaab8b0`).
  - [x] 2D: automatic clean-up (PR #52, `d302930`).
  - [x] 2E: privacy rules for future emails (PR #53, `c5f2c94`).
  - [x] 2F: resend history (PR #54, `9baaa3d`).
  - [x] 2G: attachment states (PR #55, `9f694c4`).
  - [x] Phase 2 gates: resend history beta.3 round trip (`tests/compatibility/replay-roundtrip.php`) and resend history browser check (PR #56, `261e5ae`).
  - [x] `2.0.0-beta.4` (D58, PR #57, `2051cb7`); Anand's instruction tagged `v2.0.0-beta.4`, released on GitHub as a pre-release.
  - [x] beta.4 QA fixes QA-1 to QA-6 (PR #58, `741e7c3`).
  - [x] Beta test team findings (PR #59, `a252da5`): faster recipient filters, D59 old-table skip, Old table tab, detail panel buttons.
  - [x] `2.0.0-beta.5` (D60, PR #60, `77fbb4a`); tagged `v2.0.0-beta.5` at Anand's request, released on GitHub as a pre-release.
  - [x] beta.5 test report: search terms with a space and the To "is" filter (PR #61, `1202dbe`).
  - [x] `2.0.0-beta.6` (D61, PR #62, tag `v2.0.0-beta.6`).
  - [x] Native pagination above and below the list, Refresh icon (D62, PR #63).
  - [x] beta.6 feedback 1/3: detail panel tabs and fixed footer, Where label, empty results (D63, PR #64; `npm run check` 113 tests, CI 15/15).
  - [x] beta.6 feedback 2/3: Source and Status filter fields (D65, PR #66, `7dd23b9`; Codex approved in round 1).
  - [x] beta.6 feedback 3/3: forward uploads and attachment viewing (D64 with amendments 1 and 2, PR #67, `70d00e7`; Codex approved in round 3 after the F7 escalation).
  - [x] Privacy skip counts kept for digit-only rule IDs and read and written past the option cache (issue #65, PR #68, `628badb`).
  - [ ] `2.0.0-beta.7` (D66): version PR; tag `v2.0.0-beta.7` needs Anand's go-ahead.
- [ ] Phases 3–4: not begun ([#7](https://github.com/anandau/wp-mail-log/issues/7), [#8](https://github.com/anandau/wp-mail-log/issues/8)).

Since 1F-1 the plugin loads the rebuilt runtime. Phase 0B-2 proofs were also run locally against a disposable MySQL 8.0.35 (own data directory and port, started from LocalWP binaries, no site touched), which was stopped and deleted afterwards. CI is the reproducible environment. Existing production code has known storage length, header, attachment, preview and filtering limitations; do not assume they are solved by these docs. Current version header/readme stable-tag mismatch recorded, not changed.
