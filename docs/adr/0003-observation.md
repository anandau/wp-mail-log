# ADR-0003: Passive observation and correlation

Status: Proposed.

Core hooks provide no universal mail attempt ID. Consider request-local frame/depth correlation with normalized fingerprint and a unique internal token. Never mutate outbound headers to correlate; do not match by recipient/subject or last insert ID alone. Unknown on ambiguity. WP 6.9 supports embeds and core hooks, third-party SMTP/API may short circuit or queue. Test nested, identical and transformed attempts, failure/short circuit, external/no outcome, plugin storage failures and new site prefix. Successful send is transport-reported only. New outcome features remain blocked pending proof.
