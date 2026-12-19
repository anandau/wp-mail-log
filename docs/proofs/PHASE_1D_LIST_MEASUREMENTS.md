# Phase 1D-2: list query plans and timings

Status: evidence for checkpoint 1D-2 (D35: "1D measures the real query plan at 100,000 and 1,000,000 rows"). The code measured is inactive until 1F.

## 1. Method

- **Test:** `tests/Integration/Candidate/D35ListMeasurementTest.php`, group `measurement`.
  - CI runs it at N = 100,000 through `composer test:measure`.
  - The 1,000,000-row run is local only: `WML_MEASURE_ROWS=1000000 composer test:measure`, about 7–11 minutes.
- **Data:** N old rows (v1.1.6 schema, unchanged) and N captured emails. Every second old row is copied with its real identity key, so the copied-row check is active.
  - The list therefore holds 1.5 N new emails and N/2 old rows not yet copied.
  - Captured emails share each second in threes and each request in fours. There are 100 failures.
  - Bodies are about 420 characters. All data is synthetic.
- **Timings:** the median of five runs. **Plans:** `EXPLAIN` of the exact SQL the code ran, from `$wpdb->last_query`.
- **Assertions:** the test checks correctness at that size (totals, the page that spans new and old emails, ordering) and the plan properties in section 3. Timings are recorded, not asserted.
- **Environment:** MySQL 8.0.46 in a disposable container with the default 128 MB InnoDB buffer pool, so at 1,000,000 rows the data does not fit in memory. PHP 8.1, WordPress 6.9, single site, on a Colima VM on an Apple-silicon Mac.
  - Absolute times at 1,000,000 rows varied between runs by up to 2–3 times, from disk and VM contention. Read them as orders of magnitude; the ratios between queries were stable.

## 2. What the measurements changed

The first run of the D35 queries as merged in 1D-1 found four problems, each fixed in this checkpoint:

| Problem (first run) | 100k | 1M | Fix |
|---|---|---|---|
| Unfiltered page 1 counted every email and every copied row on each load | 146 ms | 6.8 s | Totals cached (4.1) |
| A page read whole rows sorted by `created_gmt` with stale statistics, and near the end of the table even with fresh ones | 181 ms at offset 75,000 (scratch) | 10–56 s near the end | Deferred join with a forced covering index (4.2) |
| The copied-row check materialized every copied key for each old-part page | 0.5–0.75 s per page at 500,000 copies (scratch) | | One `legacy_source` lookup per old row (4.3) |
| The full copied count read whole rows by primary key | | | Forced covering `legacy_source` index (4.1) |

## 3. Results

Median of five runs, in milliseconds. "100k" means N = 100,000 (150,000 new emails, 50,000 old rows not copied); "1M" means N = 1,000,000 (1,500,000 new emails, 500,000 old rows not copied).

| Operation | 100k | 1M |
|---|---:|---:|
| **Page 1, unfiltered** | 1.4 | 1.4 |
| Page at the middle of the new emails (offset 75k / 750k) | 43 | 1,051 |
| Page spanning the last new emails and the first old rows | 175 | 8,879 |
| Page in the middle of the old rows | 222 | 6,229 |
| Page 1, subject contains text | 278 | 3,116 |
| Page 1, one-month date range | 102 | 2,227 |
| Page 1, "with failure" | 3.3 | 4.2 |
| Email detail | 0.4 | 0.4 |
| Failure panel | 2.8 | 3.3 |
| Recount of the cached email totals (at most hourly, after a delete, or on a page that may hold old rows) | 128 | 4,562 |
| Recount of the cached old-row total (when its fingerprint changes) | 236 | 3,263 |

**A page that may hold old rows recounts the new emails exactly** (4.1): about 4.5 s of the 6.2–8.9 s at 1M. The spanning page also skips 1.5 million new emails' index entries.
- Before review round 0 F1, these pages trusted the cached total and the old-part page took 2.1 s.
- A stale cached total could then hide a late-committed email, or move the start of the old rows.

Plans at 1M (abridged):

| Query | Plan |
|---|---|
| Page of new emails (inner query) | `created_gmt` index, backward, `Using index` (covering); outer `eq_ref` on the primary key for the page's rows only |
| Total increment | Primary-key range over about 1,000–2,000 IDs |
| Full email count | `created_gmt` index, `Using index` |
| Full copied count | `legacy_source` range, `Using index` |
| Old-part page and counts | Old table by primary key (pages) or full scan (counts); copied check as `DEPENDENT SUBQUERY` `ref` on `legacy_source`, never `MATERIALIZED` |
| Date-range email count | `created_gmt` range, `Using index` |
| Request sizes and calls (D38) | `request_id` range |

The test asserts the plan properties of each fix:
- the page's inner query uses `created_gmt`, covering and without filesort, on page 1, a middle page and the last page;
- the copied-row check is a `legacy_source` lookup and never materialized;
- the full copied count is index-only.

## 4. Changes made

### 4.1 Cached email totals (`LogList::new_totals`)
- The unfiltered number of emails and of copied old rows is counted once: IDs up to the highest ID minus 1,000 come from the covering indexes, and the last 1,000 IDs from the primary key. The two counts are added, so both come from the same reads.
- Each later read recounts that window plus every newer ID in one primary-key range:
  - an email whose ID was allocated before the count but committed after it, as with a slow transaction, is still counted;
  - so is any other change inside the window.
- The cache is cleared by the one delete path (`DeleteService`) and by activation.
- **The cache never decides which rows a page shows** (review rounds 0 and 1, F1):
  - A page that reaches the cached end of the new part, and so may hold old rows, is placed from a fresh exact count, so the boundary between new emails and old rows is always exact.
  - A page inside the new part uses the cache and recounts when it shows fewer emails than the cached total promises.
  - A late commit further below the cached highest ID than the window can leave the total reported on a page inside the new part briefly one short. It never hides an email or moves the start of the old rows.
- Every cache is recounted after an hour, which bounds any other change (direct SQL outside the window).
- Filtered totals are always counted exactly. The cache serves only the unfiltered list and the copied count.

### 4.2 Deferred join (`EmailRepository::summaries`)
- The page's IDs come from the `created_gmt` index alone. InnoDB secondary indexes carry the primary key, so this index covers `ORDER BY created_gmt DESC, email_id DESC`.
- Only the page's rows are then read.
- `FORCE INDEX (created_gmt)` is used unless a request or failure filter applies, since those keep the `request_id` index.

### 4.3 Copied-row check (`LegacyEntryRepository::not_copied`)
- `NOT EXISTS ( SELECT /*+ NO_SEMIJOIN() */ … m.legacy_id IS NOT NULL AND m.legacy_id = e.id AND key matches )`.
- The hint stops MySQL 8 turning the check into an anti-join that materializes every copied key per query. Scratch comparison with 1,000,000 old rows and 500,000 copies:

  | Query | Anti-join (materialized) | Per-row lookup |
  |---|---:|---:|
  | First old-part page | 507–748 ms | 0.4–1.0 ms |
  | Page at old offset 250,000 | 1.0–2.7 s | about 1.2 s |
  | Full count | 3.9 s | 2.3 s |

- Servers without optimizer hints read the hint as a comment. MySQL 5.7 does not convert `NOT EXISTS` to an anti-join.

## 5. Remaining costs (input for 1E and 1G)

- **Deep pages grow with the offset.** Skipping offset rows costs about 1 s per 750,000 emails at 1M. A page that may hold old rows also recounts the new emails exactly, about 4.5 s at 1.5 million (4.1). That puts such pages at 6–9 s at 1M.
  - On a site with a large old log, copying or deleting it (1G) removes the old part and this cost.
  - Page-by-page navigation from the start is unaffected.
  - Jumping to the last page of a million emails is not.
  - 1E can avoid deep offsets with "older/newer" (keyset) navigation instead of numbered pages; that is a UI choice for 1E.
- **Text searches scan.** A "subject contains" search reads every row it has to check: 5 s at 1M. This matches v1.1.6, which also searched with `LIKE '%…%'`.
- **Date filters on the old table scan it.** The v1.1.6 table has no date index, and the old table is never altered (ADR-0005), so a date filter that includes old rows reads the old table. Copying (1G) or deleting the old log removes this cost.
- **Hourly recount inside a page load.** Once an hour, or after a delete, one unfiltered page inside the new part pays the recount: about 4.5 s at 1.5 million emails on a 128 MB buffer pool, about 0.13 s at 150,000.
  - Moving that recount to the existing hourly maintenance event is a possible 1E/1G follow-up.
- **Old-row total recount** (about 3 s at 1M) happens only when the old table's highest ID or the copied count changes; during a 1G copy that means once per batch. 1G should keep it that way.
