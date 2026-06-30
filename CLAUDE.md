# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Install JS dependencies
npm install

# Build frontend (production) — outputs to build/
npm run build

# Build frontend with watch mode (development)
npm run dev

# Lint Vue/JS files
npm run lint
```

There are no PHP tests in this project.

## Architecture

WP Mail Log is a WordPress plugin that intercepts all outgoing `wp_mail()` calls, stores them in a custom database table, and provides a Vue 3 admin UI to browse, filter, delete, forward, and resend those emails.

### PHP layer

**Entry point:** `wp-mail-log.php` defines constants (`WML_URL`, `WML_PATH`, `WML_VERSION`) and requires `includes/bootstrap.php`, which contains the main `WML\WP_MAIL_LOG` singleton.

**Autoloader:** Classes in the `WML\Classes` namespace are autoloaded from `classes/`. The naming convention maps `WML\Classes\Foo_Bar` → `classes/foo-bar.php`.

**Key classes:**

| File | Class | Role |
|---|---|---|
| `classes/capture-mail.php` | `Capture_Mail` | Hooks into `wp_mail` filter; sanitizes and inserts every outgoing email into `{prefix}wml_entries` |
| `classes/db-table.php` | `DbTable` | Creates/migrates the `{prefix}wml_entries` table via `dbDelta` on `plugins_loaded` |
| `classes/api.php` | `API` (extends `WP_REST_Controller`) | Registers all REST endpoints under `wml/v1`; all routes require `manage_options` |
| `classes/settings.php` | `Settings` | Singleton that reads/writes `wpv_wml_settings` option (`deleteLogs`, `deleteDays`) |
| `classes/admin-notice.php` | `Admin_Notice` | Review-prompt notice logic |

**REST endpoints** (all `POST`, all require `manage_options`):

- `wml/v1/wml_logs` — paginated log query with date range and column filters
- `wml/v1/wml_logs/delete` — delete log entries by array of IDs
- `wml/v1/wml_logs/send_mail` — forward or resend a logged email (supports file uploads and original attachments)
- `wml/v1/settings` — save plugin settings; `params.callback` is called as a method on `Settings`

**Database table** `{prefix}wml_entries`: `id`, `to_email`, `subject`, `message` (HTML), `headers`, `attachments` (boolean string), `sent_date` (local MySQL time), `captured_gmt`, `attachments_file` (comma-separated upload-relative paths).

**Frontend data bridge:** `wp_localize_script` injects `WmlGlobalVar` with `rest_url`, `nonce` (WP REST nonce), `ajax_nonce`, `settings`, `upload_dir`, and locale/date fields.

### Vue 3 frontend (`src/`)

Built with Vite; output lands in `build/js/index.js` and `build/css/index.css`, loaded as `type="module"`.

**State:** A single Pinia store (`src/stores/maillog.js` → `useMailLogStore`) holds all mails, pagination state, date range, filters, and selected items. All REST calls live in store actions (`fetchLogs`, `deleteLog`, `forwardEmail`).

**Component tree:**

```
App.vue
├── action-bar.vue   — date picker, filter toggle, delete/forward/resend buttons
│   ├── date-picker.vue
│   └── filters.vue
│       └── conditions.vue
└── results.vue      — El-Table with row selection, opens full-view on click
    ├── full-view.vue
    ├── mail-forward.vue
    └── mail-resend.vue
```

Element Plus components are auto-imported by `unplugin-vue-components` — no manual imports needed.

### Conventions

- PHP namespace: `WML`; option names prefixed `wpv_wml_`; REST nonce action: `wp_rest`; transient/nonce for review actions: `wml_rest`
- Text domain: `wpv-wml`
- The `build/` directory is committed; always run `npm run build` before committing frontend changes
