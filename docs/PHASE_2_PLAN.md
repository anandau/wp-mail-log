# Phase 2 plan: email management, privacy and diagnostics

Status: plan for review ([issue #6](https://github.com/anandau/wp-mail-log/issues/6)); decisions D51–D57 made. Target: **2.0.0**, which is released only after Phase 2 is done (D51 C); further betas are `2.0.0-beta.N`. No release is implied. Starting point: `modernization` at `854b26f` (`v2.0.0-beta.3`).

## Authorization and fixed constraints
- **Start (D50).** Anand authorized Phase 2 on 2026-12-21, while 2.0.0 is still in beta. Progression within the phase follows D29: Claude Code works through the checkpoints below in order and merges each into `modernization` after Codex approves the exact head and all CI passes.
- **Hard stops that apply here** (`.ai/policy.md`):
  - retention and privacy behavior: D52 and D53;
  - production schema: D56. The table's exact DDL was revised in review (UUID links, 2F) and approved by Anand under D20 (D56 amendment); any other DDL needs its own approval;
  - release, versions and publishing (D51): each beta bump and tag is still Anand's.

  D51–D57 are decided (below). A change to what they decide needs Anand again.
- **Unchanged rules:**
  - no real email, credentials or customer data in tests; fake transports and disposable WordPress only;
  - logging never blocks or alters sending;
  - the old table stays read-only except for the D36 migration and delete;
  - `wml/v1` keeps its contract (D37);
  - every feature is free (D14).
- **Legacy settings.** v1.1.6 stored `wpv_wml_settings` (`deleteLogs`, `deleteDays`), but its cleanup cron was commented out, so it never deleted anything. Phase 2 never reads it to turn a feature on (D08) and never writes or deletes it, so a downgrade finds it unchanged.

## What Phase 1 already covers
- **Extended payloads.** Since D34, every email is stored in full in `wml_emails` (`LONGTEXT`, nothing skipped for size), and known-incomplete records are refused for resend and forward (D25, D27). That settles most of the old D09 question. What remains is how attachments are kept (D55).
- **CSV export of the old table** (D36). Phase 2 adds export of the main log.

## Checkpoints (in order; each needs its decisions first)

### 2A: Settings screen and the stored settings
- **The screen:** a new **Settings** item under WP Mail Log, for `manage_options` only.
  - Its slug, `wpv-wpml-settings`, is the one v1.1.6 reserved for its unused settings page. The screen ID therefore matches the existing `wml/nav_links` entry, and the plugin's top bar shows on it.
  - The nav entry's link now points at that page; in v1.1.6 it pointed at a slug that never existed.
- **Built together with 2B.** The screen opens with the test email, so it never shows an empty frame or placeholder controls (UI_UX.md).
- **Stored settings and their route:** one new option, `wml_settings`, with a `wml/v2/settings` route that validates on the server. They arrive with the first stored setting, retention (2D):
  - the option is not autoloaded and is created on first save;
  - each feature's defaults live in code, so a site that never saves keeps the defaults;
  - uninstall leaves the option in place, matching v1.1.6, which keeps its data on uninstall.

### 2B: Test email (D57)
- **Where:** a "Send a test email" form on the Settings screen: recipient (defaults to the administrator's own address), subject and a short message.
- **How it sends:** through `wp_mail()`, so it uses the site's real mail setup and plugins.
- **What it shows:**
  - the `wp_mail()` result;
  - any `wp_mail_failed` error reported during that call, with its code and message;
  - a link to the logged email.
- **How it's logged:** as an ordinary email, marked "Test" in the list (`origin = 'test'`, which fits the existing `VARCHAR(10)` column; no DDL).
  - The mark goes only to the test's own copy: the email captured directly in the plugin's own `wp_mail()` call (the first capture with the running hook stack the call itself has, before its own `pre_wp_mail`) and addressed to the test recipient alone. An email another plugin sends from anywhere inside that call (a filter, `pre_wp_mail`, the transport and its callbacks, or a result hook) is logged as usual, even to the same recipient with the same content.
  - It fails closed: when that copy can't be told apart from another email, or a filter rewrote the recipient before capture (such as a staging redirect), nothing is marked and the result says so.
  - The result links to that email in Email Logs (`wml_email` in the log's address opens it).
- **Limit:** at most 5 tests a minute per administrator, checked and reserved under a per-administrator database lock so concurrent requests can't exceed it; if the lock or the reservation fails, nothing is sent. Nonce and capability are checked on the route.

### 2C: CSV export of the email log (D54)
- An **Export** button on Email Logs exports exactly what the current search, tab and filters show (new and old-table emails).
- **Format:** UTF-8 with BOM and formula-injection protection, as the old-table CSV already does.
- **Columns:** date, recipients, subject, status, source, context and failure. The message body and headers are included only if the administrator ticks "Include message content".
- **Size:** streamed in pages, so a large log doesn't run out of memory. It holds at most 100,000 rows per file, and the file says when it was cut short.
- **Access:** an admin-only, nonce-checked download.

### 2D: Automatic clean-up (retention) (D52)
- **Setting:** "Delete emails older than N days", off on every site until an administrator switches it on (D08).
  - Choices: 7, 14, 30, 60, 90, 180 or 365 days, or a custom number.
  - Before saving, the screen shows how many emails would be deleted now and asks for confirmation.
- **What it deletes:** a daily WP-Cron job deletes from `wml_emails` in batches of 500 by `created_gmt`, using the existing index, within a time budget per run.
  - The old table is never touched; it is removed only through the D36 delete.
  - The failure records (`wml_mail_failures`) keep their own 100-row cap.
- **Multisite:** the setting applies per site.
- **Visibility:** Settings shows the last run, how many emails it deleted, and the next run.
- **Switching it off** stops future runs at once. Deleted emails are not recoverable, and the confirmation says so.

### 2E: Privacy rules for future emails (D53)
- **Rules:** an administrator adds rules that decide how future emails are logged. Each rule has a condition and an action:
  - Conditions: sending plugin or theme (from the source column), recipient contains, or subject contains.
  - Actions:
    - **Don't log**: the email is sent but not recorded. It is counted, by rule, without content, like D31.
    - **Log without content**: date, recipients, subject, source and status are kept; the message, headers and attachment references are not.
- **Global switch:** "Log message content" (on by default). Off means every new email is logged without content.
- **Scope:** rules apply only to emails sent after they are saved. Existing records are never changed.
- **How a content-less email is stored** (review F2). It is written as a normal `wml_emails` row; no DDL is needed:
  - `recipients`, `subject`, `created_gmt`, source, context, `request_id` and `call_no` are kept as usual;
  - `message` is `''`;
  - `headers`, `attachments` and `embeds` each hold the JSON object `{"wml_not_logged":"privacy"}` instead of a JSON list. The object holds no header, path, file name or CID.

  2.0.0-beta.3 already treats any of those three columns that is not a JSON list as *not intact* (`StoredEmail::from_row()`). It lists the email with those fields empty and refuses resend and forward through both `wml/v2` and `wml/v1`. So a site that goes back to beta.3 still refuses to resend a content-less email. Phase 2 reads the marker to show the reason. A genuinely empty email stays distinguishable: its `headers`, `attachments` and `embeds` are JSON lists (`[]`), so it remains intact.
- **In the admin:** an email logged without content shows "Content not logged (privacy rule)", and Resend and Forward are refused for it, with that reason (no silent truncated replay).
- **Safety:** rule evaluation runs inside capture's existing error handling, so a broken rule can never block sending.

### 2F: Resend history (D56; DDL approved)
- **What it records:** every resend and forward links the original email to the new one, with who did it, when, and the kind (resend or forward).
- **Where it shows:** the original email's panel lists its resends ("Resent by admin on … → view"), and the new email shows where it came from. Bulk resend is recorded the same way.
- **Storage:** a new table, `{prefix}wml_replays`, created with `CREATE TABLE IF NOT EXISTS` like the Phase 1 tables (no `ALTER` of `wml_emails`). Revised in review (F1): each end of a link is stored as the email's `attempt_uuid`, never as its numeric ID. `attempt_uuid` is a random UUID v4 with a unique key in `wml_emails`, and a copied old email gets a new one. An email ID reused after a database restore, or after beta.3 deletes an email, can therefore never pick up another email's history.

  ```sql
  CREATE TABLE {prefix}wml_replays (
    replay_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    original_uuid CHAR(36) NOT NULL,
    new_uuid CHAR(36) NULL,
    kind VARCHAR(10) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    replayed_gmt DATETIME NOT NULL,
    PRIMARY KEY  (replay_id),
    KEY original_uuid (original_uuid),
    KEY new_uuid (new_uuid)
  ) ENGINE=InnoDB {charset_collate}
  ```

  - `kind` is `resend` or `forward`.
  - `new_uuid` is `NULL` when the new email could not be logged. History then says "resent, but the new email was not logged".
- **Linking fails closed.**
  - An email's history is read with `original_uuid = <its attempt_uuid>`. Its origin is read with `new_uuid = <its attempt_uuid>`.
  - A history row whose other end no longer exists in `wml_emails` shows as "the other email was deleted", never as a link to a different email.
  - Deleting an email (by hand or by retention) deletes the history rows that name its UUID, before the email itself. If that step fails, nothing is deleted and the delete reports an error.
  - A clean-up removes rows whose two ends are both gone, which covers deletions made by beta.3. It runs in the existing hourly store maintenance, so no new scheduled event is added. Each run examines the next 500 history rows after a per-site cursor (option `wml_replay_prune_cursor`) and wraps to the start, so its work stays bounded however large the table is.
- **Downgrade:** v1.1.6 and 2.0.0-beta.3 ignore this table. Deleting the old table (D36) doesn't affect it.

### 2G: Attachments (D55)
- **Missing or unsafe attachments:** the panel and the list say clearly when an attachment is missing, outside uploads, or was not logged (2E). This is mostly in place already; 2G covers the cases that remain.
- **No file copies:** under the recommended D55 A, attachments stay as references to the files on the site. WP Mail Log does not copy them, so a deleted file means that email cannot be resent.

## Decisions (made 2026-12-21)
Anand 2026-12-21, asked to choose D51–D57: "We will release 2.0 after phase 2 is done. so do what you feel appropriate". D51 is therefore **C** (Phase 2 ships in 2.0.0, no separate 2.0 branch), and D52–D57 take the recommended option **A** as described in the checkpoints above.


| ID | Question | Options | Decided |
|---|---|---|---|
| D51 | How 2.0.0 final and Phase 2 share the branch | **A.** Cut `release/2.0` from `854b26f` now. Beta fixes go there (and are merged back), 2.0.0 final is tagged from it, and Phase 2 merges into `modernization` meanwhile. **B.** Pause Phase 2 merges until 2.0.0 is final. **C.** Fold Phase 2 into 2.0.0. | **C** (Anand): 2.0.0 is released after Phase 2. |
| D52 | Retention default and scope | **A.** Off everywhere until switched on; new table only; daily batched delete, preview and confirm (2D). **B.** As A, but on by default for new installs (90 days). | **A** |
| D53 | Privacy controls | **A.** Global "log message content" switch, plus rules (plugin, recipient, subject) with "don't log" or "log without content", future emails only (2E). **B.** Only the global switch. **C.** None in 2.1. | **A** |
| D54 | Export content | **A.** Metadata by default; message and headers only when ticked; filtered view; 100,000-row cap (2C). **B.** Always the full content. | **A** |
| D55 | Attachment storage | **A.** Keep references only (no copies); clear "missing" states (2G); closes D09. **B.** Optionally copy attachments into a protected folder, with a size cap, so resend works after the file is gone. | **A** |
| D56 | Resend history storage | **A.** The new `wml_replays` table above; the revised UUID DDL was approved by Anand under D20 (D56 amendment). **B.** No history table: show only "Resent" on the new email, inferred from the request. | **A**; revised DDL in 2F approved |
| D57 | Test email | **A.** As 2B: any address, logged and marked "Test", limited to 5 a minute. **B.** Only the administrator's own address. | **A** |

## Tests and gates
- PHPUnit integration tests for each route, setting and cron job. Retention uses a disposable database with synthetic rows, including concurrent runs and a time budget. A privacy rule must never change what `wp_mail()` sends or returns.
- Jest for each screen. Playwright with axe for Settings, the test email, export, retention confirmation and resend history; screenshots added to `0-screens.spec.ts`.
- Package smoke: upgrade from 1.1.6 and from 2.0.0-beta.3, downgrade to 2.0.0-beta.3 and 1.1.6, and re-upgrade, checking that `wpv_wml_settings`, the old table and `wml_emails` rows are unchanged where Phase 2 doesn't own them.
- Privacy and downgrade (F2): synthetic emails logged without content, by the global switch and by a rule. After Phase 2 → beta.3 → Phase 2:
  - resend and forward through both `wml/v1` and `wml/v2` are refused on beta.3 and on Phase 2;
  - a genuinely empty email (empty message, `[]` lists) is still resendable;
  - no header, path or CID from the original email appears in the stored row.
- Resend history and identity (F1):
  - a link is shown only when both UUIDs exist;
  - after a restore that reuses an `email_id` for a different email, no history is attached to it;
  - after beta.3 deletes one end and the site upgrades again, the row shows that email as "deleted", with no link (review F3);
  - when both ends are gone, the daily clean-up removes the row.
- Exact-SHA Codex review on every checkpoint; full GitHub CI.

## Out of scope for Phase 2
- Analytics, alerts, anomaly detection, sandbox mode and Abilities: Phase 3.
- WooCommerce and form integrations: Phase 4.
- Provider delivery events (bounces, opens), rules engines and network or agency dashboards: later.
- New capabilities beyond `manage_options`.
- Per-email delivery outcomes beyond what Phase 1 shows (D21, D38).

## Acceptance for Phase 2 as a whole
- Nothing is deleted, hidden or left unlogged unless an administrator chose it on the Settings screen, and the screen shows what each choice did.
- Sending is unchanged with every Phase 2 feature on or off, including broken rules and failed cron runs.
- Downgrade to 2.0.0-beta.3 and 1.1.6 still works, with their data unchanged.
- Each checkpoint has Codex approval at its exact head and green CI.
