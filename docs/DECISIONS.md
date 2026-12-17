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
| D13 | Composer/PSR-4 under src/, dev dependency pinning and review-reminder packaging | PSR-4 and pinned dev toolchain with committed locks accepted (D18, [ADR-0004](adr/0004-toolchain-and-layout.md)); review-reminder packaging still open |
| D14 | Free/Pro allocation, version numbering, timing and release packaging | Open |
| D15 | How to identify stale companion records after IDs reused/restores | Open; PoC must validate no false associations |
| D16 | Authorize Phase 0B as two checkpoints: 0B-1 scaffold and dev toolchain now, 0B-2 storage/correlation proofs after 0B-1 review | Accepted by Anand 2026-12-17: option B (scaffold, dev toolchain and CI only; 0B-2 stays gated). Recorded on PR #9 |
| D17 | Move legacy build tooling (Vue source, Vite, legacy npm/Composer manifests, Grunt, Playwright) to `legacy/`; root holds the clean-slate manifests | Accepted by Anand 2026-12-17: option A (keep `legacy/` with ignore protections for moved secrets and private dependencies). Recorded on PR #9; see ADR-0004 |
| D18 | Dev toolchain pins: PHPUnit 9.6 and the npm `wp-6.9` @wordpress package set (`@wordpress/scripts` 30.26.2) | Accepted by Anand 2026-12-17: option A. Recorded on PR #9; see ADR-0004 |

Accepted decisions and required constraints must not be silently changed. Design candidates are not authorization to implement later phases. Record changes with date and owner rationale in docs/adr/.
