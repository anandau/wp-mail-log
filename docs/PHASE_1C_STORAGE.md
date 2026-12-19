# Phase 1C: production storage proposal (decision request, D20)

Status: **decided.** Anand decided D34 A, D35 B, D36 B and D37 A, then D31 B, D32 A, D33 A and D38 B, on 2026-12-19 ([PR #19](https://github.com/anandau/wp-mail-log/pull/19#issuecomment-7860446387)). The round-4 corrections below (identity framing, v1 ID range) refine D34 and D37 within the corrections Codex required. The corrections still need a fresh Codex review before 1C is implemented. The decisions are requested on [PR #19](https://github.com/anandau/wp-mail-log/pull/19). Until cutover (1F), no production code path loads any of this, so no live site is provisioned or migrated before then.

**Revision 2 (2026-12-19).** Anand directed a new storage model in conversation on 2026-12-19:
- every new email is logged in full in a new table;
- the old `{prefix}wml_entries` table becomes read-only;
- after upgrading, an admin sees the size of the old log and chooses to copy all of it, the last 30 days or the last 7 days into the new table, or to delete it;
- deleting the old table is possible straight away or after a migration, with a clear warning that going back to v1.1.6 with the old log is then impossible.

This revision turns that direction into exact proposals:
- **D30**, the companion details table of revision 1, is **withdrawn**. The new table holds everything a details row held.
- **D31–D33** are revised.
- **D34–D37** are new; **D38** (failure markers, decided B) was added after them.
- **Round-4 corrections (Codex F4, F6):** the identity key uses the proven NULL-aware framing and is never NULL on a copied row; v1 IDs have an exact, lossless range and fail closed outside it, and v1 needs 64-bit PHP.
- **D35 B (owner):** old rows that were not copied appear in the main list, read-only, after the new emails (see D35).
- **Round-3 corrections (Codex F4–F8):** migration identity uses a content key (F4); embeds are stored (F5); v1 IDs of new records cannot collide with legacy IDs (F6); the capture-order claim is narrowed (F7); migration selection and completion are exact (F8).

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
| Option `wml_capture_omissions` (new, not autoloaded) | Count of emails that could not be logged, by reason | D31 B |
| `{prefix}wml_mail_failures` (new) | Observed `wp_mail_failed` events: code and time only | D32 |
| Options `wml_store_db_version`, `wml_store_provision_retry`, `wml_migration_state` | Provisioning state and migration progress | D33, D36 |

All new tables are per site (current `$wpdb->prefix`), InnoDB, and use the site's charset and collation (`$wpdb->get_charset_collate()`).

## What does not change under any option
- The new runtime never inserts, updates, alters, truncates or creates `{prefix}wml_entries`, and never changes `wml_db_version` or `wpv_wml_settings`. The only exception is the explicit delete in D36, which an admin starts by hand.
- Creating a table or migrating is never a step in sending mail. Capture never changes mail arguments, return values or sending.
- Upgrading alone changes no existing data. A site whose admin never opens the upgrade screen keeps its old table exactly as it was.

## D34: the email table and what is captured (decided: A)

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_emails` (
	email_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	attempt_uuid CHAR(36) NOT NULL,
	origin VARCHAR(10) NOT NULL,
	legacy_id INT NULL,
	legacy_key CHAR(64) NULL,
	created_gmt DATETIME NOT NULL,
	recipients LONGTEXT NOT NULL,
	subject LONGTEXT NOT NULL,
	message LONGTEXT NOT NULL,
	headers LONGTEXT NOT NULL,
	attachments LONGTEXT NOT NULL,
	embeds LONGTEXT NOT NULL,
	source_type VARCHAR(20) NOT NULL,
	source_slug VARCHAR(100) NOT NULL,
	source_confidence VARCHAR(10) NOT NULL,
	context VARCHAR(10) NOT NULL,
	request_id CHAR(32) NOT NULL,
	call_no SMALLINT UNSIGNED NOT NULL,
	PRIMARY KEY  (email_id),
	UNIQUE KEY attempt_uuid (attempt_uuid),
	UNIQUE KEY legacy_source (legacy_id, legacy_key),
	KEY created_gmt (created_gmt),
	KEY request_id (request_id)
) ENGINE=InnoDB {charset_collate} AUTO_INCREMENT={start}
```

`{start}` is fixed when the table is created (D37): 1 on a site without the old table, otherwise one more than the larger of the old table's highest `id` and its `AUTO_INCREMENT` value. It only makes new and old numbers easy to tell apart in the admin. v1 safety does not depend on it (D37).

| Column | Captured email (`origin = 'captured'`) | Copied old email (`origin = 'migrated'`) |
|---|---|---|
| `attempt_uuid` | UUID v4 of the attempt | new UUID v4 |
| `legacy_id` | `NULL` | the old row's `id` |
| `legacy_key` | `NULL` | the old row's identity key (D35), never `NULL` on a copied row; with `legacy_id` unique, so the same old row is never copied twice |
| `created_gmt` | UTC time of capture | see D36 mapping |
| `recipients` | JSON array of the `to` elements exactly as `wp_mail()` iterates them (a string is split on `,` as core does) | JSON array from `to_email` split on `, ` |
| `subject` | as passed, unsanitized | as stored |
| `message` | as passed, unsanitized | as stored (v1.1.6 already ran `wp_kses` on it) |
| `headers` | JSON array of header lines exactly as `wp_mail()` reads them (a string is split on line breaks as core does) | JSON array from the stored string, same split |
| `attachments` | JSON array of `{"path": absolute path, "name": override or null}` exactly as passed | JSON array of `{"ref": stored reference}` from `attachments_file` |
| `embeds` | JSON array of `{"cid": key, "path": path}` from the WordPress 6.9 `embeds` argument, after core's normalization (a string is split on line breaks; the CID is the array key as a string, as core uses it) | `[]` (v1.1.6 did not record embeds) |
| `source_type`, `source_slug`, `source_confidence` | from the proven `SourceResolver`: type `plugin`, `mu-plugin`, `theme`, `core` or `unknown`; sanitized slug (`''` when unknown; a slug over 100 characters is stored as `''` with type `unknown`); confidence `medium` or `low` | `unknown`, `''`, `low` ("not recorded" in the admin) |
| `context` | `cli`, `cron`, `rest`, `ajax`, `admin` or `frontend` | `unknown` |
| `request_id` | the PHP request's random ID (D38) | `''` |
| `call_no` | which `wp_mail` call of the request this was: 1, 2, … (D38) | `0` |

Capture rules:
- **Point of capture.** The `wp_mail` filter, registered at priority `PHP_INT_MAX`. The record shows the arguments as they are at that callback: after every callback at a lower priority and every callback registered earlier at the same priority. A callback that another plugin registers later at `PHP_INT_MAX` runs after it and can still change the mail; that is a documented limit, tested with a later equal-priority mutator. Later per-file changes through `wp_mail_embed_args` or `phpmailer_init` are not recorded. The filter returns its input unchanged. This changes the v1.1.6 priority (10); because the filter changes nothing, other callbacks see the same values.
- **Stored raw.** Values are stored as `wp_mail()` receives them, without the v1.1.6 sanitizing (`sanitize_email`, `sanitize_text_field`, `wp_kses`). All output is escaped or isolated instead: the admin preview is sandboxed (1D), and v1 responses keep the v1.1.6 output format (D37). Embeds passed to `wp_mail()` are stored (above). Anything another plugin adds later through `phpmailer_init` is not part of `wp_mail()`'s arguments and is not recorded.
- **Embeds in preview and replay.** The preview lists embed CIDs and file names and does not load the files, so `cid:` images show as missing. Resend and forward of a record with any embed are refused as known-incomplete in Phase 1, because `wp_mail_embed_args` can have changed each embed after capture.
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

Decided: **A** (Anand, 2026-12-19), with the identity key as corrected in round 4.

## D35: the old table becomes read-only (decided: B)

Anand chose **B** on 2026-12-19: old rows that were not copied are shown in the main list, not in a separate view.

- From cutover, new emails go only to `wml_emails` (D34). The old table receives no new rows, edits or per-entry deletes from the new runtime.
- **One list, new emails first.** The main list (admin and v2) shows every row of `wml_emails`, newest first by `created_gmt DESC, email_id DESC` (a total order, because `created_gmt` has one-second resolution and many emails can share a second), then the old rows that were not copied, newest first by `id`. Old rows are marked "old log · read-only" and offer view and preview only: no resend, forward or delete.
  - **Why this order.** Old rows can only be newer than new emails if v1.1.6 wrote them during a downgrade. Sorting both tables by one date would need a full scan of the old table on every page, because the old table has no date index and its `sent_date` is site-local text. With this order, each page reads at most one page from each table, using primary keys.
  - **Index use (round 5, F10).** InnoDB secondary indexes carry the primary key, so `KEY created_gmt` serves `ORDER BY created_gmt DESC, email_id DESC`. 1D measures the real query plan (`EXPLAIN`) at 100,000 and 1,000,000 rows and reports it.
  - **Paging.** With `N` matching new emails, a page that starts at offset `o` takes rows `o…` from `wml_emails`. If that is fewer than a page, it fills up from the old table at offset `max(0, o − N)`.
  - **Tests:** many emails sharing one timestamp across page boundaries; a page that spans new and old rows; every matching row appears exactly once over all pages of a fixed dataset.
  - **Filters** apply to both parts: date range (new: `created_gmt` converted to site time; old: `sent_date`, as v1.1.6 compares it) and the text filters on recipients, subject and body.
  - **Total.** The number of old rows that were not copied is counted once and cached, because the old table is read-only. It is recounted after a migration batch, a delete of a copied record, or a re-upgrade. Filtered totals are counted per request, as v1.1.6 does today.
  - **The old part disappears** when the old table is deleted or every row has been copied.
- **Copied rows are hidden from the old part.** A row counts as copied only when `wml_emails` has its `legacy_id` **and** the same `legacy_key`, recomputed from the row as it is now (anti-join on the unique `legacy_source` index).
- **Identity key.** `legacy_key` is exactly the key proven in 0B-2 (`tests/Proofs/Storage/EntryIdentity.php`). It is the SHA-256 hex of the nine stored legacy columns in table order (`id`, `to_email`, `subject`, `message`, `headers`, `attachments`, `sent_date`, `captured_gmt`, `attachments_file`). Each column is framed as `N` when it is `NULL`, otherwise as `S`, its byte length, `:`, then its bytes.
  - In MySQL it is that file's `SQL_EXPRESSION`: `SHA2(CONCAT(IF(e.id IS NULL, 'N', CONCAT('S', LENGTH(e.id), ':', e.id)), …), 256)`, with one `IF` per column.
  - `NULL` and the empty string therefore give different keys, and neither ever makes the whole key `NULL`. This matters because the v1.1.6 DDL allows `attachments_file` to be `NULL`.
  - Every copied row must have a non-`NULL` `legacy_key`; the migration refuses to insert one without it.
  - Tests prove that PHP and MySQL agree, including for multibyte text, empty strings and a `NULL` versus empty `attachments_file`. They also cover repeat copies, hiding from the list and report counts for those cases.
  - **Same ID, different content.** If the old table was dropped and v1.1.6 recreated it after a downgrade, or a backup restore reused IDs, an old row with an already-used `id` but different content has a different key. It is shown as an old row and can be copied. The earlier copy is kept as it is.
  - **Same ID and identical content.** Such rows cannot be told apart and count as copied. No content is lost.
  - **Deleting a copied record** from the new log deletes the only row that marks the old row as copied. While the old table still exists, the old row then shows in the list again as an old row and can be copied again. The delete confirmation says so.
- **Reports** (counts per day) add old rows that were not copied (same identity rule), so nothing is counted twice. The old log has no source data, so source reports show it as "not recorded".
- If the old table is missing or unreadable, the list shows the new emails only.
- **Records:**
  - ADR-0005 replaces ADR-0002;
  - D25 D (omit and count unrepresentable emails) and D05 (companion details keyed by legacy ID) are superseded;
  - the 1B legacy writer is removed from the capture path, and the legacy repository keeps reads only;
  - 1B's "create a missing legacy table" step is removed, so the new runtime never recreates a deleted old table.

Alternatives that were offered:
- **A.** A separate read-only Old log view.
- **B.** Old rows merged into the main list. **Chosen.** The order described above replaces the strict date order that revision 2 described as approximate.
- **C.** As A, but with per-entry delete kept.

## D36: upgrade screen, migration and deleting the old table (decided: B)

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
- **Batches.**
  - Each batch selects up to 500 old rows with `id > cursor AND id <= snapshot_max` and, for a 7- or 30-day scope, `sent_date >= cutoff`, ordered by `id`.
  - Rows are inserted one at a time, in order. A row whose (`legacy_id`, `legacy_key`) already exists is counted as already copied (`INSERT … ON DUPLICATE KEY UPDATE legacy_id = legacy_id`, then the affected-row count tells which happened).
  - The cursor is saved after each row whose insert succeeded or which was already copied, so an interrupted run resumes at the first unsaved row.
  - **If a row's insert fails:** the batch stops, the cursor stays before that row, and the next run retries it. After three failed tries, the row is counted as skipped (`copy_failed`), stays in the old table and in the list as an old row, and the cursor moves past it.
  - A run stops after 20 seconds.
- **Runners.** A chained single WP-Cron event (`wml_legacy_migration`) runs batches until the migration is done. While the screen is open, an authenticated REST step (`POST wml/v2/migration/step`, `manage_options`) also runs batches, so progress is faster. A `GET_LOCK` per site ensures only one batch runs at a time.
- **Controls.** The screen shows progress (copied, skipped, remaining) and can pause, resume or cancel. Cancelling keeps the rows already copied as normal log entries.
- **Mapping** (see the D34 table):
  - `created_gmt` is `captured_gmt` when it parses as `Y-m-d H:i:s`. Otherwise it is `sent_date` converted from the site time zone to UTC.
  - A row where neither parses is not copied. It is counted as skipped (`unreadable_date`) and stays in the old table. A 7- or 30-day scope never selects it, because its `sent_date` does not compare as a recent date.
  - Copied rows keep their content exactly as stored. Resend and forward of copied rows keep the D25 and D27 refusal rules for missing or outside-uploads references.
- **Finished** when a batch selects no rows. That covers no matching rows at all, ID gaps, and rows after the cursor that are outside the scope. The screen then confirms that copied, already copied and skipped add up to the number of rows in scope (counted with the same snapshot-bounded condition), and offers *Delete old log*.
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
- each scope, including scopes with no matching rows, ID gaps and out-of-scope rows after the last match;
- a failed insert: retried, then counted as `copy_failed` after three tries, never silently passed;
- identity: copy, drop, downgrade with v1.1.6 recreating row 1 with different content, re-upgrade (the new row 1 shows and copies); a restore that reuses IDs; same ID with identical content; deleting a copied record makes the old row reappear;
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

Decided: **B** (Anand, 2026-12-19). Claude Code had recommended B: it gives cautious users a readable copy before an irreversible delete, at modest cost. A CSV is not a restorable backup, and the warning keeps telling users to take a backup.

## D37: the `wml/v1` API after cutover (decided: A)

Alternatives:
- **A.** The four v1 routes serve `wml_emails`, with v1 IDs moved out of the legacy range:
  - **v1 ID** = `email_id + 2147483648`. Legacy `id` is a signed `INT`, so it is never larger than 2147483647, and a v1 ID can never equal a legacy ID, whatever v1.1.6 writes after a downgrade.
  - **Exact range.** A v1 ID is valid only from 2147483648 to 9007199254740991 (2^53 − 1), so it is an exact integer in JSON and in JavaScript. An email whose `email_id` is above 9007197107257343 (2^53 − 1 − 2147483648) is left out of v1 lists, and v1 requests can never name it. It stays fully available in the admin and v2, where IDs are strings. At one email per millisecond, that limit is about 285,000 years away.
  - **Lossless parsing.** v1 IDs in requests are accepted only as a JSON integer or a string of 1–16 ASCII digits. They are checked against the range as integers, never through `absint`, a float or clamping. Anything else (negative, fractional, exponent, too long, out of range) is treated as an ID that cannot be found, and is never rounded to another record.
  - **64-bit PHP.** On 32-bit PHP (`PHP_INT_SIZE` < 8), these IDs do not fit in a PHP integer. All four v1 routes then return `wml_v1_unsupported_platform` (HTTP 501) instead of list, delete or replay results. The admin and v2 keep working, because they use string IDs. This is a stated limit of v1 only. The plugin's supported platform (PHP 8.1+, WordPress 6.9+) is unchanged, and the 1F platform guard does not refuse 32-bit PHP.
  - **Bulk delete.** If a delete list contains any invalid, out-of-range or legacy-range ID, the whole request is refused and nothing is deleted.
  - **Stale requests:** a `delete` or `send_mail` request with an ID of 2147483647 or less is a pre-upgrade legacy ID. It is refused with the response v1.1.6 gives for an ID it cannot find, and never touches any record. Old rows are read-only (D35).
  - **Visible compatibility change:** v1 ID numbers differ from before. A client that saved IDs before the upgrade gets "not found" instead of acting on another email. Tests prove that stale delete, resend and forward requests cannot affect new records. They also cover: the minimum offset (email 1 is v1 ID 2147483649); the upper boundary and one past it; overflow strings; mixed bulk deletes; 32-bit behavior (simulated through an injected integer size); and downgrade and re-upgrade.
  - **Request and response fields stay identical:**
    - `to_email` is the recipients joined with `, `;
    - `message` gets `wp_kses` on output, as v1.1.6 stored it;
    - `headers` are the lines joined with CRLF;
    - `sent_date` is `created_gmt` in site time, formatted `Y/m/d H:i:s`;
    - `files` and `dataFile` list attachment references inside uploads.
  - **Filters and date range** apply to the same fields, with one exception decided under D40 (2026-12-19): subject and body filters search the stored email as it was sent, not the sanitized text v1 displays, so HTML in a subject or body is matched as stored. Recipient filters search the list as v1 shows it (joined with ", ", up to three spaces around each recipient ignored).
  - **Unchanged:** the D27 fixes and replay safety, including refusing attachments outside uploads.
  - **Old rows:** not exposed through v1.
  - **Effect:** tools that use v1 see current email.
- **B.** v1 serves only the read-only old table. Listing works; delete, resend and forward are refused. Tools using v1 see no new email.
- **C.** Remove v1 at cutover. Breaks the D07 compatibility contract.

Decided: **A** (Anand, 2026-12-19), with the round-4 range and platform rules above.

## D31: emails that could not be logged (decided: B)

Anand chose **B** on 2026-12-19: these cases are rare enough that they do not need a table.

- **Storage.** A non-autoloaded option `wml_capture_omissions` holds an array of up to four entries, one per reason: `storage_not_ready`, `encoding_unsupported`, `insert_failed` or `capture_error` (anything else is recorded as `capture_error`). Each entry holds a count and the last time in UTC (`[reason => ['count' => int, 'last_gmt' => 'Y-m-d H:i:s']]`). The option never holds a recipient, subject or body.
- **Writing.** On each event: read the option, increase the count, update the time, and save with `update_option( …, false )`. A failing write is ignored; mail is unaffected.
- **Accepted limits:**
  - two events in the same moment can overwrite each other, so one count is lost;
  - during a database outage (the usual cause of `insert_failed`), the option cannot be written either.

  The admin text therefore says "at least N". Counts are never reset automatically.
- **No table.** Revision 1's `wml_capture_omissions` table is not created.

Alternatives that were offered:
- **A.** A table with one atomic statement per event.
- **B.** A non-autoloaded option. **Chosen.**

## D32: observed mail failures (decided: A)

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_mail_failures` (
	failure_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	failure_code VARCHAR(40) NOT NULL,
	failed_gmt DATETIME NOT NULL,
	request_id CHAR(32) NOT NULL,
	open_call SMALLINT UNSIGNED NOT NULL,
	PRIMARY KEY  (failure_id),
	KEY request_id (request_id)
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

Decided: **A** (Anand, 2026-12-19).

## D33: provisioning and its trigger (decided: A)

Because `wml_emails` is now the only place new email is stored, it must exist before the first email after an update. Provisioning follows the proven `Provisioner` (report §2), extended to the approved set (`wml_emails`, `wml_mail_failures`):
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

Under A, mail sent before `init` in the first request after an update (for example during `plugins_loaded`) is counted as `storage_not_ready`, because the tables are created on `init` at the earliest. Tests cover that case, a restored database without the tables, and the added front-end latency of the one provisioning request.

Never: provisioning or migration on the `wp_mail` path.

Decided: **A** (Anand, 2026-12-19). Claude Code's reasoning: revision 1's ban on provisioning from front-end requests made sense when old storage still worked without the new tables. It does not hold when the new table is the only store.

## D38: showing failures on emails (decided: B)

Anand chose **B** on 2026-12-19 ("go with our way"). D21 (c) still holds: no general per-email outcome is inferred from hook sequences. Instead, failures are linked to emails by a fact that is always true: they happened in the same PHP request.

**Why not the usual approach.** WP Mail Logging 1.17.1, checked on 2026-12-19 (`src/WPML_Plugin.php` lines 494–500 and 565), keeps the ID of the last email logged in a global variable. It writes any `wp_mail_failed` error onto that row. That row is wrong when:
- a later email in the same request was not logged;
- another plugin sends an email in the middle of a send;
- the ID is left over from an earlier, successful email.

It also stores the raw error text. We do none of this.

**Request ID.**
- Each PHP request (page load, cron run, REST call, CLI command) gets one random ID: 32 lowercase hex characters from `random_bytes(16)`. It is created the first time it is needed and is the same for the rest of the request.
- It identifies nothing about the user or site. It is stored on every email captured in the request (`wml_emails.request_id`; `''` on copied rows) and on every failure (`wml_mail_failures.request_id`).
- **Call number (round 6, F11).** Our `wp_mail` callback numbers its calls within the request (1, 2, …). The number counts every call, including one whose logging then fails. Each captured email stores its own number in `wml_emails.call_no`.
  - **No reuse past the column's range (round 7, F12).** Calls 1 to 65,535 get unique numbers. Every later call in the same request (possible only in a very long CLI or cron run) gets no number: `call_no` 0, and while it is open `open_call` 0. The counter never wraps or repeats a number. Those calls are still logged, but their failures get the request marker, never a **Failed** label. Numbers 1 to 65,535 that were already given keep their meaning. Anand approved this on 2026-12-19.
- **Send order without timestamps (round 5, F9).** The failure row also stores `open_call`: the number (1, 2, …) of the `wp_mail` call that was still in progress when the failure arrived, or 0 if none was. It comes from request-local state, not from `created_gmt` or `failed_gmt`, which have one-second resolution and cannot order events within a second.
  - Our `wp_mail` callback sets the open call to its own call number.
  - The open call is cleared (set to 0) when:
    - `wp_mail_succeeded` fires;
    - `wp_mail_failed` fires, after the failure row is written;
    - `pre_wp_mail` (observed at `PHP_INT_MAX`) returns a non-`null` value, because another plugin then sent the mail and core fires neither action.
  - So a failure fired by other code after the email already finished or was handed off, or before any capture, is stored with `open_call` = 0.
  - **Schema changes:** Anand approved `open_call` on 2026-12-19 (D20). On the same day, Anand also approved adding `wml_emails.call_no` and dropping `wml_mail_failures.mail_calls` (round 6, F11).

**What the list shows.** For each failure among the newest 100 (D32), the list looks up the emails with the same `request_id` (indexed; one query per page, for the page's request IDs).

| Situation | What is shown |
|---|---|
| `open_call` > 0, and an email of that request has `call_no` = `open_call` | **That email** gets a **Failed** label with the code and time. Its tooltip says "A mail error was reported while this email was being sent". This is a stored link between the failure and the exact call that was open, so it never depends on how many rows the request still has |
| Any other failure in a request that logged emails: `open_call` 0, or the open call's email was not logged (its insert failed) or has been deleted | Each email from that request gets a marker "1 failure among N emails in this request", linking to a filtered list of those emails |
| The request logged no email (for example its logging failed) | The failure appears only in the panel |

- **The panel** links each failure to "emails from this request".
- **A list filter**, "Requests with a failure", finds every affected email at once.
- **An email without a mark** is not shown as "sent". It is simply shown without a status, as in D21 (c).

**Residual limit (documented in the tooltip and the readme).** **Failed** can still be wrong if, while a call is open, other code fires `wp_mail_failed` for a different reason. For example, a `phpmailer_init` callback fires it by hand for an unrelated problem, or the send is aborted by an uncaught exception in another plugin's filter and caught higher up, leaving the call open. Core itself fires `wp_mail_failed` while a call is open only for that call's own failure.

**Not changed:**
- v1 responses (D37);
- what is stored about a failure (code and time only, D26);
- no outbound header or argument is touched.

**Retention.** Markers exist only while the failure is among the stored newest 100 rows (D32).

**Tests (fake transport):**
- one email that fails;
- a genuine failure of one email (label shown);
- one email that succeeds, then an unrelated `wp_mail_failed` fired directly in the same request and second (`open_call` 0, so no label, only the request marker);
- a failure fired before any capture (`open_call` 0: panel only);
- a short-circuit by `pre_wp_mail`, then a direct failure (no label);
- an exception that aborts a send, then a direct failure (the documented residual case, pinned by a test);
- three emails with one failure: only the email whose call was open is labelled;
- F11: A's insert fails, A genuinely fails, then B is logged and succeeds (B: no label, marker only);
- F11: A and B are both logged, A fails, B succeeds, then A is deleted (B: no label);
- both F11 cases with every event in the same second;
- F12 boundaries: calls 65,534, 65,535, 65,536 and 65,537, where call 65,535 succeeds and 65,536 fails, with 65,536's capture logged, failed and deleted. Call 65,535 never gets a label; 65,536 gets a marker only.
- a nested send: email B sent from inside A's send (B succeeds and clears the open call, so a later failure of A gets a marker, not a label) and from a failure handler;
- a send whose logging failed;
- copied rows (never marked);
- a request with more than 100 failures.

Alternatives that were offered:
- **A.** Request markers only, never a **Failed** label.
- **B.** A, plus the **Failed** label. **Chosen.** As decided, the label was limited to requests with one logged email. After round 6 (F11), Anand approved linking it by call number instead; that also labels the right email in requests that sent several.
- **C.** The "last logged email" approach of other loggers.

## What 1C implements after approval
Only what is approved, under `src/`, still not loaded by `wp-mail-log.php`:
- **Schema and provisioning:** the schema definitions, provisioner, readiness check and trigger wiring (D33).
- **Capture:** the email writer and capture point (D34), the omission recorder on its option (D31 B) and the failure store (D32; its listener is wired in 1D).
- **1B rework (D35, D37):**
  - capture writes `wml_emails` instead of legacy rows;
  - the legacy repository becomes read-only and no longer creates a missing table;
  - v1 routes serve `wml_emails`;
  - the D25 size checks are removed.
- **Tests:**
  - ported from `tests/Integration/Proofs/` (provisioning: fresh, repeated, lookalike and mismatched tables, DML-only user, interrupted and concurrent, backoff, multisite isolation);
  - capture fidelity: long, array and odd values stored exactly; string, array and keyed embeds with CIDs; invalid UTF-8 counted; a later-registered equal-priority mutator (documented limit); mail arguments unchanged;
  - D38: request IDs and call numbers stored on emails, request IDs on failures, `open_call` tracking through `wp_mail_succeeded`, `wp_mail_failed` and `pre_wp_mail`;
  - v1: ID offset, stale legacy IDs refused for delete, resend and forward, replay of records with embeds refused;
  - legacy table, rows, DDL and options byte-identical throughout;
  - per-mail cost against v1.1.6, including a 10 MB body.

1D and 1E then add the reads (the main list including old rows), the reports, and 1G adds the upgrade screen, migration and delete (D36).
