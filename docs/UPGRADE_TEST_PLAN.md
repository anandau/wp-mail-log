# Upgrade and regression test plan

All tests use disposable WordPress and synthetic example.test records; outbound mail short-circuited or fake transport. No production site or SMTP. A green setup smoke alone is not release approval.

## Baseline automated smoke (Phase 0A)
1. Fresh WordPress 6.9 / PHP 8.1, latest WP / PHP 8.4. Activate immutable v1.1.6 from git archive.
2. Seed records containing representative historical subject, HTML, headers, comma-separated attachment paths, time strings, IDs, and dormant retention setting. Save deterministic fingerprint of full rows (sorted by ID), schema and legacy options.
3. Activate candidate from same plugin directory/slug. Compare exact snapshots; capture simulated email via pre_wp_mail fake and check one logged row, unchanged filtered mail args/return. Verify v1 list response and admin-only permissions.
4. Downgrade to immutable v1.1.6, compare historical rows and candidate log, simulate another capture. Re-upgrade and compare again; ensure data and options remain unchanged. No actual retention, delete or resend of stored fixture messages.

## Required before new implementation can replace baseline
- Fresh install and upgrades from representative released versions (including before 1.1 and DB version mismatch) with empty, 100, 10k, 100k and 1m records; immutable original IDs, AUTO_INCREMENT behavior, raw field checksums, schema, options and legacy API contract.
- Delta provisioning: no CREATE permission, interrupted migration, concurrency, deadlock, lock expiry, missing/partial schema, restored/reused IDs, multisite and switch_to_blog. Legacy behavior available; never discard details or leak across tenants.
- Sending: normal core success/failure with fake transport, short circuit true/false/queue, third-party adapters, nested/identical messages, filtered args, null/arrays/large bodies/recipients, failure hooks, attachment path/inline images, storage failures. Assert inputs/outputs and recipient/transport unchanged; no false correlation.
- v1 and v2 REST authorized/unauthorized, object restrictions, count/pagination/filter OR/date boundaries, body not returned in v2 list, attachment traversal denied and no remote resource requests in preview.
- Explicit deletion (shared service), retention consent (dormant legacy true must do nothing), batch boundaries, orphan identity safety, privacy future-only, exports/retry safely disabled for incomplete/redacted records.
- Clean installable package and activation/deactivate/reactivate, downgrade and re-upgrade, no accidental asset globals or missing native WP dependencies, frontend accessibility, UI parity/Playwright. Existing Vue-specific selectors are baseline fixtures, migrate to behavioral contracts for React.
- Performance: benchmark capture latency, SQL queries, memory, upgrade lock/time and list/detail query budgets on large fixtures. Document thresholds based on measurements.
- Later: supported SMTP adapter and WooCommerce/HPOS/form event matrix, alert dedup/loop, sandbox guard, ability auth and per-recipient delivery semantics. Test no plugin dependencies on a vanilla site.
