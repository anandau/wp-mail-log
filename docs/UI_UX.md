# Admin experience (proposed, phased)

Keep the existing admin route and familiar log workflows; create a completely new React + TypeScript frontend using WordPress-native components. New UI should remain accessible, visually consistent with WP admin and functional without external resources.

Phase 1: add status and source columns, filters, read-only error and context panels; legacy logs show Not tracked, unresolved new attempts Unknown. Clearly distinguish reported success from delivery. Load body on demand in v2; safe isolated preview with remote resources blocked. Preserve existing v1 API contract and functionality as the new UI uses a v2 read model.

Phase 2: retention preview/count and explicit confirmation, privacy policies for future logs, filtered metadata export, test email with clear result and retry history. Show incomplete/redacted/missing attachments explicitly; refuse unsafe replay.

Phase 3: overview with count, known-outcome rate and coverage; alert config, anomalies and sandbox opt-in warning. Phase 4: contextual email history in WooCommerce orders/forms; expectation states matched, missing, disabled, pending, indeterminate. Do not mark missing merely because a notification was intentionally disabled.

No placeholders or controls until behavior is implemented and permission-checked. Verify keyboard access, translated strings, responsive layout and editor/subscriber denial.
