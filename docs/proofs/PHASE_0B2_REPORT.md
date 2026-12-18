# Phase 0B-2 report: companion storage and email correlation proofs

Status: evidence for owner review (D19), revised in review round 1. Nothing here is production code. The plugin runtime (`wp-mail-log.php`, `classes/`, `includes/`, `build/`) is unchanged; all prototypes live in `tests/Proofs/` and run only inside the integration suite against a disposable database.

Owner decisions applied in round 1 (PR #11):
- **D15 B:** full identity is verified on list rows too.
- **D20 B:** ADR-0002 is accepted only after the revised schema, fallback and sweep proofs.
- **D21 C:** acceptance of ADR-0003 is deferred pending corrected proofs.
- **D22 C:** incomplete payloads are decided in Phase 1 planning.
- **D23 A:** the proof CI jobs and artifacts are kept.

## 1. Method

- **Prototypes** (`tests/Proofs/`):
  - storage: `CompanionSchema`, `Provisioner`, `EntryIdentity`, `AttemptWriter`, `DetailsReader`, `OrphanSweeper`, `Row`;
  - correlation: `AttemptObserver`, `MailFingerprint`, `Outcome`, `LegacyRowMapper`, `SourceResolver`.
- **Proof tests** (`tests/Integration/Proofs/`) run on the WordPress core test suite with real DDL. The suite's CREATE→TEMPORARY rewrite is switched off.
  - The legacy table is created by the unmodified v1.1.6 `DbTable` class.
  - Legacy capture, delete and downgrade activation use the unmodified v1.1.6 classes.
- **Mail:** the suite's `MockPHPMailer`, extended by `ScriptedMailer` for scripted transport failures. No message leaves the process.
- **Data:** synthetic only.
- **Evidence:** JSON via `WML_PROOF_EVIDENCE`, uploaded by CI as `proof-evidence-*`.
- **Reproduce:** see `docs/DEVELOPMENT.md`, then run:
  - `composer test:integration`;
  - `WP_MULTISITE=1 WML_EXPECT_MULTISITE=1 composer test:integration`;
  - `composer test:measure`.
- **Mutation checks:** each check temporarily breaks one rule in a prototype and confirms that a named proof fails (section 3).

| Where | WordPress | PHP | MySQL |
|---|---|---|---|
| Local (implementer) | 6.9 | 8.5.4 | 8.0.35, disposable `mysqld` with its own data directory and port; single site and multisite |
| CI | 6.9 (single + multisite), latest (7.2 at last run) | 8.1, 8.4 | 8.0 service |

## 2. Companion storage (ADR-0002)

### Candidate design (revised in round 1)
- **Table.** `{prefix}wml_entry_details`, per site, InnoDB, created with `CREATE TABLE IF NOT EXISTS` (`CompanionSchema::create_sql()`). dbDelta is not used, because it silently alters an existing table.
- **Columns:** `entry_id`, `entry_key`, unique `attempt_uuid`, `parent_entry_id`, `status`/`status_reason`, `source_*`, `context`, `error_code`/`error_message`, `captured_gmt`/`completed_gmt`, `duration_ms`.
- **Indexes:** `(entry_id, entry_key)`, `(status, captured_gmt)` and `(source_slug, captured_gmt)`.
- **`entry_id` is deliberately not unique:** stale details of a deleted email may coexist with the new email's details until swept.
- **Identity, one full key** (`EntryIdentity`):
  - SHA-256 over **all nine stored legacy columns**, each length-framed (`N` for NULL, otherwise `S<bytes>:<value>`), so bytes cannot shift between columns unnoticed;
  - the same value is computed in SQL, and the list JOIN verifies it for every page row (D15 B);
  - the round-0 two-tier key (a partial list key plus a body hash) is withdrawn. It missed attachment changes, and its separator allowed message/header shifts (review F2);
  - a byte-identical row, such as a restore of the same backup, is the same record by design.
- **Write path** (`AttemptWriter`):
  1. Write the legacy row in exact v1.1.6 format first.
  2. Take the ID only from this call's own successful insert.
  3. Read the row back and compute the key from the stored bytes.
  4. Insert details only if readiness is verified.
  5. Record outcomes by `attempt_uuid`.
- **Provisioning** (`Provisioner`):
  - a `GET_LOCK` advisory lock per database and prefix;
  - the structure must match exactly before the version is written: column types and nullability, `EXTRA` (only `detail_id auto_increment`), engine `InnoDB`, and every index's uniqueness, column order and **full length** (no prefix indexes) (review F3);
  - the version is confirmed by re-reading the option through the Options API, bypassing the cache; a refused or failed write means `failed/version_not_recorded`;
  - readiness re-verifies per request; a mismatched table is reported, never altered;
  - backoff from 60 s doubling to 1 h; refuses an empty prefix; never throws.
- **Reads** (`DetailsReader`):
  - deferred join: page legacy IDs first, then verify identity for that page;
  - if the companion query fails (for example the table vanished after readiness was cached), readiness is invalidated and the same call falls back to legacy rows as `not_tracked`, so legacy logs are never hidden (review F6).
- **Cleanup** (`OrphanSweeper`):
  - examines at most N details rows after a resumable cursor, so work per call is bounded even with no orphans;
  - deletes orphans with a multi-table `DELETE` that re-checks orphan status, so a row restored between selection and deletion is kept (review F9).

### Results (all pass locally single-site and multisite; CI results in the handover)
| Proof | Result |
|---|---|
| Fresh provisioning; legacy rows, DDL, `wml_db_version=1.1` and `wpv_wml_settings` byte-identical | Pass |
| Idempotent re-provisioning; stale version option or dropped table → not ready | Pass |
| Mismatched table (columns, missing index) → `schema_mismatch`, DDL unchanged, retry deferred | Pass |
| **Lookalikes** (non-unique `attempt_uuid`, prefix index `attempt_uuid(8)`, `detail_id` without AUTO_INCREMENT, MyISAM) → `schema_mismatch`, untouched | Pass (new, F3) |
| **Refused version write** → `failed/version_not_recorded`, not ready, table left verified | Pass (new, F3) |
| DML-only user → `failed/create_denied`, legacy writes continue (CI makes skipping a failure) | Pass |
| Interrupted provisioning at three points recovers after backoff; concurrent provisioner `busy`; lock of a dead connection released; backoff 60…3600 s | Pass |
| Multisite isolation; empty prefix refused | Pass |
| SQL and PHP identity keys agree (multibyte text, quotes, tabs, 0x1F) | Pass |
| Status per row via list and detail; resolved outcome not overwritten | Pass |
| **Reused ID differing in one column** (attachment reference, attachment flag, body, headers, recipients), original status `sent` → list `not_tracked`, detail `mismatch` | Pass (new, F2) |
| **Separator shift** (`A` + `\x1fB` vs `A\x1f` + `B`) → not verified | Pass (new, F2) |
| Reused ID after the v1.1.6 REST delete → `not_tracked`; sweeper removes the orphan; byte-identical restore stays verified | Pass |
| Failed legacy insert never attaches details or reuses an insert ID | Pass |
| Companion table vanishes → writer keeps legacy row; **same reader** falls back to legacy rows and invalidates readiness | Pass (new, F6) |
| **Sweeper** progresses 10/10/5 with no orphans; restore between selection and deletion is kept | Pass (new, F9) |
| Upgrade → downgrade → re-upgrade round trip with v1.1.6 capture and delete | Pass |
| v1.1.6 `dbDelta` on version mismatch leaves both tables unchanged | Pass |
| **Row-format parity** for 8 inputs. Now fails if v1.1.6 stores no row (proven by a test that skips capture), and the v1.1.6 drop of an over-long subject is asserted separately | Pass (fixed, F4) |

### Findings
1. **Multisite.** A new `wpdb` has an empty prefix until `set_blog_id()`. The provisioner refuses an empty prefix.
2. **Dropped attempts.** v1.1.6 silently drops attempts with a subject over 250 characters or recipients over 100 (`wpdb` length check, no report).
3. **Array headers.** v1.1.6 stores array headers as `''`, with a `wpdb::prepare` incorrect-usage notice on WP 6.9.
4. **Attachment paths.** v1.1.6 mangles attachment paths outside `/uploads/` (`/tmp/generated/invoice.pdf` → `erated/invoice.pdf`).
5. **Mixed connections.** Options are read and written through the Options API on WordPress's main connection, while DDL and verification use the injected connection. Phase 1 should keep that split explicit or use one connection.

## 3. Outcome correlation (ADR-0003: guarantee withdrawn, blocked for production under D21)

### Mechanism (revised in review rounds 1 and 2)
Every pending attempt must pass the checkpoints of one `wp_mail()` invocation **in order**, at the same call depth (number of `wp_mail` frames, from an argument-free `debug_backtrace`):

| Stage | Hook | Priority |
|---|---|---|
| observed | `wp_mail` (final arguments, fingerprint) | `PHP_INT_MAX` |
| entered | `pre_wp_mail` entry checkpoint | `PHP_INT_MIN` |
| armed | `pre_wp_mail` exit (fingerprint re-checked; a short-circuit resolves `externally_handled`) | `PHP_INT_MAX` |
| initiated | `phpmailer_init` | `PHP_INT_MIN` |
| resolved | `wp_mail_succeeded` (from initiated) or `wp_mail_failed` (from armed or initiated), fingerprint re-checked | `PHP_INT_MIN` |

- **Continuity.** A checkpoint that finds the attempt at its depth in any other stage proves that a different invocation is running. The attempt becomes `unknown/no_terminal_event`, and the current invocation is attributed to nothing.
- **Outside `wp_mail()`.** Calls outside `wp_mail()` (depth 0) are never attributed.
- **Abandonment.** Deeper pending attempts are abandoned at every checkpoint; anything pending at `finish()` becomes `unknown`.
- **Isolation.** Start and outcome callbacks are isolated.
- **Diagnostics.** Only an allowlisted code and a fixed summary are stored.

### Guarantee withdrawn: the split-sequence limitation
Stage continuity detects a later invocation only when it **repeats** a checkpoint the aborted attempt already passed. Suppose an observed invocation A aborts after passing checkpoints 1..k, and a later invocation B with the same fingerprint at the same depth bypasses exactly checkpoints 1..k. A's prefix and B's suffix then look like one continuous invocation, and **A receives B's outcome**.

`CorrelationLimitsTest` pins one failed proof for every split point (review round 2, F1). Each proves that A really aborted (the synthetic exception occurred, A is pending, nothing has been reported) and that the wrong outcome carries A's own UUID (F10). Disabling the synthetic throw makes all four fail.

| k | A aborted after | A's exception from | B bypasses |
|---|---|---|---|
| 1 | start | `pre_wp_mail` callback at `PHP_INT_MIN`, registered before the observer | start |
| 2 | start, pre entry | `pre_wp_mail` filter at priority 5 | start, pre entry |
| 3 | start, pre entry, pre exit | `wp_mail_from` filter | start, pre entry, pre exit |
| 4 | start, pre entry, pre exit, init | `phpmailer_init` action | all four checkpoints |

Every case needs an exception escaping an observed `wp_mail()` **and**, for the next identical call, another plugin removing or outrunning exactly the matching observer hooks. That is rare but cannot be excluded. The round-2 statement that any observable checkpoint in the later call catches the switch was wrong and is withdrawn. Positive statuses from this mechanism are **not guaranteed correct**, and the mechanism stays blocked for production use under D21 until the owner decides how Phase 1 handles it (section 7).

### Scenario matrix: 26 scenarios, zero wrong correlations
Each scenario runs without and with the observer. Probes registered after the observer record **hook order and the exact value every filter and action receives**:
- `wp_mail` and `pre_wp_mail`;
- `phpmailer_init`: To, Cc, Bcc, attachments and subject;
- `wp_mail_succeeded` and `wp_mail_failed`.

They also record results and the transport's messages (To, Cc, Bcc, subject, body, headers). Every scenario is identical both ways.

| Scenario | Outcome(s) |
|---|---|
| Success | sent |
| Transport failure; invalid sender; no valid recipient | failed (fixed summary only) |
| `pre_wp_mail` true / false / non-boolean | externally_handled |
| Nested mail from failure or success handler; nested identical retry or copy whose handler runs **before** the observer | outer and inner correct, depths 1 and 2 |
| Identical mails back to back; failure between identical successes | sent ×3; sent, failed, sent |
| Arguments changed after observation | unknown (`fingerprint_mismatch`) |
| Arguments changed before observation | sent |
| Exception from `phpmailer_init`, then another mail | unknown, sent |
| Aborted call, then identical or different call that bypasses the start hook | unknown; second call not attributed |
| **Early `pre_wp_mail` filter (priority 5) throws, then an identical call bypasses the start hook** | unknown (round 2) |
| **Aborted after arming, then an identical call bypasses start and both `pre_wp_mail` checkpoints** | unknown (round 2) |
| `wp_mail` filter applied outside `wp_mail()` | unknown (`outside_wp_mail`) |
| Display names and spacing; array recipients and string attachments; array headers; Cc, Bcc and attachment | sent |
| v1.1.6 capture alongside | sent; legacy writes one row |

**Robustness tests** (`ObserverRobustnessTest`):
- terminal hooks called directly at depth 0 → `unknown` only;
- throwing outcome sink and throwing start callback → isolated;
- **finalization with a genuinely pending attempt** (a real `wp_mail()` aborted from `phpmailer_init`; `pending()` is 1 and the sink has not run before `finish()`, then it runs once and `pending()` is 0);
- provider diagnostics markers → never stored.

**Mutation checks** (round 2; each run alone, then reverted):
| Mutation | Caught by |
|---|---|
| `finish()` discards pending attempts without reporting | finalization robustness test |
| No stage-continuity check | all four aborted-then-bypassed scenarios |
| No `pre_wp_mail` entry checkpoint | early `pre` filter throws scenario |
| No `phpmailer_init` checkpoint | aborted after arming, start and `pre` bypassed |
| Synthetic abort disabled in `CorrelationLimitsTest` (round 3) | all four failed proofs fail ("A did not abort"), so none can pass on a normal success |
| Resolve the oldest pending attempt (FIFO); attribute at depth 0; ignore both fingerprint checks | caught (round 1) |

### Non-interference finding: core `WP_Hook` quirk
`WpHookQuirkTest` pins a WordPress behaviour, reproduced on 6.9 and 7.2. When a callback removes its own running priority during an action, a later priority is skipped if any callback is registered at a lower priority, even an inert no-op. The observer behaves exactly like a no-op. Because it now also uses `PHP_INT_MIN` on `pre_wp_mail` and `phpmailer_init`, the same caveat applies to those hooks.

### Limits
- `sent` is the transport's report, not delivery.
- The failed proofs above.
- Real SMTP/API plugins were simulated, not installed.
- Requests that die leave `pending` details, so Phase 1 needs reconciliation to `unknown`.

## 4. Source attribution (`SourceResolver`)
- **Method.** At most 40 frames, no arguments. The first frame outside core and WP Mail Log decides `plugin`/`mu-plugin`/`theme` and the slug (`medium`). Otherwise `core` (`low`) or `unknown` (`low`).
- **Output and context.** No paths. Context is `cli`, `cron`, `rest`, `ajax`, `admin` or `frontend`.
- **Limits.** Shared libraries and queues are attributed to the caller of `wp_mail()`.

## 5. Measurements (local, 100k legacy rows, 50k with details; full-identity key)
| Metric | Round 0 (partial key) | Round 1 (full key) |
|---|---|---|
| Provision companion table | 130 ms | 72 ms |
| v1.1.6 list page 1 / offset 50,000; v1.1.6 count (full scan) | 0.11 / 34.5 ms; 47.8 ms | 0.12 / 34.3 ms; 47.5 ms |
| Reader page 1 with verified details | 0.39 ms | 0.67 ms |
| Reader offset 50,000, deferred join | 9.3 ms | 9.9 ms |
| Same, naive join | 533 ms | 1122 ms |
| Detail view | 0.21 ms | 0.21 ms |
| Orphan sweep | 98.6 ms (full scan) | **4.6 ms per 1,000-row batch** (cursor) |
| Uncached readiness check | 0.81 ms | 1.02 ms (adds engine and index-uniqueness checks) |
| Per mail (median/p95): no logging / v1.1.6 / observer / observer + writer | 13.9/15.1, 106.5/143, 22.3/23.9, 271.7/352.4 µs | 14.4/15.0, 107.9/132.8, 24.0/26.6, 274.5/358.1 µs |

After round 2 the observer has two more checkpoints: observer-only cost is 29.7/32.7 µs (median/p95, local) and observer + writer 281.2/323.4 µs; v1.1.6 is 104/129 µs.

The CI run of round 0 showed the same shape on slower infrastructure: observer + writer about 1.6 ms against 0.52 ms for v1.1.6, because it makes 4 round trips instead of 1. Phase 1 needs a per-mail budget and fewer round trips. The full-identity list check costs about 0.3 ms per page, and the deferred join is mandatory.

## 6. Existing attachment and preview handling (code reading, v1.1.6, not exercised)
- **Preview.** `legacy/src/components/full-view.vue:42` renders stored HTML with `v-html` in the admin page: no sandboxed iframe and no CSP, and `<style>` and `<img>` are allowed.
- **Resend.** `send_mail` re-attaches stored attachment paths without the `realpath` containment applied to `includeAttachment`.
- **Count query.** The list count uses a non-sargable `DATE_FORMAT(sent_date)` filter.

## 7. Decisions
- **Resolved in round 1:** D15 B, D22 C and D23 A.
- **D20 (accept ADR-0002).** Accepted by Anand on 2026-12-18 ([D20](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891537)).
- **D21 (ADR-0003).** The guarantee was withdrawn after round 2. On 2026-12-18 Anand chose **option (c)** ([D21](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891922)). The options were:
  - (a) show transport outcomes only as best-effort with an explicit confidence label and the documented failure cases;
  - (b) correlate only through explicit integrations or a transport adapter that owns the send (needs an architecture decision, because it is no longer passive);
  - (c) do not show per-attempt outcomes in Phase 1.
