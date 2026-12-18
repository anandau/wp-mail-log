# Phase 1C: production storage proposal (decision request, D20)

Status: **proposal, not approved.** Under D20, nothing in this document is implemented until Anand approves the exact DDL and provisioning trigger. Decisions D30–D33 are requested on [PR #19](https://github.com/anandau/wp-mail-log/pull/19). Until 1F, no production code path loads any of this, so no live site is provisioned before cutover.

Basis: ADR-0002 (accepted by D20, revised design), the Phase 0B-2 proofs in `tests/Proofs/Storage/` and the [report](proofs/PHASE_0B2_REPORT.md) §2 and §5, the D21 (c) restriction (no per-email outcomes), D25 D (omission counters) and D26 B (failure panel).

## Unchanged by every option
- `{prefix}wml_entries`, its rows and IDs, `wml_db_version=1.1` and `wpv_wml_settings` are never altered, migrated or backfilled. The legacy row stays the source of truth and is written first.
- All new tables are per site (current `$wpdb->prefix`), InnoDB, and use the site's charset and collation (`$wpdb->get_charset_collate()`).
- No new table stores a recipient, subject, body, header, attachment name, file path, host name or error message.
- Creating a table is never a step in sending mail. If the tables are missing, mismatched or failing, capture writes the legacy row exactly as now, and reads fall back to legacy rows (proven in 0B-2, review F6).
- Downgrade to v1.1.6: v1.1.6 ignores these tables. They and their options stay (there is no uninstall routine, as in v1.1.6). On re-upgrade they are re-verified and reused; rows that v1.1.6 wrote in between show as "Not tracked".

## D30: companion details table (Phase 1 subset of the proven schema)

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_entry_details` (
	detail_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	entry_id INT NOT NULL,
	entry_key CHAR(64) NOT NULL,
	attempt_uuid CHAR(36) NOT NULL,
	source_type VARCHAR(20) NOT NULL,
	source_slug VARCHAR(100) NOT NULL,
	source_confidence VARCHAR(10) NOT NULL,
	context VARCHAR(10) NOT NULL,
	PRIMARY KEY  (detail_id),
	UNIQUE KEY attempt_uuid (attempt_uuid),
	KEY entry_identity (entry_id, entry_key)
) ENGINE=InnoDB {charset_collate}
```

| Column | Value | Source |
|---|---|---|
| `entry_id` | ID from this call's own successful legacy insert (same type as legacy `id`, `INT`) | `AttemptWriter` proof |
| `entry_key` | SHA-256 hex over all nine stored legacy columns, length-framed, computed from the read-back row; verified in every list and detail read (D15 B) | `EntryIdentity` proof |
| `attempt_uuid` | UUID v4 of the attempt | ADR-0002 |
| `source_type` | `plugin`, `mu-plugin`, `theme`, `core` or `unknown` | `SourceResolver` proof (report §4) |
| `source_slug` | sanitized directory or file slug (`''` when unknown, `wordpress` for core); a slug over 100 characters is stored as `''` with type `unknown` | same |
| `source_confidence` | `medium` or `low` | same |
| `context` | `cli`, `cron`, `rest`, `ajax`, `admin` or `frontend` | same |

`entry_id` is deliberately not unique: stale details of a deleted entry can coexist with a reused ID until the sweep removes them, and the identity key keeps them from being shown.

**Changes from the proof table** (`CompanionSchema` `0.1-poc`), all to avoid speculative schema:
- removed outcome columns `status`, `status_reason`, `error_code`, `error_message`, `completed_gmt`, `duration_ms` and their `status_captured` index (D21 (c): no per-email outcomes in Phase 1);
- removed `parent_entry_id` (retry history is Phase 2);
- removed `captured_gmt`: the legacy row already stores `captured_gmt`, and the details row is always read through the verified legacy row;
- removed the `source_captured` index: no Phase 1 query filters by source;
- source and context columns are `NOT NULL`, because the resolver always returns a value.

`attempt_uuid` is kept although Phase 1 does not read it: it is in the accepted ADR-0002 design and the plan, and adding a unique `NOT NULL` column to a populated table later would need a backfill migration.

Alternatives:
- **A.** The table above.
- **B.** The full proof table, including outcome and retry columns, left empty in Phase 1. Avoids a later `ALTER`, but adds unused schema that D21 (c) says not to populate.
- **C.** As A without `attempt_uuid`. Smallest table; Phase 2 retry or outcome work then needs a migration with a backfill.

Recommendation (Claude Code): **A**.

## D31: D25 omission and insert-failure counters

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_capture_omissions` (
	reason VARCHAR(40) NOT NULL,
	omitted_count BIGINT UNSIGNED NOT NULL,
	last_seen_gmt DATETIME NOT NULL,
	PRIMARY KEY  (reason)
) ENGINE=InnoDB {charset_collate}
```

- `reason` is one of the fixed `Omission::ALL` values (12 today, including `insert_failed` and `capture_error`); anything else is recorded as `capture_error`. The table therefore has at most one row per allowlisted reason.
- One atomic statement per omission: `INSERT … VALUES (%s, 1, %s) ON DUPLICATE KEY UPDATE omitted_count = omitted_count + 1, last_seen_gmt = GREATEST(last_seen_gmt, VALUES(last_seen_gmt))`. Concurrent requests never lose a count.
- A failing write (for example during the database outage that caused `insert_failed`) is ignored; mail is never affected. Counts are therefore a lower bound, and the admin text will say so.
- Counts are never reset automatically. Any reset control is out of scope for Phase 1.

Alternatives:
- **A.** The table above.
- **B.** A non-autoloaded option (`wml_capture_omissions`) holding the same array. No DDL, but each omission is a read-modify-write, so concurrent omissions can lose counts.

Recommendation (Claude Code): **A**, because B makes the D25 counts silently wrong under load.

## D32: D26 observed mail failures

```sql
CREATE TABLE IF NOT EXISTS `{prefix}wml_mail_failures` (
	failure_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	failure_code VARCHAR(40) NOT NULL,
	failed_gmt DATETIME NOT NULL,
	PRIMARY KEY  (failure_id)
) ENGINE=InnoDB {charset_collate}
```

- Written by a `wp_mail_failed` listener (1D) with a code and the UTC time only. Not linked to any entry and labelled "observed mail failures", as D26 B requires.
- **Codes (review F1).** Core fires `wp_mail_failed` with the `WP_Error` code `wp_mail_failed` and, for PHPMailer exceptions, a numeric `phpmailer_exception_code` in the error data (as the accepted proof reads it, `tests/Proofs/Correlation/AttemptObserver.php`). The reason itself exists only in the message text, which is translated, can be customized and can contain addresses or host names, so it is never stored or parsed. The allowlist is therefore what the hook reliably exposes:

  | Stored code | When |
  |---|---|
  | `phpmailer_0`, `phpmailer_1`, `phpmailer_2` | core `WP_Error` code `wp_mail_failed` whose `phpmailer_exception_code` is PHPMailer's `STOP_MESSAGE` (0), `STOP_CONTINUE` (1) or `STOP_CRITICAL` (2) |
  | `wp_mail_failed` | core `WP_Error` code `wp_mail_failed` without one of those exception codes |
  | `other` | anything else, such as a `WP_Error` with another code fired by a mail plugin |

  The panel therefore shows how often and when mail failed, not why. A finer reason would need message parsing, which is not reliable across languages and is out of scope.
- **Retention (review F2).** Reads always return at most the newest 100 rows (`ORDER BY failure_id DESC LIMIT 100`), so the panel never shows more. Older rows are deleted from the actual table contents, not from ID arithmetic, so ID gaps do not matter, and every delete is batch-limited:

  ```sql
  DELETE FROM `{prefix}wml_mail_failures` WHERE failure_id < (
    SELECT cutoff FROM (SELECT failure_id AS cutoff FROM `{prefix}wml_mail_failures` ORDER BY failure_id DESC LIMIT 1 OFFSET 99) AS newest
  ) ORDER BY failure_id LIMIT %d
  ```

  - **On the mail path:** after each successful insert, the listener runs this statement once with a limit of **100**. There is no loop and no catch-up, so one failure costs at most one insert, about 100 primary-key reads for the cutoff and 100 row deletes, however large a backlog is.
  - **In maintenance (D33):** each run executes it once with a limit of **1,000**. A backlog left by failed prunes therefore shrinks by up to 1,000 rows an hour plus up to 100 per new failure.
  - With 100 rows or fewer the subquery is empty and nothing is deleted. Concurrent prunes compute their own cutoffs and only delete rows older than some newest-100 set, so they never delete a row among the current newest 100.
  - If the insert succeeds and a prune fails or is interrupted, the table can hold more than 100 rows until later prunes catch up. The cap is therefore a soft bound on storage and a hard bound on what is read and shown.
- This cap is the only retention in this proposal, and it applies only to this new table.
- 1D tests (fake transport, no real mail): sender-stage and send-stage core failures with each exception code, a translated and a custom message (asserting no message text is stored), a plugin-emitted `WP_Error`, ID gaps, concurrent inserts, an interrupted and a failed prune, the 101st insert, and recovery from an accumulated backlog (for example 10,000 rows) proving that one failure deletes at most 100 rows and one maintenance run at most 1,000.

Alternatives:
- **A.** The table above: codes as listed, newest 100 rows read, batch-limited pruning as above (100 per failure, 1,000 per maintenance run).
- **B.** A non-autoloaded option holding the newest 100 `[code, time]` pairs, same codes. No DDL, but concurrent failures can overwrite each other, which is most likely exactly when mail is failing in bulk.
- **C.** As A with a different cap (state the number).

Recommendation (Claude Code): **A**.

## D33: provisioning, maintenance and their trigger

Provisioning follows the proven `Provisioner` (report §2), extended from one table to the set that D30–D32 approve:
- one advisory lock per database and site prefix (`GET_LOCK`, released when the connection ends);
- `CREATE TABLE IF NOT EXISTS` for each approved table, never `dbDelta` and never `ALTER`;
- each table's engine, columns (type, nullability, `EXTRA`) and indexes (uniqueness, column order, full length) are verified against the approved definition through `information_schema`;
- only when every table matches is the version option `wml_companion_db_version` set to `1` (not autoloaded) and re-read through the Options API;
- a missing or mismatched table, or a failed version write, leaves the set not ready; a mismatched table is reported and never altered; failures back off from 60 s doubling to 1 h (`wml_companion_provision_retry`, not autoloaded);
- readiness is re-verified once per request, never trusted from the option alone;
- an empty table prefix is refused.

Maintenance: the bounded orphan sweep from the proof (at most 1,000 details rows per run after a stored cursor `wml_companion_sweep_cursor`, deleting only details rows whose legacy row is gone or no longer matches, with a re-check in the `DELETE`). It never deletes legacy rows.

Trigger (takes effect only when 1F loads the new runtime):

Alternatives:
- **A.** Provision on `admin_init` for a user with `manage_options`, and run one sweep batch at most once per hour on the same hook.
- **B.** As A, plus an hourly WP-Cron event `wml_companion_maintenance`, scheduled from `admin_init`, that also provisions (respecting the backoff) and runs one sweep batch and one failure prune batch. Once scheduled, it keeps a site maintained without further admin visits. A site, such as a multisite subsite, that receives no `admin_init` after the upgrade is never scheduled and stays legacy-only (with legacy fallback) until its first admin visit; scheduling is not done from front-end or REST requests. Downgrading by replacing files leaves the event scheduled with no listener, which WordPress runs as a no-op; the new runtime's deactivation hook clears it.
- **C.** Provision on plugin activation only. Plugin updates do not fire activation hooks, so upgraded sites would stay unprovisioned. Not recommended.

Never: provisioning or sweeping on the `wp_mail` path, on front-end requests or on REST requests.

Recommendation (Claude Code): **B**.

## What 1C implements after approval
Only what D30–D33 approve, under `src/`, still not loaded by `wp-mail-log.php`:
- the schema definitions, provisioner and readiness check;
- the details writer (legacy row first, then details only when ready), the omission recorder for D31, and the failure store for D32 (its listener is wired in 1D);
- the identity-verified reader with legacy fallback, and the sweep;
- tests ported from `tests/Integration/Proofs/` (`ProvisionerTest`, `CompanionStorageTest`, `EndToEndTest`) against the production classes: fresh and repeated provisioning, lookalike and mismatched tables, DML-only user, interrupted and concurrent provisioning, backoff, multisite isolation, ID reuse and restore, fallback, sweep bounds, counter concurrency, failure cap, and legacy rows, DDL and options byte-identical throughout;
- per-mail cost measured against v1.1.6 and reported (the proof writer cost about 4 round trips; report §5).
