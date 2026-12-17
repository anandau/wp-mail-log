# WP Mail Log status

Updated 2026-12-17. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: Phase 0B-1 clean-slate scaffold and dev toolchain ([issue #4](https://github.com/anandau/wp-mail-log/issues/4)), branch `feature/phase-0-scaffold`, [draft PR #9](https://github.com/anandau/wp-mail-log/pull/9) into modernization.
- Round: 0 (first implementation). CI-fix attempts: 0.
- Next: Codex independently reviews PR #9 at the handover SHA (`$ai-review 9`). Then Anand decides on merge and on accepting the ADR-0004 pins.
- Open decisions: ADR-0004 version pins (PHPUnit 9.6; `wp-6.9` @wordpress package set). Phase 0B-2 (storage/correlation proofs) needs separate approval. D13 review-reminder packaging is still open.
- Constraints: new code under src/ and admin/ is inactive (not loaded by wp-mail-log.php). No live site, real data, release, migration or automatic retention.

## Recently done
- 2026-12-17: Phase 0B-1 implemented on PR #9. Legacy tooling moved to legacy/ (D17), inactive PSR-4/React scaffold added, toolchain pinned (ADR-0004); `composer check` and `npm run check` pass locally.
