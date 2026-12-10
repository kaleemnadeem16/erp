[← Domain index](README.md)

# Job labour costs (SP5a)

**2026-12-10 · Storage and Actions DELIVERED INACTIVE.** Internal direct labour cost on a Job, as
built from the [SP5a physical design](../phases/phase-5-sp5a-labour-physical-design.md) under
[ADR 0146](../decisions/0146-recognise-flexible-labour-evidence-without-fabricating-usage.md)
([recognition contract](job-labour-recognition.md)). No route, client or screen yet; the four
labour duties are STAGED, so every real caller is refused. Nothing is granted or activated.

## What it records

One supported method: **DIRECT_AMOUNT**, category **LABOUR_INTERNAL** — the money the company
actually spent on its own staff for a Job, in the company base currency, with the dates the work
happened (one day = `DAY`, a range = `PERIOD`), a basis text and an optional reference. No worker
names, hours or rates. The whole amount goes to the Job's DEFAULT activity.

- **Record** (`RecordJobLabourCost`; `job.labour.record` + `job.labour.amount.declare`) creates a
  labour *source* and its revision 1, **pending**.
- **Recognise** (`RecogniseJobLabourCost`; `job.labour.recognise`) accepts the source's exact latest
  revision (number + fingerprint) as a real Job cost and writes its *allocation*. Recording with
  `recognise: true` (both duties) does both in one commit.
- **Correct / void** (`CorrectJobLabourCost`; `job.labour.correct`, plus `amount.declare` for a
  CORRECT) appends a new revision with a reason. The earlier effective value stands until the new
  revision is recognised; then the allocation supersedes the old one and an *adjustment* keeps the
  signed difference (recognised 12000 → corrected 10000 → adjustment −2000). A recognised void
  removes the contribution and closes the source to further revisions.

Known actual = sum of effective allocations (latest recognised revision per source, none for a
void). Pending entries are never in it. Adjustments explain changes and are never added.

## Rules (owner decisions 2026-12-10)

1. **No recording before the Job starts.** Only ACTIVE or COMPLETED Jobs; earlier work is recorded
   after START with its true dates. RELEASED and CLOSED refuse (`LABOUR_JOB_STATE`).
2. **Pending labour blocks closing.** `JobCloseoutBlockers` adds `LABOUR_PENDING` (no amount or
   count). The close re-runs it under the Job lock, and the database refuses a closeout committed
   while a source's latest revision is unrecognised.
3. **No separate approval step.** The separate recognise duty is the control; `approval_mode` is
   always `NONE`.

Recording and correcting are allowed during a hold; recognising is refused while any hold is open
(`LABOUR_JOB_ON_HOLD`). Completion and start never look at labour.

## Storage and integrity

Migration `2026_12_19_100000_create_job_labour_costs`: `job_cost_events` (per-Job `cost_sequence`,
the cost generation; separate from `job_events`, so labour never moves the lifecycle generation),
`job_labour_sources`, `job_labour_revisions`, `job_labour_recognitions`, `job_labour_allocations`,
`job_labour_adjustments`, `job_labour_receipts`. All company-scoped with composite same-company,
same-Job foreign keys; append-only and truncate-guarded; inserts take the Job head lock and the
database clock. A deferred COMMIT check refuses a cost event without exactly the rows its operation
names, a recognised cost without its equal allocation, or a replacement without its exact
adjustment. `job_closeout_assessments` and `job_closeouts` record the `cost_sequence` they observed.
Recorded labour locks the company base currency (a FinancialActivity probe).

## Concurrency and replay

`Support\Labour\JobLabourOperation`: duties → Job (non-disclosing `JOB_NOT_FOUND`) → transaction →
duties → replay → Job head lock → duties and replay again → preconditions → source row lock →
writes and receipt. Same actor and key replays; a different request under the key is
`REQUEST_KEY_REUSED`. The same command identity from another actor replays with its own receipt; a
different intent is `COMMAND_CONFLICT`. A stale revision is `LABOUR_REVISION_STALE`.

## Not yet

API routes, generated client and the Job detail "Labour cost" section (slices S3–S4); the read
projection and `job.cost.view` (still SPECIFIED); coverage declarations; foreign currency; closed-Job
corrections and reporting snapshots (SP5b).

## Related

- [SP5a physical design](../phases/phase-5-sp5a-labour-physical-design.md)
- [Labour recognition contract](job-labour-recognition.md) · [Unified costing](job-unified-costing.md)
- [Completion and closeout](job-completion-closeout.md) · [Cost coverage](job-cost-coverage.md)
- [Jobs module README](../../backend/app/Modules/Jobs/README.md)
