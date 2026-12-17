# Implementation status

Updated 2026-12-17. Initial repository setup checkpoint, not a new production plugin.

- [x] Audited current main at 2605662: PHP runtime, schema, settings, REST, Vue build, Composer prefixing and E2E tests.
- [x] Recorded user-confirmed clean-slate implementation, WP 6.9+, PHP 8.1+, React + TypeScript/native WordPress packages.
- [x] Documented product scope, architecture proposal, technical decisions, roadmap, upgrade tests and AI review workflow.
- [x] Verified baseline CI on commit 7f02d53baaa649df6e717cee16421c5ac2448e68: [run #2](https://github.com/anandau/wp-mail-log/actions/runs/50064575675). All five jobs passed: legacy npm ci/build, PHP 8.1 and 8.4 syntax, WP 6.9/PHP 8.1 and latest WP/PHP 8.4 synthetic upgrade/downgrade/re-upgrade smoke. First run failed before jobs due to workflow validation; fixed in 7f02d53. The passing current smoke compares the unchanged legacy runtime against the baseline, not the not-yet-built replacement.
- [x] Owner authorized Phase 0B-1 (D16) and the `legacy/` layout (D17).
- [ ] Phase 0B-1 ([issue #4](https://github.com/anandau/wp-mail-log/issues/4)), branch `feature/phase-0-scaffold`, PR #9. Review round 1: Codex findings F1 (legacy ignores), F2 (integration-test guard) and F3 (version format) fixed; D16–D18 accepted. Awaiting re-review. Legacy build tooling moved to `legacy/` (bundle reproduced byte-for-byte). Inactive PSR-4 PHP (`Bootstrap\Requirements`, `Admin\AssetManifest`) and React/TypeScript admin entry. Pinned toolchain with committed `composer.lock`/`package-lock.json` (ADR-0004). Locally (PHP 8.5 CLI with an 8.1 platform lock, Node 22.17): `composer check` and `npm run check` pass. Integration tests and the PHP 8.1/8.4 matrix run only in CI. Not yet: wiring into `wp-mail-log.php`, DI composition, any capture/storage/REST code.
- [ ] Phase 0B-2 storage and correlation proofs: not authorized yet.
- [ ] Approved private dependency (review-reminder) packaging.
- [ ] Validate full data and behavior preservation, failure and correlation tests, secure preview and release gates.
- [ ] Phases 1–4: not begun ([#5](https://github.com/anandau/wp-mail-log/issues/5), [#6](https://github.com/anandau/wp-mail-log/issues/6), [#7](https://github.com/anandau/wp-mail-log/issues/7), [#8](https://github.com/anandau/wp-mail-log/issues/8)).

No production runtime changes or schema migrations in this checkpoint. No Docker, wp-cli or disposable database locally; WordPress integration and upgrade smoke run in CI only. Existing production code has known storage length, header, attachment, preview and filtering limitations; do not assume they are solved by these docs. Current version header/readme stable-tag mismatch recorded, not changed.
