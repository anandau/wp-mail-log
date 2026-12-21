# Roadmap and release gates

Phases are sequential and individually authorized. Version numbers are targets, not committed releases.

| Phase | Target | Scope | Gate |
|---|---|---|---|
| 0 ([#4](https://github.com/anandau/wp-mail-log/issues/4)) | Foundation setup | Repository docs and lightweight CI; baseline legacy upgrade regression; pin new PHP 8.1+/React tooling; clean scaffold; companion storage and outcome correlation PoCs in disposable WordPress | No historical changes, current features verified, no emails sent, results independently reviewed |
| 1 ([#5](https://github.com/anandau/wp-mail-log/issues/5)) | 2.0.0 (D14) | Clean replacement repository/capture and existing action parity, safe schema readiness, companion details, status/errors, source, secure preview and v1 compatibility | Upgrade/downgrade and mail non-interference; validated confidence and performance; adapter tests |
| 2 ([#6](https://github.com/anandau/wp-mail-log/issues/6)) | 2.0.0, with Phase 1 (D51) | Privacy/retention, extended payload decision, CSV export, test email, retry history | Explicit retention consent, secure access/export, reversible management settings, no silent truncated replay |
| 3 ([#7](https://github.com/anandau/wp-mail-log/issues/7)) | 2.2 candidate | Analytics, failure alerts, anomaly thresholds, sandbox mode, read-only abilities | Coverage-aware results, independent alerts with loop/cooldowns, opt-in interception, permissions |
| 4 ([#8](https://github.com/anandau/wp-mail-log/issues/8)) | 2.3 candidate | WooCommerce timeline, expected email engine, missing emails, form integrations | Enabled/disabled/delayed notifications, reliable event match, no inferred failures, HPOS compatibility |
| Later | TBD | Rule engine, provider delivery webhooks, multisite/agency and optional AI assistance | Separate scope, privacy, authentication and integration approval |

## Release discipline
Do not ship all phases in one release. Establish baseline tests first. No mandatory backfill or deletion. Compare historical row hashes and settings; test fresh installs and older versions, downgrade and re-upgrade, compatibility matrix, restricted storage, concurrency and mail non-interference. Run UI and package smoke on the built ZIP. Only product owner authorizes WordPress.org release.
