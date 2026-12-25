# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.0-beta.7] - beta

### Changed
- The email list uses WordPress's own pagination, above and below the list: the number of emails, first and previous page, a page number you can type, next and last page (replaces Newer and Older).
- Refresh on the email list is an icon button (with a "Refresh" tooltip) instead of text.
- The email detail panel keeps Previous, Next, Delete, Forward and Resend in a footer that stays in view; the message, details, headers, attachments and history are tabs, and the message preview fills the panel's height. A failure is shown above the tabs.
- The filter builder's "Where" sits on the same line as the Field, Rule and Value labels.
- A list with no matching emails shows "No emails found." in the table.

### Added
- Forward can add files from your computer again, as in 1.1.6 (up to 10, of the types the site allows). They are kept on the site with the forwarded email, so it can be resent with them, and deleted when that email is deleted, by hand or by the clean-up setting. A resend gets its own copy.
- Attachments in the email detail panel open in a new tab when the file is still on the site: images, PDF and text are shown; other files are downloaded. Only administrators can open them.
- Source and Status filter fields. Source is picked from WordPress core, installed plugins, must-use plugins and themes, Unknown, and the senders of recent emails; Status from Logged, Failed, Failure in request and the old table. Both work with "is" and "is not", and combine with other conditions.

### Fixed
- "Don't log" rule counts on the Settings screen stayed at 0 for a rule whose ID happened to be all digits (about 1 rule in 280). Counts are also read and written straight to the database now.

## [2.0.0-beta.6] - beta

### Changed
- Search terms with a space ("Password Reset") and the To "is" filter are about three times faster: a cheap check on the value's ASCII words rules out most emails before the exact comparison of the list as shown, with the same results under every supported collation (beta.5 test report).

## [2.0.0-beta.5] - beta

### Changed
- Filters and search on To are about three times faster: values of plain ASCII without spaces, commas, quotes, brackets or backslashes are matched against the stored recipient list directly, with the same results (beta test P1–P3, PR #59). "=" and other values keep the exact comparison.
- Once every old-table email has been copied, filtered lists (search, filters, dates and statuses) no longer search the old table; the unfiltered list still does (D59, beta test P4).

### Fixed
- The "Old table" status no longer shows after the old table is deleted (beta test bug 1).
- The email details panel no longer cuts off its last 72 px, where the Resend, Forward and Delete buttons sit on long emails (beta test bug 2).
- Findings from the beta.4 QA pass (Codex, 2026-12-22):
  - QA-1: on phones (600 px and narrower) each email in Email Logs is one stacked block with labelled To, Status and Date, instead of columns too narrow to read; a long recipient list shows its first three lines.
  - QA-2: reloading the migration wizard after deleting the old table opens on Done instead of "Sorry, you are not allowed to access this page". The page stays registered; its menu entry is still hidden when there is no old table.
  - QA-3: "Try again" buttons in error notices have a white background, so their text meets contrast requirements.
  - QA-4: on phones the plugin's top bar is no longer hidden under the WordPress toolbar.
  - QA-5: the email details' section headings are level 2 under the panel title.
  - QA-6: the plugin's top bar is a labelled region.

## [2.0.0-beta.4] - beta

### Added
- Settings screen (Phase 2, under WP Mail Log, administrators only) with "Send a test email": sends through the site's own mail setup, shows what WordPress reported (including the mail error), and logs the email marked "Test" (D57). At most 5 tests a minute per administrator.
- `POST wml/v2/test-email`.
- Export on Email Logs (Phase 2, 2C, D54): a CSV of exactly what the current search, tab and filters show, new and old-table emails. Details by default (date, recipients, subject, status, source, context, failure); message and headers only when "Include message content" is ticked. Streamed in batches, at most 100,000 emails per file, with a note when cut short; cells are safe to open in spreadsheets. A message or header block over 16 MB is replaced by a note with its size.
- Automatic clean-up on Settings (Phase 2, 2D, D52): delete emails older than 7, 14, 30, 60, 90, 180 or 365 days, or a custom number up to 3,650. Off until an administrator turns it on; turning it on or shortening it first shows how many emails would be deleted and asks for confirmation. Runs once a day in batches; the old table is never touched. Settings shows the last and next clean-up.
- Privacy on Settings (Phase 2, 2E, D53): a "Log message content" switch (on by default) and rules by sending plugin or theme, recipient or subject, with "Don't log" (the email is still sent; each rule counts what it kept out) or "Log without content" (date, recipients, subject, source and status only). Rules apply to emails sent after saving; existing emails are not changed. Emails logged without content show "Content not logged" and cannot be resent or forwarded. The "Not logged so far" count is a lower bound ("At least N emails").
- Resend history (Phase 2, 2F, D56): every resend and forward (single, bulk, v1 or v2) is recorded with who did it and when. An email's details list its resends and forwards with a link to each new email, and a resent email links back to its original. When the new email was not logged, or either email was later deleted, the history says so instead of linking. New table `{prefix}wml_replays` (store version 2), which links emails by their unique ID, never by number; deleting an email deletes its history, and the hourly maintenance removes rows whose two emails are both gone.
- `GET wml/v2/logs/{id}` returns `history`.
- Attachments (Phase 2, 2G, D55): the list marks an email "Attachment missing" when a file is missing or unreadable on the site, or outside the uploads folder, so it cannot be resent or forwarded. Its details say which file and why, and explain that attachments are linked, not copied into the log. List items carry `attachments_unavailable`.
- `GET`/`POST wml/v2/settings`, `GET wml/v2/settings/retention-preview` and `POST wml/v2/settings/privacy`. Settings are stored in one option, `wml_settings`, not autoloaded.

## [2.0.0-beta.3] - beta

### Added
- The email opens in a side panel with Previous and Next (D45, PR #43).
- The old-table screen is a step-by-step wizard: Review, Migrate, Clean up, Done. The step follows the site's state, so a reload opens on the same step (D48).

### Changed
- Wording: version 1.1.6's emails are in the "old table" and 2.0's in the "new table"; the screen migrates between them. Menu "Migrate old table", tag and tab "Old table", button "Delete old table" (D48).
- A finished migration reports emails migrated and, if any, skipped; emails the new table already had count as migrated (D48).

### Fixed
- Status tab separators and row checkbox alignment on the Email Logs screen (PR #46).

## [2.0.0-beta.2] - beta

### Added
- Email Logs screen redesign (D45): search box (To or Subject), status tabs (All, Logged, Failed, Old log), a folded Filters panel with every 1.1.6 date preset plus Last 7 days, Last year and custom, AND/OR conditions, removable chips, and filters kept in the page address.
- Row actions View, Resend, Forward and Delete.
- Bulk resend (Bulk actions menu, up to 50 emails): every recipient starts unticked, one "Send to all original recipients" box, a result per email, and unconfirmed results reported as possibly sent.
- Failure banner linking to the Failed tab.
- `wml/v2/logs` `search` and `status` parameters.

### Changed
- Menu label "Email Logs" (was "Emails Logs").
- The on-screen "Logged" delivery note is removed (D46).

### Fixed
- The Old email log screen shows a completed state once every old email is copied.

## [2.0.0-beta.1] - beta

Rebuild of the plugin (Phase 1). Everything stays free.

### Added
- Every email is logged into a new `wml_emails` table without the old column size limits; the old `wml_entries` table becomes read-only (D34, D35).
- "Failed" labels for emails that WordPress reports as failed, a failure panel and a "Requests with a failure" filter (D38).
- Rebuilt React admin screen: filters, newer/older navigation, sandboxed preview (no scripts or remote loading), delete, resend and forward with every recipient confirmed.
- "Old email log" screen: background copy of all, 30 or 7 days of the old log, pause/resume/cancel, CSV download and confirmed delete of the old table (D36).
- `wml/v2` REST API; `wml/v1` keeps its contract (D37).

### Changed
- Requires PHP 8.1+ and WordPress 6.9+. Unsupported sites get an admin notice; nothing is logged or changed.

## [1.1.6] - 2026-06-25

### Fixed
- Date filter broken after the previous release.

## [1.1.5] - 2026-05-18

### Added
- Review reminder prompt displayed on the WP Mail Log admin screen after 14 days of use, encouraging a WordPress.org rating. Powered by the `wpvibes/review-reminder` library, namespaced via Strauss to prevent conflicts with other WPVibes plugins.

### Fixed
- Pagination returning identical results on pages 2 and higher. Root cause: a `LIMIT offset,count` string was passed to a single `%d` placeholder in `$wpdb->prepare()`, silently dropping the offset. Corrected to use `LIMIT %d OFFSET %d` with two separate parameters.

### Improved
- Page number now resets to 1 automatically when changing page size, applying or clearing filters, or clicking Refresh, preventing stale or empty result views.

## [1.1.2]

### Improved
- Data sanitization and escaping for enhanced security.

## [1.1.1]

### Fixed
- DB table not being created in some cases.

## [1.1]

### Added
- Initial filter and date range support.

## [1.0.2]

### Fixed
- Minor bug fixes.

## [1.0.1]

### Fixed
- Initial release fixes.
