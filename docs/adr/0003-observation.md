# ADR-0003: Passive observation and correlation

Status: Not adopted for Phase 1 (D21 option c, Anand 2026-12-18). Kept as proof evidence.

Core hooks provide no universal mail attempt ID. Consider request-local frame/depth correlation with normalized fingerprint and a unique internal token. Never mutate outbound headers to correlate; do not match by recipient/subject or last insert ID alone. Unknown on ambiguity. WP 6.9 supports embeds and core hooks, third-party SMTP/API may short circuit or queue. Test nested, identical and transformed attempts, failure/short circuit, external/no outcome, plugin storage failures and new site prefix. Successful send is transport-reported only. New outcome features remain blocked pending proof.

## Phase 0B-2 evidence and candidate decision (2026-12-17; not adopted for Phase 1, see D21 below)
Evidence: [Phase 0B-2 report](../proofs/PHASE_0B2_REPORT.md) §3–§5; prototypes in `tests/Proofs/Correlation/`.

Candidate decision for owner acceptance (D21):
1. Observe on `wp_mail` at `PHP_INT_MAX`. Resolve on `pre_wp_mail` (`PHP_INT_MAX`, short-circuit → `externally_handled`), `wp_mail_succeeded` (`PHP_INT_MIN`, → `sent`) and `wp_mail_failed` (`PHP_INT_MIN`, → `failed`).
2. Correlate a terminal event only with the pending attempt at the same call depth (count of `wp_mail` frames) and the same fingerprint (normalised recipients, subject, message hash, attachments; headers excluded). Anything else is `unknown`; abandoned or unresolved attempts are `unknown/no_terminal_event`.
3. Never modify arguments, return values or headers; never throw into the mail path. Redact addresses and paths from error messages and bound them to 255 characters.
4. Phase 1 must add reconciliation of stale `pending` rows (fatal error or timeout) to `unknown`. Source attribution stays best effort (`medium`/`low` confidence) until integrations provide explicit context.

Accepted limits: `sent` is transport-reported, not delivered. Mail that bypasses `wp_mail()` is invisible. Third-party transports were simulated, not installed.

### Round-1 revision (2026-12-17, acceptance deferred: D21 C)
Review round 0 showed that equal call depth does not prove the same invocation. Revised candidate:
- no attribution at depth 0;
- an attempt must be **armed** by `pre_wp_mail` in its own invocation, and a second `pre_wp_mail` for an armed attempt marks it `unknown`;
- terminal events resolve only an armed attempt at the same depth with the same fingerprint;
- start and outcome callbacks are isolated;
- only an allowlisted error code and a fixed summary are stored.

**Narrowed claim:** a positive status is attributed only to an invocation whose `wp_mail` and `pre_wp_mail` hooks were both observed. If both are bypassed, the terminal event is ignored, never attributed.

Pinned limitation: a core `WP_Hook` quirk means any callback on `wp_mail_succeeded` (the observer included, like a no-op) changes which later callbacks run when a callback removes its own running priority.

Evidence: report §3.

### Round-2 revision (2026-12-17): guarantee withdrawn, blocked for production (D21 C)
Review round 1 found sequences in which an aborted attempt inherits a later invocation's success. The prototype now requires stage continuity across five checkpoints: `wp_mail`, `pre_wp_mail` entry and exit, `phpmailer_init`, and the terminal action. A later invocation is detected only when it **repeats** a checkpoint the aborted attempt already passed.

**Split-sequence limitation (review round 2).** Suppose an observed invocation A aborts after passing checkpoints 1..k, and a later invocation B with the same fingerprint at the same depth bypasses exactly checkpoints 1..k. B's remaining checkpoints then complete A's sequence, and A receives B's outcome. This holds for every split point k = 1..4. Each case is pinned as a failed proof in `CorrelationLimitsTest`, which also proves that A really aborted and that the outcome is attached to A's UUID. The round-2 claim that any observable checkpoint in the later call catches the switch is withdrawn.

**This ADR therefore makes no correctness guarantee for positive statuses.** The mechanism must not be used in production (D21, options in report §7).

### Decision (2026-12-18): option (c)
Anand chose option (c) ([D21](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891922)): Phase 1 does not show per-email send outcomes, and passive correlation is not shipped. Option (b), an explicit integration or transport adapter that owns the send, may be proposed later as a separate architecture decision.
