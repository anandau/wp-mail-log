# Phase 1C: production storage proposal (decision request, D20)

Status: **proposal, not approved.** Under D20, nothing in this document is implemented until Anand approves the exact DDL, provisioning and migration behavior. The decisions are requested on [PR #19](https://github.com/anandau/wp-mail-log/pull/19). Until cutover (1F), no production code path loads any of this, so no live site is provisioned or migrated before then.

**Revision 2 (2026-12-19).** Anand directed a new storage model in conversation on 2026-12-19:
- every new email is logged in full in a new table;
- the old `{prefix}wml_entries` table becomes read-only;
- after upgrading, an admin sees the size of the old log and chooses to copy all of it, the last 30 days or the last 7 days into the new table, or to delete it;
- deleting the old table is possible straight away or after a migration, with a clear warning that going back to v1.1.6 with the old log is then impossible.

This revision turns that direction into exact proposals:
- **D30**, the companion details table of revision 1, is **withdrawn**. The new table holds everything a details row held.
- **D31–D33** are revised.
- **D34–D37** are new.

Revision 1 (companion details keyed by legacy ID, D25 omissions) is superseded by this document if D34–D36 are approved.

Basis:
- Phase 0B-2 proofs in `tests/Proofs/Storage/` (provisioner, report §2 and §5) and `tests/Proofs/Correlation/SourceResolver.php` (report §4);
- D21 (c): no per-email outcomes in Phase 1;
- D26 B: site-level failure panel;
- D27 A: v1 contract and replay safety.

## Summary

| Table or object | Purpose | Decision |
|---|---|---|
| `{prefix}wml_emails` (new) | Every email from now on, stored in full; old emails the admin chooses to copy | D34 |
| `{prefix}wml_entries` (existing) | Read-only old log until the admin migrates or deletes it | D35, D36 |
| `{prefix}wml_capture_omissions` (new) | Count of emails that could not be logged, by reason (database failures only) | D31 |
| `{prefix}wml_mail_failures` (new) | Observed `wp_mail_failed` events: code and time only | D32 |
| Options `wml_store_db_version`, `wml_store_provision_retry`, `wml_migration_state` | Provisioning state and migration progress | D33, D36 |

All new tables are per site (current `$wpdb->prefix`), InnoDB, and use the site's charset and collation (`$wpdb->get_charset_collate()`).

## What does not change under any option
- The new runtime never inserts, updates, alters, truncates or creates `{prefix}wml_entries`, and never changes `wml_db_version` or `wpv_wml_settings`. The only exception is the explicit delete in D36, which an admin starts by hand.
- Creating a table or migrating is never a step in sending mail. Capture never changes mail arguments, return values or sending.
- Upgrading alone changes no existing data. A site whose admin never opens the upgrade screen keeps its old table exactly as it was.

## D34: the email table and what is captured

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_emails` (
	email_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	attempt_uuid CHAR(36) NOT NULL,
	origin VARCHAR(10) NOT NULL,
	legacy_id INT NULL,
	created_gmt DATETIME NOT NULL,
	recipients LONGTEXT NOT NULL,
	subject LONGTEXT NOT NULL,
	message LONGTEXT NOT NULL,
	headers LONGTEXT NOT NULL,
	attachments LONGTEXT NOT NULL,
	source_type VARCHAR(20) NOT NULL,
	source_slug VARCHAR(100) NOT NULL,
	source_confidence VARCHAR(10) NOT NULL,
	context VARCHAR(10) NOT NULL,
	PRIMARY KEY  (email_id),
	UNIQUE KEY attempt_uuid (attempt_uuid),
	UNIQUE KEY legacy_id (legacy_id),
	KEY created_gmt (created_gmt)
) ENGINE=InnoDB {charset_collate}
```

| Column | Captured email (`origin = 'captured'`) | Copied old email (`origin = 'migrated'`) |
|---|---|---|
| `attempt_uuid` | UUID v4 of the attempt | new UUID v4 |
| `legacy_id` | `NULL` | the old row's `id`; unique, so a row is never copied twice |
| `created_gmt` | UTC time of capture | see D36 mapping |
| `recipients` | JSON array of the `to` elements exactly as `wp_mail()` iterates them (a string is split on `,` as core does) | JSON array from `to_email` split on `, ` |
| `subject` | as passed, unsanitized | as stored |
| `message` | as passed, unsanitized | as stored (v1.1.6 already ran `wp_kses` on it) |
| `headers` | JSON array of header lines exactly as `wp_mail()` reads them (a string is split on line breaks as core does) | JSON array from the stored string, same split |
| `attachments` | JSON array of `{"path": absolute path, "name": override or null}` exactly as passed | JSON array of `{"ref": stored reference}` from `attachments_file` |
| `source_type`, `source_slug`, `source_confidence` | from the proven `SourceResolver`: type `plugin`, `mu-plugin`, `theme`, `core` or `unknown`; sanitized slug (`''` when unknown; a slug over 100 characters is stored as `''` with type `unknown`); confidence `medium` or `low` | `unknown`, `''`, `low` ("not recorded" in the admin) |
| `context` | `cli`, `cron`, `rest`, `ajax`, `admin` or `frontend` | `unknown` |

Capture rules:
- **Point of capture.** The `wp_mail` filter, registered at priority `PHP_INT_MAX`, so the record shows the arguments after every other plugin's `wp_mail` filter has run. The filter returns its input unchanged. This changes the v1.1.6 priority (10); because the filter changes nothing, other callbacks see the same values.
- **Stored raw.** Values are stored as `wp_mail()` receives them, without the v1.1.6 sanitizing (`sanitize_email`, `sanitize_text_field`, `wp_kses`). All output is escaped or isolated instead: the admin preview is sandboxed (1D), and v1 responses keep the v1.1.6 output format (D37). Embedded images or attachments that another plugin adds later through `phpmailer_init` are not part of `wp_mail()`'s arguments and are not recorded.
- **One statement per email:** a single prepared `INSERT`. There is no read-back and no second table.
- **Nothing is skipped for size.** Every column that holds email content is `LONGTEXT`. The remaining reasons an email is not logged are counted (D31):
  - the table is not ready (`storage_not_ready`);
  - the text is not valid UTF-8, which `wpdb` refuses to store (`encoding_unsupported`);
  - the insert fails, for example a database error or a single email larger than the server's `max_allowed_packet` (`insert_failed`);
  - an unexpected error (`capture_error`).
- No outcome columns: D21 (c) still applies, and Phase 1 shows no per-email sent or failed status.

Alternatives:
- **A.** The table and capture rules above.
- **B.** As A, but capture at priority 10 as v1.1.6 does. The record then misses changes that later `wp_mail` filters make (for example a plugin adding a recipient or a footer).
- **C.** As A, but sanitize values on the way in, as v1.1.6 does. Records then differ from what was actually sent, and resend sends the sanitized version.

Recommendation (Claude Code): **A**.

## D35: the old table becomes read-only

- From cutover, new emails go only to `wml_emails` (D34). The old table receives no new rows, edits or per-entry deletes from the new runtime.
- **Old log view.** The admin shows rows of the old table that have not been copied in a separate, read-only **Old log** view:
  - list, filters and a detail view with the isolated preview;
  - no resend, forward or delete;
  - rows that were copied are hidden (anti-join on `wml_emails.legacy_id`, which is indexed).

  The view disappears when the old table is deleted or every row has been copied.
- **Reports** (counts per day) add old rows that were not copied, so nothing is counted twice. The old log has no source data, so source reports show it as "not recorded".
- If the old table is missing or unreadable, the admin works normally without the Old log view.
- **Records:**
  - ADR-0005 (proposed in this PR) replaces ADR-0002;
  - D25 D (omit and count unrepresentable emails) and D05 (companion details keyed by legacy ID) are superseded;
  - the 1B legacy writer is removed from the capture path, and the legacy repository keeps reads only;
  - 1B's "create a missing legacy table" step is removed, so the new runtime never recreates a deleted old table.

Alternatives:
- **A.** Separate read-only Old log view, as above.
- **B.** Old rows merged into the main list. Paging across two tables by date is approximate, because `sent_date` is site-local text and `created_gmt` is UTC; around time zone or daylight-saving changes the order can be wrong. It also needs more query work in 1D.
- **C.** As A, but per-entry delete stays allowed in the Old log view (as v1.1.6 allows today).

Recommendation (Claude Code): **A**, as directed.

## D36: upgrade screen, migration and deleting the old table

**Upgrade screen.** A `manage_options` user on a site where the old table exists and has rows that have not been copied sees an admin notice linking to the screen. The notice can be dismissed, and the screen stays reachable from the plugin settings. The screen shows, as of a stated time and cached for one hour:
- the number of old emails;
- the number from the last 7 and the last 30 days (`sent_date` compared as site-local text, which matches its `Y-m-d H:i:s` format);
- the oldest date;
- the approximate size from `information_schema.TABLES` (`data_length + index_length`).

Choices:

| Choice | What happens |
|---|---|
| Copy all / last 30 days / last 7 days | Starts a migration of that scope. Before starting, a large log shows a warning that it may take a while. |
| I don't need the old log | Goes straight to *Delete old log* (below). |
| Decide later | The old table stays read-only (D35). |

**Migration (copy only).**
- At start it records the scope, the cutoff date and the highest old `id` (`wml_migration_state`, not autoloaded). Rows the old plugin writes after that (only possible after a downgrade) are offered in a later migration.
- **Batches.** Each batch reads up to 500 old rows with `id` greater than the cursor, within the scope, ordered by `id`. It inserts them with `INSERT … ON DUPLICATE KEY UPDATE legacy_id = legacy_id`, so a row is never duplicated, then advances the cursor. A run stops after 20 seconds.
- **Runners.** A chained single WP-Cron event (`wml_legacy_migration`) runs batches until the migration is done. While the screen is open, an authenticated REST step (`POST wml/v2/migration/step`, `manage_options`) also runs batches, so progress is faster. A `GET_LOCK` per site ensures only one batch runs at a time.
- **Controls.** The screen shows progress (copied, skipped, remaining) and can pause, resume or cancel. Cancelling keeps the rows already copied as normal log entries.
- **Mapping** (see the D34 table):
  - `created_gmt` is `captured_gmt` when it parses as `Y-m-d H:i:s`. Otherwise it is `sent_date` converted from the site time zone to UTC.
  - A row where neither parses is not copied. It is counted as skipped and stays in the old table.
  - Copied rows keep their content exactly as stored. Resend and forward of copied rows keep the D25 and D27 refusal rules for missing or outside-uploads references.
- **Finished** when the cursor passes the recorded highest `id`. The screen then confirms that copied plus skipped equals the number of rows in scope, and offers *Delete old log*.
- **Never touched by migration:** the old table, `wml_db_version` and `wpv_wml_settings`.

**Delete old log.**
- **Available** at any time a migration is not running.
- **Confirmation.** It requires ticking a box next to this warning: "This permanently deletes N old emails from version 1.1.6. You will not be able to go back to version 1.1.6 with this old log. Emails already copied stay in the new log. Take a backup first if you are unsure."
- **What it runs:**
  - `DROP TABLE IF EXISTS` on the exact table `{prefix}wml_entries` of the current site;
  - an empty prefix is refused;
  - after the table is gone, `delete_option( 'wml_db_version' )`.
- **Why the option is removed.** v1.1.6 creates its table only when that option is not `1.1`. Removing it means that, if someone downgrades anyway, v1.1.6 creates a new, empty table and keeps logging, instead of failing silently.
- `wpv_wml_settings` is kept.
- If the database user cannot drop tables, the screen shows the error and nothing changes.
- **Never automatic:** it runs only from that screen's explicit request (`manage_options`, REST with nonce), never from cron, upgrade or activation.

**Downgrade and re-upgrade:**
- **Before deleting:** v1.1.6 keeps working on the old table (rows already copied stay there). Emails captured by the new runtime are not visible in v1.1.6. On re-upgrade, the screen offers to copy rows written since.
- **After deleting:** v1.1.6 starts an empty log (see above). On re-upgrade, those rows are offered for migration.

**Multisite.** Each site has its own screen, migration and delete, run by that site's `manage_options` users. A network-wide bulk action is out of scope.

**Rule change.** This requires changing the AGENTS.md rule that forbids backfill and `DROP`. The rule text changes only after approval, to: "Keep the original per-site {prefix}wml_entries table, historical records, IDs, timestamp strings, attachment references, wml_db_version=1.1 and legacy option values unchanged on upgrade. No ALTER, TRUNCATE, cleanup or settings activation as an upgrade side effect, and the new runtime never writes legacy rows. Copying legacy rows into the new store and dropping the legacy table happen only when a site admin explicitly chooses them on the upgrade screen (D36), never automatically." D02 ("no required historical migration") stays true, because migration is optional.

**Delivered in** a new checkpoint **1G** (after 1E, before cutover 1F).

**Tests** (synthetic rows only):
- each scope;
- 0, 1, 499, 500, 501 rows and 100,000 rows with measured time;
- an interrupted run and resume;
- concurrent runners;
- duplicates;
- unparseable dates;
- cancel;
- rows written by v1.1.6 after the snapshot;
- delete refused while migrating, with an empty prefix and without DROP privilege;
- delete removes only the current site's table and `wml_db_version`;
- downgrade after delete: v1.1.6 recreates and logs; re-upgrade offers migration;
- multisite isolation.

Alternatives:
- **A.** As above.
- **B.** As A, plus a "Download old log as CSV" button on the screen before deleting. This brings Phase 2 export forward for the old log only. The file contains personal data, is generated in batches, and has cells escaped against spreadsheet formula injection.
- **C.** No migration. The old log can only stay read-only or be deleted.

Recommendation (Claude Code): **B**. It gives cautious users a copy before an irreversible delete, at modest cost.

## D37: the `wml/v1` API after cutover

Alternatives:
- **A.** The four v1 routes serve `wml_emails`; IDs are `email_id`.
  - **Request and response fields stay identical:**
    - `to_email` is the recipients joined with `, `;
    - `message` gets `wp_kses` on output, as v1.1.6 stored it;
    - `headers` are the lines joined with CRLF;
    - `sent_date` is `created_gmt` in site time, formatted `Y/m/d H:i:s`;
    - `files` and `dataFile` list attachment references inside uploads.
  - **Filters and date range** apply to the same fields.
  - **Unchanged:** the D27 fixes and replay safety, including refusing attachments outside uploads.
  - **Old log:** not exposed through v1.
  - **Effect:** tools that use v1 see current email.
- **B.** v1 serves only the read-only old table. Listing works; delete, resend and forward are refused. Tools using v1 see no new email.
- **C.** Remove v1 at cutover. Breaks the D07 compatibility contract.

Recommendation (Claude Code): **A**.

## D31: emails that could not be logged

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_capture_omissions` (
	reason VARCHAR(40) NOT NULL,
	omitted_count BIGINT UNSIGNED NOT NULL,
	last_seen_gmt DATETIME NOT NULL,
	PRIMARY KEY  (reason)
) ENGINE=InnoDB {charset_collate}
```

- The DDL is unchanged from revision 1. The reasons are now only the four listed in D34 (`storage_not_ready`, `encoding_unsupported`, `insert_failed`, `capture_error`); anything else is recorded as `capture_error`. Size-based reasons are gone.
- One atomic statement per event: `INSERT … VALUES (%s, 1, %s) ON DUPLICATE KEY UPDATE omitted_count = omitted_count + 1, last_seen_gmt = GREATEST(last_seen_gmt, VALUES(last_seen_gmt))`.
- If this table is itself unavailable (for example during the outage that caused `insert_failed`), the write is ignored and mail is unaffected. Counts are therefore a lower bound, and the admin text says so. Counts are never reset automatically.

Alternatives:
- **A.** The table above.
- **B.** A non-autoloaded option holding the counts. Concurrent events can lose counts.

Recommendation (Claude Code): **A**.

## D32: observed mail failures (unchanged from revision 1)

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_mail_failures` (
	failure_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	failure_code VARCHAR(40) NOT NULL,
	failed_gmt DATETIME NOT NULL,
	PRIMARY KEY  (failure_id)
) ENGINE=InnoDB {charset_collate}
```

**Writes.** A `wp_mail_failed` listener (1D) writes a code and the UTC time only. Rows are not linked to any email and are labelled "observed mail failures" (D26 B).

**Codes.** Core reports failures with the `WP_Error` code `wp_mail_failed`. For PHPMailer exceptions it adds a numeric `phpmailer_exception_code`, as the accepted proof reads it in `tests/Proofs/Correlation/AttemptObserver.php`. The message text is translated, can be customized and can contain addresses, so it is never stored or parsed. Stored codes:

| Stored code | When |
|---|---|
| `phpmailer_0`, `phpmailer_1`, `phpmailer_2` | `wp_mail_failed` with PHPMailer's `STOP_MESSAGE` (0), `STOP_CONTINUE` (1) or `STOP_CRITICAL` (2) |
| `wp_mail_failed` | `wp_mail_failed` without one of those codes |
| `other` | any other `WP_Error` code, for example from a mail plugin |

**Reads and retention.**
- Reads return at most the newest 100 rows (`ORDER BY failure_id DESC LIMIT 100`).
- Older rows are deleted by this batch-limited statement, which takes the cutoff from actual rows:

  ```sql
  DELETE FROM `{prefix}wml_mail_failures` WHERE failure_id < (
    SELECT cutoff FROM (SELECT failure_id AS cutoff FROM `{prefix}wml_mail_failures` ORDER BY failure_id DESC LIMIT 1 OFFSET 99) AS newest
  ) ORDER BY failure_id LIMIT %d
  ```

- It runs once after each insert with a limit of 100, and once per maintenance run with a limit of 1,000.
- A failed or interrupted prune can leave more than 100 rows until later prunes catch up. The cap is therefore soft on storage and hard on what is shown.

**Tests:** as in revision 1. They cover:
- each failure code, plus translated and custom messages (asserting that no message text is stored);
- ID gaps and concurrency;
- failed and interrupted prunes;
- the 101st insert;
- recovery from a 10,000-row backlog.

Alternatives:
- **A.** The table above.
- **B.** A non-autoloaded option with the newest 100 entries. Concurrent failures can overwrite each other.
- **C.** As A with a different cap.

Recommendation (Claude Code): **A**.

## D33: provisioning and its trigger (revised)

Because `wml_emails` is now the only place new email is stored, it must exist before the first email after an update. Provisioning follows the proven `Provisioner` (report §2), extended to the approved set (`wml_emails`, `wml_capture_omissions`, `wml_mail_failures`):
- one advisory lock per database and site prefix (`GET_LOCK`);
- `CREATE TABLE IF NOT EXISTS` for each table, never `dbDelta`, never `ALTER`;
- engine, columns (type, nullability, `EXTRA`) and indexes (uniqueness, column order, full length) verified through `information_schema`;
- only when all match, `wml_store_db_version` is set to `1` and re-read through the Options API;
- a mismatched table is reported and never altered;
- failures back off from 60 s, doubling to 1 h (`wml_store_provision_retry`, not autoloaded);
- an empty prefix is refused.

Readiness is verified once per request, when the request first needs storage (its first email or admin read). It is not trusted from the option alone.

Trigger alternatives:
- **A.** Provision:
  - on plugin activation;
  - on `init` of **any** request when `wml_store_db_version` (autoloaded, so checking it costs no query) differs from the code's version, respecting the lock and backoff, so after an update the first page load of any kind creates the tables;
  - on `admin_init`;
  - from an hourly WP-Cron event `wml_store_maintenance`, scheduled once provisioning succeeds. It also re-verifies and runs one failure-prune batch.

  An email sent in a request before provisioning succeeds is not logged and is counted as `storage_not_ready`.
- **B.** Provision on `admin_init` and hourly cron only, as revision 1 recommended. Every email sent between the update and the first admin visit is not logged (counted).
- **C.** Activation only. Plugin updates do not fire activation hooks, so updated sites would log nothing. Not acceptable.

Never: provisioning or migration on the `wp_mail` path.

Recommendation (Claude Code): **A**. Revision 1's ban on provisioning from front-end requests made sense when old storage still worked without the new tables. It does not hold when the new table is the only store.

## What 1C implements after approval
Only what is approved, under `src/`, still not loaded by `wp-mail-log.php`:
- **Schema and provisioning:** the schema definitions, provisioner, readiness check and trigger wiring (D33).
- **Capture:** the email writer and capture point (D34), the omission recorder (D31) and the failure store (D32; its listener is wired in 1D).
- **1B rework (D35, D37):**
  - capture writes `wml_emails` instead of legacy rows;
  - the legacy repository becomes read-only and no longer creates a missing table;
  - v1 routes serve `wml_emails`;
  - the D25 size checks are removed.
- **Tests:**
  - ported from `tests/Integration/Proofs/` (provisioning: fresh, repeated, lookalike and mismatched tables, DML-only user, interrupted and concurrent, backoff, multisite isolation);
  - capture fidelity: long, array and odd values stored exactly, invalid UTF-8 counted, priority after other filters, mail arguments unchanged;
  - legacy table, rows, DDL and options byte-identical throughout;
  - per-mail cost against v1.1.6, including a 10 MB body.

1D and 1E then add the reads, the Old log view and the reports, and 1G adds the upgrade screen, migration and delete (D36).
