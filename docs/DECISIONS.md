# Decision register

| ID | Decision | Status |
|---|---|---|
| D01 | Minimum WordPress 6.9+ for modernization | Accepted explicitly by Anand |
| D02 | Maintain existing user data and compatibility; no required historical migration | Required product constraint |
| D03 | New integration branch separate from main/develop | Authorized; branch named modernization |
| D04 | Clean-slate SMTP-independent email observability; React + TypeScript + native WordPress packages; Composer PSR-4 PHP | Rebuild and admin stack accepted explicitly by Anand |
| D05 | Keep original table/schema option, companion details keyed by legacy ID | Proposed pending PoC and schema review |
| D06 | PHP minimum 8.1+ in rebuilt plugin | Accepted explicitly by Anand |
| D07 | Preserve wml/v1 contract and introduce v2 incrementally | Proposed; secure fixes documented |
| D08 | Retention disabled on upgrade even if dormant old setting is true | Mandatory safety gate for proposed retention |
| D09 | Scope of extended payload and downgrade-safe replay | Open; no silent truncation or replay |
| D10 | Analytics outcome coverage, no historical inference | Required truthfulness rule |
| D11 | Read-only abilities first, opt-in, no raw PII by default | Proposed; separate permission design |
| D12 | Human-coordinated Claude/Codex PR review, owner merge | Proposed based on Webhook Craft |
| D13 | Composer/PSR-4 under src/, dev dependency pinning and review-reminder packaging | Proposed; current composer dependency is dev-main, no tracked lockfile |
| D14 | Free/Pro allocation, version numbering, timing and release packaging | Open |
| D15 | How to identify stale companion records after IDs reused/restores | Open; PoC must validate no false associations |

Accepted decisions and required constraints must not be silently changed. Design candidates are not authorization to implement later phases. Record changes with date and owner rationale in docs/adr/.
