# Phase 1 plan: compatibility-preserving capture and observability

Status: proposed plan for owner review ([issue #5](https://github.com/anandau/wp-mail-log/issues/5)). Target: 1.2 candidate. No release is implied.

## Authorization and fixed constraints
- **Authorization.** Anand authorized later phases in `.ai/policy.md` (commit `b79d12c`, 2026-12-18). This plan is the first Phase 1 deliverable. Each checkpoint below gets its own draft PR, Codex review of the exact SHA, green CI and an owner merge.
- **D20.** ADR-0002 companion storage is accepted (revised design: full-row identity key, legacy fallback). Every production schema change or migration still needs Anand's approval before it is implemented. Checkpoint 1C stops for that approval.
- **D21 (c).** Phase 1 shows **no per-email send outcome** (sent, failed or externally handled). Passive correlation (ADR-0003) is not shipped. This changes the wording of issue #5: "status/error tracking" becomes capture status, source and context, plus the optional site-level failure view in D26. It does not mean a per-email outcome.
- **Owner approval is still required** for release, packaging and the WordPress.org version (D14); review-reminder packaging (D13); new capabilities beyond `manage_options`; retention; and any change to legacy rows, schema, settings or sending.
- **Unchanged rules.** No real email, credentials or customer data in tests. Fake transports and disposable WordPress only. Legacy `{prefix}wml_entries` rows, `wml_db_version` and `wpv_wml_settings` are never altered by upgrade, downgrade or uninstall.

## What Phase 1 must preserve (parity matrix)
Derived from the v1.1.6 runtime (`classes/`, `includes/bootstrap.php`, `wp-mail-log.php`). Checkpoint 1A pins each row as a characterization test before anything replaces it.

| Area | v1.1.6 behavior to pin | Known defect (fix only with a recorded decision) |
|---|---|---|
| Capture (`wp_mail` filter, priority 10) | Returns args unchanged. Recipients normalized to `a, b` and passed through `sanitize_email`; subject through `sanitize_text_field`; message through `wp_kses` (post + `style`); string headers stored raw (array headers stored as `''` with a `wpdb::prepare` notice); `attachments` is `'true'`/`'false'`; `attachments_file` holds paths cut from `/uploads/`; `sent_date` local, `captured_gmt` UTC; review-reminder counter incremented | Over-long values (subject > 250, recipients > 100) are rejected under strict SQL mode, so nothing is logged, or silently truncated otherwise (D22 → D25). Paths outside uploads are mangled |
| `POST wml/v1/wml_logs` | Body `startDate`/`endDate` (default last 30 days, compared by date only), `pageSize`, `pageIndex`, `filter[]` (`to_email`/`subject`/`message`; `LIKE`/`NOT LIKE`/`=`/`!=`), `filterRelation` AND/OR. Response `{columns, data[], totalRows, rowCount}`; each row has `id, to_email, subject, message (kses), headers, attachments, sent_date (Y/m/d H:i:s), files`, plus `dataFile[{name,path,exist}]` when files exist | The filter group is not parenthesized (an OR clause escapes the date range); `pageSize` is uncapped; the date filter is not sargable; the body is returned in the list |
| `POST wml/v1/wml_logs/delete` | JSON array of IDs → `{status: passed\|failed, message}`; errors `invalid_ids` 400 | None |
| `POST wml/v1/wml_logs/send_mail` | `id`, `type` resend\|forward, `to_email`, `headers`, `includeAttachment` JSON, multipart uploads. Returns the `wp_mail()` boolean or a string error | Uploads are moved into the uploads root under a `time()` name; stored attachment paths are re-attached on resend without the `realpath` containment check |
| `POST wml/v1/settings` | `callback: wml_save_config` with `deleteLogs`/`deleteDays` saved to `wpv_wml_settings` | The settings are dormant: the cleanup cron is not scheduled. D08: they must stay inactive |
| Permissions | `manage_options` for every route (`rest_forbidden`, 401) | None |
| Admin | Menu slug `wp-mail-log` (icon `dashicons-email-alt`, position 25), screen `toplevel_page_wp-mail-log`, `wml/nav_links` filter, `assets/css/admin.css` on all admin screens | The Vue bundle injects stored HTML with `v-html` (no sandbox) |
| Lifecycle | `dbDelta` runs on `plugins_loaded` when `wml_db_version` ≠ `1.1`; deactivate only clears the unused cleanup cron; there is no uninstall routine, so data is kept | The new runtime must not run `dbDelta` against an existing legacy table (ARCHITECTURE §3) |

Public names kept: slug, main file, `WML_*` constants, text domain `wpv-wml`, route namespace, filter names and option names.

## Checkpoints
Each checkpoint is one draft PR into `modernization`. Each must pass `composer check`, `npm run check` and the integration proofs in CI.

**1A — Legacy parity harness (test-only).** Add characterization tests in `tests/Compatibility`, run against v1.1.6 in disposable WordPress with synthetic fixtures and a fake transport, covering every matrix row: exact stored bytes, REST request and response shapes, error codes, and the known defects pinned as such. The same suite later runs against the new runtime. The runtime is unchanged.

**1B — Core services and v1 adapter (inactive).** Under `src/`:
- `Domain` value objects;
- `Infrastructure/WordPress` legacy repository (query, count and delete) and a capture writer producing byte-identical v1.1.6 rows;
- a `Rest/V1` adapter on shared services.

Not wired into `wp-mail-log.php`. Passes the 1A suite through a test bootstrap that swaps the runtime. Defect fixes, such as filter grouping, page cap and resend containment, need a D27 decision.

**1C — Production companion storage (stops for D20 approval).** Port the proven design from `tests/Proofs/Storage` into `src/`: DDL, locked provisioning with verification, identity-keyed details, deferred-join reads, legacy fallback and bounded orphan sweep. Details hold the attempt UUID, capture time (UTC), source type, slug and confidence, and execution context (from `SourceResolver`). There are no outcome columns (D21). The exact DDL and provisioning trigger go to Anand as a decision request **before** implementation. Before 1F there is no automatic provisioning on live sites.

**1D — v2 read API and isolated preview.** Add `GET wml/v2/logs` (summary only, bounded paging, no body), `GET wml/v2/logs/{id}`, and `DELETE wml/v2/logs/{id}` through the shared delete service. Preview runs in a sandboxed iframe with a restrictive CSP and blocks remote resources. Plus the D26 failure view if approved.

**1E — React admin parity.** Under `admin/src` with `@wordpress/components` (evaluate DataViews on 6.9):
- list, date and conditional filters;
- full view, isolated preview, headers and attachment references;
- delete, resend and forward with recipient confirmation;
- source and context columns; legacy rows show "Not tracked".

Every control must work and be permission-checked; no placeholders. Accessibility and i18n are checked, and Playwright covers behavior rather than Vue selectors.

**1F — Cutover and upgrade gates.** `wp-mail-log.php` gets the platform guard and loads the new runtime. The legacy runtime is removed from the distributable build. Run the full [upgrade plan](UPGRADE_TEST_PLAN.md) matrix:
- upgrade, downgrade and re-upgrade, with row hashes compared;
- empty to 1m rows;
- restricted database user, multisite, concurrency;
- mail non-interference;
- performance budgets.

The ZIP build and package smoke stop for D13 and D14. No release without Anand.

## Decisions to raise (proposed; Anand decides)
- **D25 (from D22): payloads v1.1.6 cannot store.** Options:
  - (a) keep v1.1.6 behavior; the insert fails open, mail is unaffected, and a bounded counter of "not logged" events is shown;
  - (b) truncate and mark incomplete; this conflicts with the no-silent-truncation and no-misleading-replay rules;
  - (c) extended payload storage now, although the roadmap places it in Phase 2.

  Recommendation: (a) in Phase 1, with (c) in Phase 2.
- **D26: failure visibility without correlation.** Options:
  - (a) none in Phase 1;
  - (b) a site-level "recent transport failures" panel from `wp_mail_failed`: bounded, redacted, error code and time only, explicitly **not linked** to log entries.

  Recommendation: (b). It answers "is mail failing?" truthfully.
- **D27: v1 contract defects.** Options:
  - (a) fix the defects marked in the matrix and keep request and response shapes;
  - (b) reproduce them exactly.

  Recommendation: (a). Each fix gets a test that documents the behavior change.
- **D28: issue #5 wording.** Update the issue to match D21 (c): no per-email outcome claims.

## Out of scope for Phase 1
Retention and cleanup (D08: dormant settings stay inactive), export, test email, retry history, extended payloads (Phase 2), analytics, alerts, sandbox (Phase 3), integrations (Phase 4), per-email outcomes (D21), new capabilities, licensing or Pro features (D14).

## Acceptance for Phase 1 as a whole
- Every parity-matrix row passes against the new runtime, or has a recorded decision.
- Historical rows, schema and settings are byte-identical across upgrade, downgrade and re-upgrade.
- Mail args, return values and hook order are unchanged with logging on and off.
- Capture and companion failures never block or alter sending.
- Measured capture overhead and list and detail query budgets are documented.
- Exact-SHA Codex review on each checkpoint, and an owner merge.
