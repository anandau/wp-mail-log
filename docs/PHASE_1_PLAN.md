# Phase 1 plan: compatibility-preserving capture and observability

Status: plan for owner review ([issue #5](https://github.com/anandau/wp-mail-log/issues/5)). Target: 2.0.0 (D14). No release is implied. Reconciled with the immutable v1.1.6 baseline `2605662`.

## Authorization and fixed constraints
- **Authorization (D29).** Anand authorized later phases in `.ai/policy.md` and, with D29 (`16585e4`, 2026-12-18, superseding D24 A), delegated checkpoint-by-checkpoint progression: Claude Code proceeds through 1A–1F in order and may merge each checkpoint PR into `modernization` after Codex approves the exact head and all CI passes. It stops only at the policy's hard stops, including the 1C schema approval (D20) and the 1F packaging and release approvals (D13, D14).
- **D20.** ADR-0002 companion storage is accepted (revised design: full-row identity key, legacy fallback). Every production schema change or migration, including any new storage for D25 counters or D26 failures, needs Anand's approval before it is implemented.
- **D21 (c).** Phase 1 shows **no per-email send outcome** (sent, failed or externally handled). Passive correlation (ADR-0003) is not shipped.
- **Owner approval is still required** for:
  - each release itself: tagging, the beta and WordPress.org publishing are Anand's (D14 decides how: beta first, GitHub builds the ZIP, Anand publishes);
  - new capabilities beyond `manage_options`;
  - retention;
  - any change to legacy rows, schema, settings or sending.
- **Unchanged rules.** No real email, credentials or customer data in tests. Fake transports and disposable WordPress only. Legacy `{prefix}wml_entries` rows, `wml_db_version` and `wpv_wml_settings` are never altered by upgrade, downgrade or uninstall.

## Storage change (decided 2026-12-19: D31 B, D32 A, D33 A, D34 A, D35 B, D36 B, D37 A, D38 B)
Anand decided on 2026-12-19:
- every email is logged in full in a new table, `wml_emails`;
- the old table becomes read-only, and its rows that were not copied appear read-only in the main list after the new emails;
- an upgrade screen offers to copy all, 30 or 7 days of the old log, a CSV download, or a confirmed delete with a downgrade warning;
- `wml/v1` serves the new table, with offset IDs.

Details: [Phase 1C storage](PHASE_1C_STORAGE.md) and [ADR-0005](adr/0005-primary-email-store.md).

This supersedes:
- D25 D below (nothing is omitted for size);
- the companion details design (ADR-0002, D05);
- the capture row of the parity matrix (capture writes `wml_emails`; the v1.1.6 row format applies only to the read-only old rows);
- the "never altered" rule for the legacy table, which now allows only the admin-chosen copy and drop of D36 (AGENTS.md updated).

The sections below keep their 2026-12-18 wording as history.

## Owner decisions applied (2026-12-18)
- **D25 D: unrepresentable payloads.** The candidate does not write a row it cannot represent faithfully in the v1.1.6 schema. It counts the omission without storing any payload, and sending is unchanged. Extended storage is deferred to Phase 2. This replaces the v1.1.6 lossy behaviors, two of which still insert a row:
  - over-long subject (> 250) or recipients (> 100): `wpdb` rejects the insert before SQL, and the attempt is silently dropped;
  - array headers: stored as `''`, an inserted but incomplete row;
  - attachment paths outside `/uploads/`: mangled (`/tmp/generated/invoice.pdf` → `erated/invoice.pdf`), an inserted but incomplete row.

  Representability is checked **before** the insert. Insert failures (database errors) are counted separately from omissions. Counters are bounded: per-reason totals and a last-seen time only, with no recipients, subjects or bodies. Their storage is part of the 1C schema approval.
- **Replay of known-incomplete records (D25 D, D27 A).** Resend and forward are refused for any record the candidate can identify as incomplete (attachment reference outside uploads, or a missing attachment file). This applies even when companion storage is missing, because the check reads the legacy row itself. Rows written by v1.1.6 with array headers cannot be distinguished from rows that had no headers, and are treated as headerless (see the resend rules below).
- **D26 B: site-level failure panel.** Observed `wp_mail_failed` events are recorded as an allowlisted error code and a timestamp only. They are bounded, never linked to log entries, and labelled "observed mail failures" (they include pre-transport errors). Storage needs separate approval in 1C.
- **D27 A: v1 contract.** Fix filter grouping, paging bounds and replay safety, each with a test documenting the change. Every v1 request parameter and response field is preserved. Security protections (below) are mandatory under any option.
- **D28 A.** Claude updates issue #5 wording to match D21 (c) and these decisions, preserving all other gates.

## What Phase 1 must preserve (parity matrix)
Derived from `2605662` (`classes/`, `includes/bootstrap.php`, `wp-mail-log.php`). Checkpoint 1A pins each row as a characterization test. The "Change" column lists only behavior that a recorded decision changes. Everything else must stay identical.

| Area | v1.1.6 behavior to pin | Change (decision) |
|---|---|---|
| Capture (`wp_mail` filter, priority 10) | Returns args unchanged. Recipients normalized to `a, b` and passed through `sanitize_email`; subject through `sanitize_text_field`; message through `wp_kses` (post + `style`); string headers stored raw; `attachments` is `'true'`/`'false'`; `attachments_file` holds paths cut from `/uploads/`; `sent_date` local, `captured_gmt` UTC. The review-reminder counter increments only when the insert returns an ID **and** the prefixed `ReviewReminder` class exists | Unrepresentable attempts are omitted and counted, not dropped silently or stored lossily (D25 D) |
| `POST wml/v1/wml_logs` | Body `startDate`/`endDate` (default last 30 days, compared by date only), `pageSize`, `pageIndex`, `filter[]` (`to_email`/`subject`/`message`; `LIKE`/`NOT LIKE`/`=`/`!=`), `filterRelation` AND/OR. Response `{columns, data[], totalRows, rowCount}`. Each row has `id, to_email, subject, message (kses), headers, attachments, sent_date (Y/m/d H:i:s), files`. When files exist it also has `dataFile[{name,path,exist}]`, including references whose file is gone (`exist: false`) | Filter clauses grouped in parentheses so OR cannot escape the date range; `pageSize` bounded (D27 A). The `message` field **stays** in the v1 list (contract); body-free listing is v2 only |
| `POST wml/v1/wml_logs/delete` | JSON array of IDs → `{status: passed\|failed, message}`; `invalid_ids` 400 for an empty or invalid list | None |
| `POST wml/v1/wml_logs/send_mail` | `id`, `type` resend\|forward, `to_email`, `headers`, `includeAttachment` JSON, multipart uploads. Mixed responses: `'Invalid ID'`, `'File not found'` and `'File type not allowed'` as 200 strings; `not_found` 404; `invalid_type` and `invalid_email` 400; otherwise the `wp_mail()` boolean. **Forward** reuses the stored headers (default `Content-Type: text/html`) and only `includeAttachment` files. **Resend** re-attaches all stored files and uses request headers | Replay safety (D27 A), see below. Response types and codes are kept |
| `POST wml/v1/settings` | Only `callback: wml_save_config` (`invalid_callback` 400 otherwise); saves `deleteLogs`/`deleteDays` to `wpv_wml_settings` | None. The settings stay dormant (D08) |
| Permissions | `manage_options` for every route; `rest_forbidden` 401 | Object checks added for replay (below) |
| Admin | Menu slug `wp-mail-log` (`dashicons-email-alt`, position 25), screen `toplevel_page_wp-mail-log`, `wml/nav_links` filter, `assets/css/admin.css` on all admin screens | Stored HTML is never injected (isolated preview, 1D/1E) |
| Lifecycle | `dbDelta` runs on `plugins_loaded` when `wml_db_version` ≠ `1.1`. Activation and deactivation hooks are **not registered** (commented out), so the cleanup callback is never scheduled or cleared. No uninstall routine, so data is kept | The candidate never runs `dbDelta` against an existing legacy table and never marks an existing or unverified table current (ARCHITECTURE §3) |

Public names kept: slug, main file, `WML_*` constants, text domain `wpv-wml`, route namespace, filter names and option names.

### Replay safety (mandatory; D27 A)
- **Record-bound attachments.** A file may be attached only if it is listed in that record's stored `attachments_file` and resolves (`realpath`) inside the uploads directory. Request-supplied keys that are not in the record are refused, whatever directory they point to.
- **Uploads.** New files go to a private, randomly named temporary location, pass `wp_check_filetype_and_ext` with the real file, and are deleted after sending. They are never placed in the uploads root under a predictable name.
- **Recipients.** Mail goes only to the confirmed `to_email`. Stored `Cc`/`Bcc`/`To` routing headers are removed on forward unless the UI showed every recipient and the user confirmed them all. Request headers on resend get the same check.
- **Known-incomplete records** are refused (D25 D).
- **Denials** are tested through direct REST requests: no capability, wrong object, foreign file key, path traversal, and unconfirmed routing headers. The same capability and object checks apply to v2.

## Test layout and gates
- Characterization tests live in `tests/Integration/Parity/`. The existing integration suite discovers them, so no CI configuration change is needed. This avoids the case-only clash with the existing `tests/compatibility/`.
- Each test runs against a **runtime adapter**: `Legacy` loads `2605662`'s runtime, and `Candidate` loads the new services. Each test is tagged with the checkpoint that delivers its candidate replacement (1B capture, v1 routes and lifecycle; 1D v2 and preview; 1E admin). The legacy run stays in CI throughout.
- A checkpoint's gate is: its own candidate tests pass, every earlier checkpoint's tests still pass, and the legacy baseline still passes. Behavior changes from a decision are separate tests, named for that decision, so they cannot hide inside the unchanged contract.
- **Cutover (1F) requires the full candidate suite to pass**, plus the upgrade matrix.

## Checkpoints (in order under D29; hard stops as noted; order 1A–1E, 1G, then 1F under D36)
**1A — Legacy parity harness (test-only; delivered in `tests/Integration/Parity/`).** Build the runtime adapter, fixtures (synthetic `example.test`) and a fake transport. Add characterization tests for every matrix row against `Legacy`, including the mixed error responses, forward and resend differences, `exist: false` file metadata, the conditional counter and the lossy capture cases. The runtime is unchanged.

**1B — Core services and v1 adapter (inactive; delivered; its legacy writer and D25 omissions were replaced in 1C-2).** Under `src/`:
- `Domain/Capture`: `LegacySchema` (v1.1.6 table contract), `Omission` reasons, `CaptureResult`;
- `Infrastructure/WordPress`: `LegacyRowBuilder` (byte-identical v1.1.6 rows plus the D25 representability check), `LegacyEntryRepository` (prepared insert, find, page, count and delete; creates a missing table with the v1.1.6 DDL and never alters an existing one), `MessageFilter`;
- `Application`: `CaptureService` (returns arguments unchanged and never throws), `OmissionRecorder` with an in-memory implementation until 1C, `LogQuery` (v1 parameters with the D27 fixes), `ReplayService` (D27 replay safety);
- `Rest/V1/LegacyRoutes`: the four `wml/v1` routes with v1.1.6 request and response fields;
- `Bootstrap/Plugin`: the composition root, loaded by `wp-mail-log.php` from 1F.

D25 implementation details, interpreting "represent faithfully":
- Array headers are stored as one CRLF-joined string when every element is a string without line breaks, which is exactly how `wp_mail()` reads them. Otherwise they are omitted (`unsupported_headers`).
- String attachments are expanded the way `wp_mail()` expands them.
- Paths outside the current site's uploads or containing the reference delimiter (a comma), embeds, attachment name overrides, over-long values and anything else that would be lossy are omitted and counted.
- References keep the v1.1.6 form, relative to the uploads root (`/sites/N/…` on a subsite). They are resolved per call for the site that is current, and a multisite main site never resolves `/sites/…`.

Replay hardening from the 1B review:
- the confirmed address is validated as typed;
- header lines are filtered by core's own field parsing, and lines with control characters are dropped;
- the attachment flag and references must agree; each reference resolves only to the exact file it names, with no fallback (`/uploads/2026/01/x.pdf` never resolves to `/2026/01/x.pdf`), and a record whose file is missing, not a regular file or unreadable is refused;
- temporary uploads are deleted in `finally`.

Lifecycle: an existing table is never altered, and its version option is never forced. The option is set to 1.1 only after a newly created table's columns are verified.

Gate: every `parity` test runs twice, once against v1.1.6 and once through a `Candidate*` subclass against `src/`. The candidate run skips only the `parity-change-d<n>` tests, which `tests/Integration/Candidate/D<n>*` replace. Until 1E-1 it also skipped the `parity-1e` admin tests; they now run against both runtimes, and the v1.1.6 Vue app's handle and globals moved to `parity-change-d04`. In 1C-2 the D25 group became `parity-change-d34`.

**1C — Production storage (stops for D20 approval before implementation).** The exact DDL, provisioning and migration behavior are submitted as decision requests. Proposal: [Phase 1C storage](PHASE_1C_STORAGE.md) revision 2, decisions D31–D37 (pending; D30 withdrawn). After approval, 1C implements:
- the new email table (D34) with locked, verified provisioning and its trigger (D33);
- the counters (D31) and failure store (D32);
- the 1B rework: capture writes the new table, the legacy repository is read-only, and v1 serves the new table (D35, D37).

No automatic provisioning on live sites before 1F.

Delivered in two parts, both inactive:
- **1C-1** (PR #20): the store tables and verified provisioning, raw capture at `PHP_INT_MAX`, omission counts in an option, failure observation with request IDs and open calls.
- **1C-2**: the 1B rework.
  - `Plugin` composes the store runtime; new email goes only to `wml_emails`.
  - `LegacyEntryRepository` keeps only its reads (for the 1D old log); nothing creates, writes or deletes `wml_entries` (D35).
  - The `wml/v1` routes serve `wml_emails` with offset IDs, exact parsing, all-or-nothing bulk delete, and a 501 refusal on 32-bit PHP (D37). Recipients, headers and dates are shown in the v1.1.6 forms. Filters and the site-time date range apply to them.
  - Replay keeps the D27 rules. It refuses emails with embeds or with a column that does not decode (409 `wml_replay_incomplete`), and keeps captured attachment names.
  - `LegacyRowBuilder`, `CaptureService`, `CaptureResult`, the in-memory recorder and the D25 size reasons are removed.

The parity suite runs the same v1 requests against both runtimes, seeding and reading through each runtime's own storage. Rows that pin v1.1.6 storage, the capture priority, legacy table creation or v1.1.6 IDs move to `parity-change-d34`, `parity-change-d35` and `parity-change-d37`. They are replaced by `tests/Integration/Candidate/D34*`, `D35*` and `D37*`.

**1D — v2 read API and isolated preview.** Add:
- `GET wml/v2/logs` (summary only, bounded paging, no body);
- `GET wml/v2/logs/{id}`;
- `DELETE wml/v2/logs/{id}` through the shared delete service;
- the D26 failure endpoint;
- old rows that were not copied, read-only, after the new emails in the list (D35 B).

Preview runs in a sandboxed iframe with a restrictive CSP and blocks remote resources.

Delivered in two parts, both inactive:
- **1D-1**: the `wml/v2` read routes.
  - `GET wml/v2/logs`: new emails newest first (`created_gmt DESC, email_id DESC`), then old rows that were not copied, newest first by `id`, read-only (D35 B). Paging fills a short page from the old part at offset `max(0, o − N)`. Date and text filters apply to both parts (D40 semantics for the new part). The `request` and `with_failure` filters (D38) list new emails only. `search` (D45) keeps rows whose To or Subject contains the text, AND-ed with every other filter; `status` (D45) is `all`, `logged` (new emails without the Failed label), `failed` (new emails with it) or `old` (old rows only). Filter conditions (D65) also take `source` (value `type:slug` as stored, or `old`) and `status` (`logged`, `failed`, `request` or `old`, the badge the list shows), with `=` and `!=` only; v1 keeps the text fields only. `GET wml/v2/logs/sources` lists the Source choices. The list carries no body.
  - Copied rows are hidden by `legacy_id` plus the identity key recomputed from the old row (`LegacyIdentity`, equal to the 0B-2 proof). The check is skipped while nothing has been copied.
  - The unfiltered old-row total is cached in a transient keyed by the old table's highest ID and the number of copied rows, expiring after an hour. Filtered totals are counted per request.
  - `GET wml/v2/logs/{id}`, `DELETE wml/v2/logs/{id}` (through the delete service v1 also uses), and `GET wml/v2/old-log/{id}` (read-only; no delete route).
  - Failed labels and request markers (D38) on list and detail items, and `GET wml/v2/failures`: the newest 100 failures with their request's email count and labelled email (D26, D32), plus the D31 counts.
  - No absolute file path is returned; attachments outside uploads are flagged.
- **1D-2**: the isolated preview, and the `EXPLAIN` plans of the list queries at 100,000 and 1,000,000 rows (D35).
  - `GET wml/v2/logs/{id}/preview` and `GET wml/v2/old-log/{id}/preview` (`manage_options`) return the body as a standalone `text/html` document, not JSON. Headers: a bare CSP `sandbox` with `default-src 'none'`, images, fonts and media from `data:` only, inline styles, `base-uri`/`form-action 'none'` and `frame-ancestors 'self'`; `nosniff`, `no-referrer`, `no-store`.
  - Isolation rests on the headers and the sandboxed iframe (1E), not on sanitizing HTML. Only markup that acts outside the CSP is made inert in the served copy (`meta http-equiv`, `base`, `link href`, `ping`); the stored body is unchanged. Plain-text bodies are escaped.
  - The measurements changed three queries:
    - pages of new emails use a deferred join on the covering `created_gmt` index;
    - the unfiltered email total and the copied count are cached and kept current from the newest IDs, recounting the last 1,000 IDs on every read;
    - the copied-row check is one `legacy_source` lookup per old row (`NO_SEMIJOIN`).
  - Page 1 at 1.5 million emails went from 6.8 s to under 2 ms. Results and remaining costs: [`docs/proofs/PHASE_1D_LIST_MEASUREMENTS.md`](proofs/PHASE_1D_LIST_MEASUREMENTS.md).

**1E — React admin parity.** Under `admin/src` with `@wordpress/components` (evaluate DataViews on 6.9):
- list, date and conditional filters;
- full view, isolated preview, headers and attachment references;
- delete;
- resend and forward with confirmation of every recipient and refusal of incomplete records;
- source and context columns ("Not tracked" for legacy rows);
- counts of emails that could not be logged (D31) and the D26 failure panel;
- old rows shown read-only in the main list (D35 B).
- failure markers and the "Failed" label for one-email requests, and the "Requests with a failure" filter (D38 B);
- a short explanation in the readme that "logged" means WordPress handed the email on, not that it was delivered (the on-screen note was removed by D46).

No placeholders. Accessibility and i18n are checked, and Playwright covers behavior.

1E is delivered in three parts, all inactive until 1F:
- **1E-1**: `src/Admin/AdminPage` keeps the v1.1.6 menu, screen ID, `wml/nav_links` top bar and shared stylesheet, and loads the React bundle on its own screen only (`manage_options`). The screen has the list (new emails, then old rows read-only), date and condition filters, "Newer"/"Older" paging (no jump to a page number, so no request goes deep into a large log), source and status columns, the full view with the sandboxed preview frame, headers and attachment references, delete with confirmation, and the on-screen "logged is not delivered" note. DataViews is not used: it is not a WordPress-provided script on 6.9, so it would be bundled, and the list needs only a table.
- **1E-2**: resend and forward (`POST /wml/v2/logs/{id}/resend` and `/forward` over the D27 replay service, no uploads), the failure panel with the D31 counts and a link from each failure to the emails of its request, the "Requests with a failure" filter, and the readme note.
  - Resend lists every stored recipient, each unticked until the administrator confirms it, and goes only to the ticked ones; the server accepts only the email's own recipients, exactly as stored. Forward goes to one typed address with only the ticked attachments of the email's own. Both drop stored To, Cc and Bcc header lines and otherwise keep the stored headers (v1 forward's added `Content-Type: text/html` is not repeated). Incomplete records (undecodable column, embeds, a missing or outside-uploads attachment) are refused with 409. Old-log entries have no resend or forward (D35 B). The sent copy is captured as a new email.
- **1E-3**: Playwright end-to-end tests against a running WordPress with an accessibility check (axe), as a new CI job. The disposable site (`tests/e2e/site/`) logs two emails with v1.1.6, then loads the rebuilt runtime through a test-only must-use plugin (never shipped) and logs four more, one of them failing while it is sent. A must-use plugin answers every `wp_mail()` call, so no email leaves the site. The tests cover the list (new and old rows, status, read-only old rows), filters, the isolated preview (no script, remote image blocked by the CSP), the failure panel and filter, resend and forward with confirmed recipients, a failed resend, delete with confirmation, and refusal for an editor. axe checks each view for WCAG 2.1 A/AA.

**1G — Upgrade screen, migration and old-log delete (D36 B; before 1F).** Adds:
- the upgrade notice and screen with old-log numbers;
- the resumable background copy (all, 30 or 7 days) with pause, resume and cancel;
- the confirmed delete of the old table, which also removes `wml_db_version`;
- the CSV download of the old log (D36 B).

Gate: the D36 tests, including 100,000-row timing, downgrade after delete and multisite isolation.

Delivered in two parts:
- **1G-1** (backend): the migration service and its runners (chained WP-Cron event, `POST wml/v2/migration/step`), pause, resume and cancel, the confirmed delete, the CSV download, the screen's numbers, and the `wml/v2` routes, with the D36 tests.
  - A dated scope compares `sent_date` as text between the cutoff and `9999-12-31 23:59:59`. Text that is not a date, such as "yesterday", therefore never compares as recent, which is what D36 intends.
  - The identity key of each copied row is computed by MySQL in the batch read, with the same expression as the copied-row check. A copy then always matches its old row, whatever the old table's character set.
  - A screen step runs for at most 5 seconds and a cron run for at most 20, so the screen shows progress often.
- **1G-2** (screen): the admin notice, the upgrade screen with the three copy choices, large-log warning, progress, pause, resume and cancel, the CSV link, and the delete confirmation with the D36 warning, plus their Playwright and axe tests.
  - Implementation notes: the screen is an "Old email log" submenu entry, present while the old table exists or a delete's clean-up is unfinished, rendered by the same React bundle into its own root. The notice shows on the dashboard, the plugins screen and the email log (where the cached numbers are cheap to read), to `manage_options` users only, while old emails are not copied; each user can dismiss it. An unfinished delete shows a warning that cannot be dismissed, and the screen offers "Finish deleting". "I don't need the old log" opens the delete confirmation; "Decide later" returns to the email log. Copies of 10,000 emails or more show the "may take a while" warning.

**1F — Cutover and upgrade gates.** `wp-mail-log.php` gets the platform guard and loads the new runtime. The legacy runtime is removed from the distributable build. Gate: the full candidate suite and the [upgrade plan](UPGRADE_TEST_PLAN.md) matrix:
- upgrade, downgrade and re-upgrade with row hashes compared, including that v1.1.6 after downgrade cannot replay a candidate-omitted attempt;
- empty to 1m rows;
- restricted database user, multisite, concurrency;
- mail non-interference;
- performance budgets.

The ZIP build (D13 A: pinned review-reminder added at build time) and package smoke run in a GitHub Actions job on a version tag and attach the ZIP to a GitHub release (D14 A). Anand tags, runs the beta and publishes to WordPress.org; no release without Anand.

## Out of scope for Phase 1
- Retention and cleanup (D08).
- Phase 2: export, test email, retry history, extended payloads.
- Phase 3: analytics, alerts, sandbox.
- Phase 4: integrations.
- Per-email outcomes (D21).
- New capabilities (there is no Pro version or licensing; D14).

## Acceptance for Phase 1 as a whole
- Every parity-matrix row passes against the candidate, or has a decision-named change test.
- Historical rows, schema and settings are byte-identical across upgrade, downgrade and re-upgrade.
- Mail args, return values and hook order are unchanged with logging on and off, including omitted attempts.
- Capture, counter and companion failures never block or alter sending.
- Replay denials are proven through direct REST requests.
- Measured capture overhead and list and detail query budgets are documented.
- Exact-SHA Codex review on each checkpoint, and an owner merge.
