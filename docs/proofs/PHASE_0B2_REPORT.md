# Phase 0B-2 report: companion storage and email correlation proofs

Status: evidence for owner review (D19). Nothing here is production code. The plugin runtime (`wp-mail-log.php`, `classes/`, `includes/`, `build/`) is unchanged; all prototypes live in `tests/Proofs/` and run only inside the integration suite against a disposable database.

## 1. Method

- **Prototypes** (`tests/Proofs/`):
  - storage: `CompanionSchema`, `Provisioner`, `EntryIdentity`, `AttemptWriter`, `DetailsReader`, `OrphanSweeper`, `Row`;
  - correlation: `AttemptObserver`, `MailFingerprint`, `Outcome`, `LegacyRowMapper`, `SourceResolver`.
- **Proof tests** (`tests/Integration/Proofs/`) run on the WordPress 6.9 core test suite with real DDL. The suite's CREATE→TEMPORARY rewrite is switched off so `information_schema`, locks and permissions behave as on a site.
  - The legacy table is created by the unmodified v1.1.6 `DbTable` class.
  - Legacy capture, delete and downgrade activation use the unmodified v1.1.6 classes.
- **Mail:** the test suite's `MockPHPMailer`, extended by `ScriptedMailer` to throw scripted transport failures. No message leaves the process.
- **Data:** synthetic only (`example.test`).
- **Evidence:** written as JSON when `WML_PROOF_EVIDENCE` is set; CI uploads it as the `proof-evidence-*` artifacts.
- **Reproduce:** see `docs/DEVELOPMENT.md`, then run:
  - `composer test:integration` (all proofs);
  - `WP_MULTISITE=1 WML_EXPECT_MULTISITE=1 composer test:integration` (multisite);
  - `composer test:measure` (100k-row measurements).

### Environments
| Where | WordPress | PHP | MySQL | Notes |
|---|---|---|---|---|
| Local (implementer) | 6.9 | 8.5.4 | 8.0.35 | Disposable `mysqld` started from LocalWP binaries with its own data directory and port; single site and multisite |
| CI | 6.9, latest | 8.1, 8.4 | 8.0 (service) | Three jobs: 6.9/8.1 single site + measurements, 6.9/8.1 multisite, latest/8.4 single site |

CI run [50111167682](https://github.com/anandau/wp-mail-log/actions/runs/50111167682) on `d968d1d` passed all proofs in every job. "latest" resolved to WordPress 7.2 on PHP 8.4.29; the 6.9 jobs ran PHP 8.1.34; MySQL was 8.0.46. In each job the CREATE-denied proof ran (it was not skipped) and the correlation matrix matched 21 of 21. Timings are evidence for budgets, not pass/fail gates.

## 2. Companion storage (ADR-0002)

### Candidate design
- **Table.** `{prefix}wml_entry_details`, per site, InnoDB, created with `CREATE TABLE IF NOT EXISTS` (DDL in `CompanionSchema::create_sql()`).
- **Not dbDelta:** dbDelta silently alters an existing table toward the target definition, and that must not happen to a table we do not recognise.
- **Columns:** `entry_id` (legacy ID), `entry_key` and `content_hash` (identity), `attempt_uuid` (unique), `parent_entry_id`, `status`/`status_reason`, `source_*`, `context`, bounded `error_code`/`error_message`, `captured_gmt`/`completed_gmt` (DATETIME, UTC) and `duration_ms`.
- **Indexes:** `(entry_id, entry_key)`, `(status, captured_gmt)`, `(source_slug, captured_gmt)`, unique `attempt_uuid`.
- **`entry_id` is not unique on purpose:** a reused legacy ID can coexist with the stale details of the email that used it before, and reads pick only the details whose identity matches.
- **Identity, two tiers** (`EntryIdentity`):
  - `entry_key` = SHA-256 over the stored `id, to_email, subject, sent_date, captured_gmt` (separator 0x1F). It is cheap enough to compare inside the list JOIN, where the SQL expression computes the same value.
  - `content_hash` = SHA-256 over `message, headers`. It is checked on the detail view and must be checked before linking a retry.
  - Legacy rows are never updated after insert, so a changed key means a different email.
- **Write path** (`AttemptWriter`):
  1. Write the legacy row in exact v1.1.6 format first.
  2. Accept the new ID only from this call's own successful insert.
  3. Read the row back and compute identity from the stored bytes.
  4. Insert details only if readiness is verified.
  5. Record outcomes by `attempt_uuid`, never by "last insert ID".
- **Provisioning** (`Provisioner`):
  - A MySQL advisory lock (`GET_LOCK`, released automatically when the connection ends) serialises provisioning per database and prefix.
  - The version option is written only after `information_schema` confirms every column type, nullability and index.
  - Readiness re-verifies the structure once per request and never trusts the option alone.
  - A mismatched existing table is reported and left untouched.
  - Failures back off from 60 s, doubling to a 1 h cap.
  - It never throws.
  - It refuses a connection with an empty table prefix.

### Results
| Proof | Result |
|---|---|
| Fresh provisioning; legacy rows, DDL, `wml_db_version=1.1` and `wpv_wml_settings` byte-identical before/after | Pass |
| Idempotent re-provisioning | Pass |
| Stale version option without table, and table dropped after readiness → not ready | Pass |
| Existing table with wrong columns → `schema_mismatch`, DDL unchanged, retry deferred; missing index → `indexes` | Pass |
| DML-only DB user (no CREATE) → `failed/create_denied`, no table, no version, retry deferred, legacy rows unchanged, legacy inserts still work | Pass (CI enforces that this never skips) |
| Crash before CREATE, after CREATE, before version → `failed/interrupted`, not ready; next run after backoff verifies the existing table and completes | Pass |
| Second connection during provisioning → `busy`; afterwards it verifies successfully | Pass |
| Lock held by a connection that dies is released by MySQL | Pass |
| Backoff 60, 120, 240, 480, 960, 1920, 3600, 3600 s | Pass |
| Multisite: sub-site gets `{prefix}{id}_wml_entry_details`, main site unaffected | Pass (multisite job) |
| Connection without prefix → `failed/missing_prefix`, no unprefixed table | Pass |
| SQL and PHP identity keys agree for multibyte text, quotes, tabs and the separator byte | Pass |
| Status per row via list JOIN and detail view; resolved outcome not overwritten | Pass |
| **ID reused** after deletion through the v1.1.6 REST delete handler → `not_tracked`, detail view `mismatch`, sweeper removes exactly that orphan | Pass |
| Identical list fields, different body → list shows the old status, detail view rejects it | Pass; residual risk, see below |
| Restored identical row keeps its details | Pass |
| Failed legacy insert never attaches details and never reuses the previous insert ID (`wpdb` resets `insert_id` on every insert in WP 6.9) | Pass |
| Companion table vanishes after readiness was cached → legacy row still written, details skipped, no exception | Pass |
| **Upgrade → downgrade → re-upgrade.** v1.1.6 boots, captures, deletes a candidate row → re-upgrade verifies storage, v1.1.6 rows `not_tracked`, candidate row keeps its status, deleted row's details are an orphan the sweeper removes, historical rows byte-identical | Pass |
| v1.1.6 `dbDelta` on version mismatch leaves the legacy schema and the companion table unchanged, and resets the version to 1.1 | Pass |
| No companion storage → reader is legacy-only (`not_tracked`) | Pass |
| **Row format parity:** `LegacyRowMapper` equals real v1.1.6 capture for 8 inputs (string/list/array recipients, HTML with script/style, string headers, uploads and non-uploads attachments, string attachments) | Pass |

### Findings
1. **Multisite pitfall.** A new `wpdb` on multisite has no blog ID, so `set_prefix()` alone leaves `prefix` empty and table names unprefixed. Found when the proofs first ran in multisite mode. The provisioner now refuses an empty prefix, and Phase 1 code that opens extra connections must call `set_blog_id()`.
2. **v1.1.6 silently drops over-long attempts.** A subject over 250 characters (or recipients over 100) makes `wpdb::insert()` fail its length check before any query, so the attempt is not logged at all and nothing reports it. Relevant to D09.
3. **v1.1.6 loses array headers.** Headers passed as an array (common) reach `wpdb::insert()` as an array. WP 6.9 raises a `wpdb::prepare` incorrect-usage notice and stores `''`.
4. **v1.1.6 mangles attachments outside `/uploads/`.** It keeps the string from index 8 onward (for example `/tmp/generated/invoice.pdf` → `erated/invoice.pdf`).
5. **Residual identity risk (D15).** If an ID is reused by an email with identical recipients, subject and both timestamps (to the second) but a different body, the list view shows the old status until the detail view or sweeper runs. The detail view and retry linking reject it via `content_hash`. Options: accept, or add `content_hash` to the list JOIN (needs the message column in the list query, which costs I/O).
6. **The orphan sweep is a scan** (~99 ms for 50k details with no orphans locally). Fine as a bounded, explicitly triggered batch; not for the request path.

## 3. Outcome correlation (ADR-0003)

### Mechanism (`AttemptObserver`)
- **Observing a call.** On the `wp_mail` filter at `PHP_INT_MAX` (it sees the final arguments and returns them untouched), the observer pushes a pending attempt with:
  - a UUID;
  - its call depth: the number of `wp_mail` frames on the PHP stack, using `debug_backtrace` with arguments ignored;
  - a fingerprint (`MailFingerprint`): normalised recipient addresses, subject, message hash and attachments. Headers are excluded because core rebuilds them before the terminal hooks.
- **Resolving it.** A terminal event resolves the pending attempt only when the depth matches (same invocation) and the fingerprint matches (arguments unchanged since observation). The terminal events are:
  - a `pre_wp_mail` short-circuit (`PHP_INT_MAX`), which gives `externally_handled`;
  - `wp_mail_succeeded` (`PHP_INT_MIN`), which gives `sent`, meaning transport-reported only;
  - `wp_mail_failed` (`PHP_INT_MIN`), which gives `failed` with a redacted, bounded message.
- **Everything else becomes `unknown`:**
  - fingerprint mismatch → `unknown/fingerprint_mismatch`;
  - a new call starting while an attempt at the same or deeper depth is still pending, or anything pending at shutdown → `unknown/no_terminal_event`.
- No headers are added, arguments and return values are untouched, no mail is sent, and no exception escapes.

### Scenario matrix (21 scenarios, zero wrong correlations)
Each scenario runs twice, without and with the observer. Return values, recorded messages (To, Cc, Subject, body and headers, ignoring Date, Message-ID and MIME boundaries) and legacy rows are identical.

| Scenario | Outcome(s), in call order |
|---|---|
| Success | sent |
| Transport failure (exception from send) | failed (`phpmailer_42`, message redacted: no address, no path) |
| Invalid sender (failure before send) | failed |
| No valid recipient | failed |
| `pre_wp_mail` true / false / non-boolean (queue or API plugins) | externally_handled (`short_circuit_true` / `_false` / `_other`) |
| Nested mail sent from a failure handler | failed (depth 1), sent (depth 2) |
| Nested **identical** retry whose handler runs **before** the observer | failed (1), sent (2) |
| Nested identical copy from a success handler running before the observer | sent (1), sent (2) |
| Nested mail from a success handler | sent (1), sent (2) |
| Three identical mails back to back | sent, sent, sent |
| Identical mails with a failure in the middle | sent, failed, sent |
| Arguments changed by a later `wp_mail` filter | **unknown** (`fingerprint_mismatch`) |
| Arguments changed by an earlier filter | sent (observation sees the final arguments) |
| Exception thrown from a `phpmailer_init` hook (escapes `wp_mail`), then another mail | **unknown** (`no_terminal_event`), then sent |
| `wp_mail` filter applied without sending (custom replacement pattern) | **unknown** (`no_terminal_event`) |
| Display names, spacing, uppercase; array recipients; string attachments with trailing newline; array headers | sent |
| v1.1.6 capture running alongside | sent; legacy writes exactly one row |

**Mutation checks.** Each check is a temporary change to the observer, then reverted:
- Ignoring the fingerprint → "arguments changed after observation" is wrongly reported `sent`, and the matrix fails.
- Resolving the oldest pending attempt instead of the current frame → the nested identical retry is misattributed, and the matrix fails.
- The depth check on its own is defensive. No realistic scenario was found where the fingerprint check and stack order alone would misattribute.

### End-to-end (observer + writer + reader)
On real hooks and tables, these mails each land on the right legacy row with the right status, keyed by UUID and identity: success, a failure that triggers a nested alert, and a short-circuit. Source and context are stored; the error message contains no address.

### Limits (not provable here)
- `sent` is the transport's report, not delivery. Delivery needs provider events (later phases).
- Plugins that bypass `wp_mail()` entirely, or replace the pluggable function without calling the `wp_mail` filter, are invisible. Plugins that short-circuit are only `externally_handled`. Real SMTP and API plugins were not installed (simulation only, per the plan); adapter proofs belong in Phase 1 with pinned, offline fixtures.
- A request that dies (fatal error, timeout) leaves its details `pending`. Shutdown reconciliation covers normal shutdown only; a later reconciliation that marks stale `pending` rows `unknown` is needed in Phase 1.

## 4. Source attribution (`SourceResolver`)
- **Method.** At most 40 frames of `debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)`. The first frame outside WordPress core and outside WP Mail Log decides the origin: `plugin`, `mu-plugin` or `theme` gives the slug with confidence `medium`. Core only gives `core`/`wordpress` (`low`); nothing recognised gives `unknown` (`low`).
- **Output.** Only type, slug and confidence: no paths, line numbers or arguments.
- **Context:** `cli`, `cron`, `rest`, `ajax`, `admin` or `frontend`.
- **Tests:** unit tests cover plugin, mu-plugin, theme, frames of our own plugin skipped, core-only (password reset), outside WordPress and the frame bound.
- **Limits.** Mail sent through a shared library or a queue is attributed to whoever calls `wp_mail()`, not to the business event. High confidence needs explicit integration context (later phases).

## 5. Measurements (100k legacy rows, 50k with details)
| Metric | Local (PHP 8.5, MySQL 8.0.35) | CI (PHP 8.1, MySQL 8.0.46) |
|---|---|---|
| Provision companion table (100k legacy rows present) | 130 ms | 699 ms |
| v1.1.6 list query, page 1 / offset 50,000 | 0.11 / 34.5 ms | 0.44 / 61.4 ms |
| v1.1.6 count query (non-sargable `DATE_FORMAT(sent_date)` filter, full scan) | 47.8 ms | 70.4 ms |
| Reader page 1 with verified details | 0.39 ms | 0.88 ms |
| Reader offset 50,000, **deferred join** (page IDs first, then verify) | 9.3 ms | 11.2 ms |
| Same, naive join (identity subquery evaluated for every skipped row) | 533 ms | 691 ms |
| Detail view with both identity tiers | 0.21 ms | 0.52 ms |
| Orphan sweep scan, no orphans | 98.6 ms | 130 ms |
| Uncached readiness check (information_schema) | 0.81 ms | 2.2 ms per request |
| Per-mail time, fake transport (median / p95): no logging | 13.9 / 15.1 µs | 47.8 / 77.9 µs |
| v1.1.6 capture (1 query) | 106.5 / 143 µs | 520 / 743 µs |
| Observer only | 22.3 / 23.9 µs | 62.3 / 77.7 µs |
| Observer + legacy row + read-back + details + outcome (4 queries) | 271.7 / 352.4 µs | 1595 / 1968 µs |

The observer itself adds about 10–15 µs. The full candidate write path costs about 3× v1.1.6 capture because it makes 4 round trips instead of 1, and that dominates where the database is remote. Phase 1 should set a per-mail budget and consider reducing round trips. Options:
- write details and the outcome in one statement for synchronous transports;
- skip the read-back when the values are provably unchanged by `wpdb` (no invalid-charset stripping).

Readiness costs 1–2 ms uncached, so cache it per request (as the prototype does) or in an option with verification on admin load.

EXPLAIN: the list and join plans use `PRIMARY` and `entry_identity`, with one row per identity lookup after `ANALYZE TABLE`. The deferred join is a required pattern for Phase 1 lists.

## 6. Existing attachment and preview handling (code reading, v1.1.6, not exercised)
- **Preview.** `legacy/src/components/full-view.vue:42` renders the stored message with `v-html` directly in the admin page. There is no sandboxed iframe and no CSP. The kses allow-list includes `<style>` and `<img>`, so viewing a log can load remote images and restyle the admin page. ARCHITECTURE §6 already requires an isolated preview.
- **Resend.** `classes/api.php` (`send_mail`) re-attaches original files built from the stored `attachments_file` value (`basedir + path`) **without** the `realpath` containment check applied to `includeAttachment`. The route is administrator-only, but Phase 1 must contain all attachment paths to the uploads directory and refuse missing or changed files.
- **List performance.** The date filter wraps `sent_date` in `DATE_FORMAT()`, so every count is a full scan (section 5).

## 7. Decisions requested
See `docs/DECISIONS.md` D15, D20, D21 and D22, and the PR handover.
