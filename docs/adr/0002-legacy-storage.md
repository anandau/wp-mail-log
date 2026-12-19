# ADR-0002: Legacy storage and companion records

Status: Accepted (D20, Anand 2026-12-18). Each production schema change or migration still needs owner approval. **Proposed for replacement** by [ADR-0005](0005-primary-email-store.md) (2026-12-19, D34–D37 pending): if approved, this ADR becomes superseded.

Alternatives: alter the large legacy table (risk table locks, narrowing on downgrade), copy/migrate all historical logs (risk loss and long-running work), or keep original table and extend new attempts in companion storage. Recommend companion approach for low upgrade cost and rollback readability. Exact DDL, identity guard and degradation behavior depend on PoC. Prove identical original schema/row hashes/settings; test new/missing/partial table, concurrency, multisite, restricted permission and restore/ID reuse. Do not activate old retention settings. Unresolved overflow/replay design must be explicitly decided; do not generate truncated compatibility records that a downgrade could resend.

## Phase 0B-2 evidence and candidate decision (2026-12-17; superseded by the round-1 revision)
Evidence: [Phase 0B-2 report](../proofs/PHASE_0B2_REPORT.md) §2 and §5; prototypes in `tests/Proofs/Storage/`.

Original candidate (superseded; its two-tier identity was withdrawn in the round-1 revision below and was not accepted):
1. Keep `{prefix}wml_entries` as the source of truth, written first in exact v1.1.6 format. Add per-site `{prefix}wml_entry_details` with the DDL in `tests/Proofs/Storage/CompanionSchema.php` (non-unique `entry_id`, two-tier identity `entry_key` + `content_hash`, unique `attempt_uuid`).
2. Provision with `CREATE TABLE IF NOT EXISTS` under a `GET_LOCK` advisory lock, not dbDelta. Record the schema version only after `information_schema` verification. Re-verify readiness per request. Report a mismatched table and never alter it. Back off on failure (60 s doubling to 1 h). Refuse an empty prefix. Provision only from admin or cron context, never on the mail path.
3. Attach details only to the ID from the writer's own successful insert, using identity computed from the read-back row. Resolve outcomes by `attempt_uuid`.
4. Lists use the deferred join (page legacy IDs first, then verify identity). The detail view and retry linking also verify `content_hash`.
5. Orphan sweep: explicit, bounded batches, identity-based; never deletes legacy rows.

Open: D15 residual list-view risk (accept, or add `content_hash` to the list JOIN at extra I/O cost); D22 over-long values and array headers that v1.1.6 cannot store.

### Round-1 revision (2026-12-17; D15 B, D20 B; accepted by D20 on 2026-12-18)
After review round 0 the candidate changed:
- one **full, length-framed identity key** over all nine stored legacy columns, verified in list and detail views (the partial list key and separate body hash are withdrawn);
- provisioning verifies engine, column `EXTRA`, and index uniqueness and full length, and confirms the version through the Options API;
- reads fall back to legacy rows when the companion query fails;
- the orphan sweep is cursor-bounded and re-checks before deleting.

Evidence: report §2 and §5.

### Decision (2026-12-18): accepted
Anand accepted the round-1 revised design only ([D20](https://github.com/anandau/wp-mail-log/issues/4#issuecomment-7829891537)): the full-row identity key with legacy fallback. The earlier two-tier proposal is superseded. This acceptance authorizes no implementation. Phase 1 still needs its own separate authorization, and Anand must approve each production schema change or migration before it is implemented. D22 (over-long values and array headers) stays open for Phase 1 planning.
