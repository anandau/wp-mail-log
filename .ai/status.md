# WP Mail Log status

Updated 2026-12-17. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: Phase 0B-1 clean-slate scaffold and dev toolchain ([issue #4](https://github.com/anandau/wp-mail-log/issues/4)), branch `feature/phase-0-scaffold`, [draft PR #9](https://github.com/anandau/wp-mail-log/pull/9) into modernization.
- Round: 1 of 3 (Codex round-0 review `decision_required` at fee4529: F1–F3 fixed). CI-fix attempts: 0.
- Next: Codex re-reviews PR #9 at the round-1 handover SHA (`$ai-review 9`). Then Anand decides on merge.
- Decided 2026-12-17: D16 B (0B-1 only), D17 A (`legacy/` layout), D18 A (ADR-0004 pins); recorded on PR #9.
- Open: Phase 0B-2 (storage/correlation proofs) needs separate approval. D13 review-reminder packaging is still open.
- Constraints: new code under src/ and admin/ is inactive (not loaded by wp-mail-log.php). No live site, real data, release, migration or automatic retention.

## Recently done
- 2026-12-17: Review round 1 on PR #9: legacy ignore rules, integration-test guard with subprocess refusal tests, strict version parsing; D16–D18 recorded.
- 2026-12-17: Phase 0B-1 implemented on PR #9. Legacy tooling moved to legacy/ (D17), inactive PSR-4/React scaffold added, toolchain pinned (ADR-0004); `composer check` and `npm run check` pass locally.
