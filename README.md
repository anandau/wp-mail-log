# WP Mail Log

WPVibes' standalone WordPress email logger. This clean-slate rebuild branch preserves existing email history while preparing email monitoring, diagnostics and source identification.

- [Start here](START_HERE.md)
- [Architecture](ARCHITECTURE.md)
- [Product scope](docs/PRODUCT_SPEC.md)
- [Roadmap](docs/ROADMAP.md)
- [Development setup](docs/DEVELOPMENT.md)
- [Upgrade test plan](docs/UPGRADE_TEST_PLAN.md)
- [Decisions](docs/DECISIONS.md)
- [Implementation status](docs/IMPLEMENTATION_STATUS.md)
- [Agent instructions](AGENTS.md)

Clean-slate scaffold (inactive): `composer check`, `npm run check`. Temporary legacy baseline Vue frontend: `cd legacy && npm ci && npm run build`. Do not run E2E against a live site. See the development guide for release packaging, existing Composer dependency and current CI gaps. No modernization features are released from this branch.
