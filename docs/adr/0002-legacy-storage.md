# ADR-0002: Legacy storage and companion records

Status: Proposed. No production schema change authorized.

Alternatives: alter the large legacy table (risk table locks, narrowing on downgrade), copy/migrate all historical logs (risk loss and long-running work), or keep original table and extend new attempts in companion storage. Recommend companion approach for low upgrade cost and rollback readability. Exact DDL, identity guard and degradation behavior depend on PoC. Prove identical original schema/row hashes/settings; test new/missing/partial table, concurrency, multisite, restricted permission and restore/ID reuse. Do not activate old retention settings. Unresolved overflow/replay design must be explicitly decided; do not generate truncated compatibility records that a downgrade could resend.
