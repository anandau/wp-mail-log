# ADR-0005: Primary email store, read-only legacy log and optional migration

Status: **Accepted** by Anand on 2026-12-19 (D34 A, D35 B, D36 B, D37 A on [PR #19](https://github.com/anandau/wp-mail-log/pull/19#issuecomment-7860446387)); it replaces ADR-0002. Provisioning, counters and the failure table were decided the same day (D31 B, D32 A, D33 A). Exact DDL and behavior: [Phase 1C storage](../PHASE_1C_STORAGE.md).

## Context
- **Lossy legacy table.** ADR-0002 kept `{prefix}wml_entries` as the source of truth and added companion details keyed by legacy ID. Under v1.1.6's fixed column sizes, emails with long recipient lists or subjects, array headers or attachments outside uploads cannot be stored faithfully. D25 D therefore omitted and counted them.
- **Owner direction (2026-12-19).** Anand rejected unlogged emails ("we should be logging every email send from the site") and directed:
  - new email goes to a new table;
  - the old table becomes read-only;
  - admins choose to copy all, 30 days or 7 days of the old log, or to delete it, with a clear warning about downgrade.

## Decision (proposed)
1. **New table.** Every email is stored in full in a new per-site table `{prefix}wml_emails` (D34), including WordPress 6.9 embeds. Values are captured raw at a `PHP_INT_MAX` `wp_mail` callback; a callback registered later at the same priority can still change the mail (documented limit). One insert per email, and nothing is skipped for size.
2. **Old table read-only.** `{prefix}wml_entries` becomes read-only. Rows that were not copied are shown read-only in the main list after the new emails, until they are copied or deleted (D35 B).
3. **Admin-chosen migration and delete.** Copied rows are identified by legacy `id` plus the proven NULL-aware, length-framed content key (`EntryIdentity`), so reused or recreated IDs are never confused. An upgrade screen shows the old log's size and offers a resumable, background copy (all, 30 or 7 days) and an explicit, confirmed `DROP` of the old table. The drop removes `wml_db_version`, so that a later downgrade starts a fresh log instead of failing (D36). Neither ever happens automatically.
4. **v1 routes.** The routes serve the new table with unchanged fields. v1 IDs of new records are offset beyond the legacy `INT` range, within an exact JavaScript-safe range, and parsed without rounding, so a stale legacy ID can never act on a new email. v1 needs 64-bit PHP and returns an error on 32-bit PHP (D37).
5. **Supporting storage.** Provisioning (D33 A), the not-logged counters in an option (D31 B) and the failure table (D32 A).

## Alternatives considered
- **ADR-0002 companion details plus D25 omissions.** Rejected by the owner: emails go unlogged because of table limits.
- **Widen the legacy columns with `ALTER`.** Large table rebuilds and locks during upgrade, and it still cannot store everything (array headers, attachment paths outside uploads). v1.1.6 can also narrow the columns again if its version option resets.
- **Two stores, legacy rows plus an overflow table for emails that do not fit.** Keeps downgrade visibility of most new email, but leaves two write paths and an identity guard forever.
- **Automatic migration on upgrade.** Doubles disk use without consent and runs long jobs on every site. Making it opt-in, with a 7/30-day scope, lets most users skip it.

## Consequences
- **Downgrade.** After a downgrade, v1.1.6 sees only the old table, so emails logged by the new runtime are invisible there. After the old table is deleted, v1.1.6 starts an empty log.
- **Superseded records.** D05, D20's companion design (ADR-0002) and D25 D are superseded. The AGENTS.md storage rule changes as quoted in D36.
- **Plan changes.** The 1B capture and v1 adapter are reworked in 1C. A new checkpoint 1G (upgrade screen, migration, delete) comes before cutover 1F.
- **Storage growth.** The new table grows without limit, as v1.1.6's does today. Retention stays a separate privacy decision (D08).

## Verification
Tests listed under D34, D36 and "What 1C implements" in the proposal. The 1F upgrade matrix covers:
- legacy bytes unchanged until an admin deletes;
- downgrade before and after delete;
- re-upgrade migration;
- multisite;
- a restricted database user.
