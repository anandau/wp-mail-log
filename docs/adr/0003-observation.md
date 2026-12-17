# ADR-0003: Passive observation and correlation

Status: Proposed.

Core hooks provide no universal mail attempt ID. Consider request-local frame/depth correlation with normalized fingerprint and a unique internal token. Never mutate outbound headers to correlate; do not match by recipient/subject or last insert ID alone. Unknown on ambiguity. WP 6.9 supports embeds and core hooks, third-party SMTP/API may short circuit or queue. Test nested, identical and transformed attempts, failure/short circuit, external/no outcome, plugin storage failures and new site prefix. Successful send is transport-reported only. New outcome features remain blocked pending proof.

## Phase 0B-2 evidence and candidate decision (2026-12-17, still Proposed)
Evidence: [Phase 0B-2 report](../proofs/PHASE_0B2_REPORT.md) §3–§5; prototypes in `tests/Proofs/Correlation/`.

Candidate decision for owner acceptance (D21):
1. Observe on `wp_mail` at `PHP_INT_MAX`. Resolve on `pre_wp_mail` (`PHP_INT_MAX`, short-circuit → `externally_handled`), `wp_mail_succeeded` (`PHP_INT_MIN`, → `sent`) and `wp_mail_failed` (`PHP_INT_MIN`, → `failed`).
2. Correlate a terminal event only with the pending attempt at the same call depth (count of `wp_mail` frames) and the same fingerprint (normalised recipients, subject, message hash, attachments; headers excluded). Anything else is `unknown`; abandoned or unresolved attempts are `unknown/no_terminal_event`.
3. Never modify arguments, return values or headers; never throw into the mail path. Redact addresses and paths from error messages and bound them to 255 characters.
4. Phase 1 must add reconciliation of stale `pending` rows (fatal error or timeout) to `unknown`. Source attribution stays best effort (`medium`/`low` confidence) until integrations provide explicit context.

Accepted limits: `sent` is transport-reported, not delivered. Mail that bypasses `wp_mail()` is invisible. Third-party transports were simulated, not installed.
