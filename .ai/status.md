# WP Mail Log status

Updated 2026-12-17. Integration branch modernization, baseline main 2605662 (v1.1.6).
- Active task: none. Phase 0B-1 is complete; no implementation is in progress.
- Last checkpoint: Phase 0B-1 clean-slate scaffold and dev toolchain ([issue #4](https://github.com/anandau/wp-mail-log/issues/4)). [PR #9](https://github.com/anandau/wp-mail-log/pull/9) was squash-merged by Anand as `5d313ae19e992990e47dc58c07859613053e368c`. Codex approved `15e2c07e9a2fca386c4b555dddcf6f8ea065d131` (round 1 of 3). CI passed 10/10 on the approved head and on the merge commit. CI-fix attempts: 0.
- Decisions resolved: D16 B, D17 A, D18 A (ADR-0004 accepted); recorded on PR #9 and in docs/DECISIONS.md.
- Next: Anand decides whether to authorize Phase 0B-2 (companion storage and correlation proofs). Claude Code must not start it before that approval.
- Open: D13 review-reminder packaging.
- Constraints: new code under src/ and admin/ is inactive (not loaded by wp-mail-log.php). No live site, real data, release, migration or automatic retention.

## Recently done
- 2026-12-17: Phase 0B-1 merged to modernization (PR #9, `5d313ae`) after Codex approval at `15e2c07`; F1–F3 fixed in review round 1.
