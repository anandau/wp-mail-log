# Product specification

## Positioning
WP Mail Log: email logging, monitoring and diagnostics for WordPress. Know what email was attempted, by which source, which outcomes were observed, and (with optional integrations) which expected notifications were missing. Work with the site's existing mail transport; do not build an SMTP configuration service.

## Users and jobs
- WordPress administrators: determine whether an important email was attempted and whether the transport reported success or failure.
- Developers and agencies: identify origin, diagnose recurring errors, test safe staging configurations and inspect aggregate activity.
- WooCommerce and form administrators: follow email activity alongside a business record, find missing notifications and retry safely.

## Existing features to preserve
Automatic logging, date and conditional filtering, full view, headers and attachment references, resend, forward, and deletion. No migration wizard. Admin-only access initially.

## Phased scope
- Foundation: successful/failed/unknown outcome, safe error details, source and execution context, safer preview, repository and compatibility.
- Management: retention (off for upgraded sites until explicit consent), metadata-only/conditional privacy, export (CSV first), test email, improved retry history and payload/attachment handling.
- Monitoring: meaningful analytics including coverage, deduplicated failure alerts (external channel opt-in), anomaly detection, sandbox capture/redirect/allowlist (explicit opt-in), read-only metadata-oriented Abilities API.
- Business observability: WooCommerce email timeline and expected-email engine; optional form integrations (including Form Vibes); rules, provider-confirmed delivery events and network/agency monitoring later.

## Non-goals
SMTP replacement, newsletter/campaigns, CRM, template designer, mandatory cloud/AI, invisible tracking pixels or routine auto-resend. Non-WordPress mail without observable hooks is not universally monitorable.

## Commercial decisions
Free/Pro allocation and pricing are proposals only. Keep existing functionality free; recommend basic outcomes/errors, retention, privacy and test tools in Free; validate advanced integration, monitoring and alerts as Pro. No licensing or paywall work without approval.

## Success criteria
Existing records and behavior remain accessible across updates/rollback; failures cannot prevent sending; statuses are truthful; administrators can find and diagnose failed attempts efficiently; actual runtime overhead and false-positive rates are measured before release.
