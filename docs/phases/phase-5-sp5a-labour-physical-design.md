[← Phase 5 planning](phase-5-job-execution.md) · [Task C labour design](phase-5-task-c-j2-labour.md)

# SP5a — internal direct labour cost on a Job: physical design

2026-12-10 · Physical design, reviewed; owner approved building it and accepted all three recommendations (see [Owner decisions](#owner-decisions-2026-12-10)). Slices S1–S2 are built ([as built](../domain/job-labour-costs.md)); S3–S4 are not. Governing contracts: ADR 0146
([labour](../domain/job-labour-recognition.md)), 0147 ([coverage](../domain/job-cost-coverage.md)),
0150 ([costing](../domain/job-unified-costing.md)), 0151 ([closeout](../domain/job-closeout-reconciliation.md)),
[readiness](phase-5-implementation-readiness.md) row SP5a. No decision is reopened. No code,
migration, generated file, migration timestamp reservation, grant or activation is made here.

## Summary in plain language

A person can write down on a started Job "our own staff work for this cost 15000.0000 in our base
currency, on these dates, for this reason". No worker names, hours or rates: just the money the
company actually spent on its own labour. Writing it down (**record**) and accepting it as a real
Job cost (**recognise**) are separate permissions; someone holding both can do it in one step.

Nothing is ever edited or deleted. A mistake is fixed by adding a new version (**correct**) or a
cancelling version (**void**). The old figure stays the Job's real cost until the new version is
recognised; at that moment the system stores the exact difference (for example −2000.0000) so the
history always explains the current number, and the number is never counted twice.

The cost screen shows "recognised cost so far" and "recorded, not yet recognised" as two separate
figures, never a grand total, and always says cost coverage is **unassessed** (nobody has
confirmed all costs are in). An empty list means "nothing recorded", not zero. Labour never
blocks starting or completing a Job; a recorded-but-unrecognised entry does block **closing** it,
because that is a known open cost. All new permissions stay switched off (STAGED at most).

## Scope and fixed boundaries

In: one method (DIRECT_AMOUNT), one category (LABOUR_INTERNAL), company base currency only, whole
amount to the Job's single DEFAULT activity, Sales-origin Jobs in state ACTIVE or COMPLETED.
Out (refused, not faked): foreign currency, hours/days/units/rates/workers, external or supplier
labour (0149 Purchasing), material (0040), coverage declarations, closed-Job corrections and
reporting snapshots (SP5b), Finance/payroll posting, approval policies other than NONE.

## Tables

All in the Jobs module. Every table: `company_id` plus composite same-company/same-Job FKs,
`(company_id, id)` unique, append-only and TRUNCATE-guarded by `job_evidence_append_only_guard`,
server-clock `recorded_at` (`clock_timestamp()` in the insert guard), `down()` refusing while any
row exists. Money is `decimal(19,4)`. One additive change elsewhere: `job_activities` gains unique
`(company_id, job_id, id)` so labour rows can FK the same Job's activity.

| Table | Columns (beyond company/id/recorded_at) | Constraints |
|---|---|---|
| `job_cost_events` | job_id, `cost_sequence` int, operation, source_id, actor_id, command_identity uuid, semantic_intent_hash char(64) | Unique (company, job, cost_sequence) and (company, job, command_identity). Operation ∈ RECORD, RECORD_RECOGNISE, RECOGNISE, CORRECT, CORRECT_RECOGNISE, VOID, VOID_RECOGNISE. Insert guard locks the Job head, requires state ACTIVE/COMPLETED and a Sales origin, sets sequence = previous + 1 |
| `job_labour_sources` | job_id, activity_id, `source_no` int, method, category, cost_event_id, created_by | Stable economic component. Unique (company, job, source_no). CHECK method = DIRECT_AMOUNT, category = LABOUR_INTERNAL; activity is the Job's DEFAULT |
| `job_labour_revisions` | job_id, source_id, `revision_no`, predecessor_id, kind, amount, currency_id, fx_rate decimal(19,9), base_amount, occurred_from date, occurred_to date, occurrence_precision, basis text, source_reference varchar(120) null, reason text null, fingerprint char(64), cost_event_id, declared_by | Unique (company, source, revision_no); predecessor is same source, revision_no − 1. Kind ∈ RECORD (revision 1 only), CORRECT, VOID. Non-VOID: amount > 0, fx_rate = 1, base_amount = amount, currency = company base (guard), from ≤ to, precision DAY when equal else PERIOD, basis 1–500 chars. VOID: all money/date null. CORRECT/VOID need a reason |
| `job_labour_recognitions` | job_id, source_id, revision_id, revision_fingerprint, approval_mode, cost_event_id, actor_id | Unique (company, revision_id). approval_mode = NONE. Guard: revision is its source's latest, fingerprint matches, no open hold on the Job |
| `job_labour_allocations` | job_id, source_id, recognition_id, activity_id, category, amount, currency_id, fx_rate, base_amount, supersedes_id null | Unique (company, recognition_id) and (company, supersedes_id). Equals the recognised revision's money exactly. Not written for a VOID |
| `job_labour_adjustments` | job_id, source_id, recognition_id, from_allocation_id, to_allocation_id null, delta_base_amount (signed) | Unique (company, recognition_id). delta = to.base_amount − from.base_amount (or −from when void), checked in SQL |
| `job_labour_receipts` | job_id, actor_id, request_key varchar(120), operation, intent_hash, cost_event_id, contract_version | Unique (company, actor, request_key). Safe references only, no payload |

Deferred COMMIT trigger (`job_labour_consistency_v1`): each cost event has exactly the children its
operation names; every recognition of a non-VOID revision has its allocation; a recognition
replacing an earlier recognised revision has its adjustment, and its allocation supersedes the
previous effective one. So the database refuses a recognised cost without its allocation.

Derived, never stored: **effective contribution** of a source = allocation of its latest
recognised revision, none if that revision is VOID. **Pending** = latest revision unrecognised.
Job known actual = sum of effective allocations. Adjustments explain the bridge and are never
added to it. `cost_sequence` is the Job's cost generation for 0147: future coverage assessments
pin it, and any labour write advances it, which invalidates them. No coverage table is built here.

Separate cost-event table, not `job_events`: cost writes do not advance the lifecycle generation,
so assigning or holding a Job never conflicts with recording cost (and vice versa), and the Job
history readable with `job.view` cannot leak cost. A separate receipts table because
`job_operation_receipts` requires a lifecycle event. Recognitions and allocations stay separate
because a later split allocation needs several portions per recognition.

`JobsServiceProvider` registers a FinancialActivity probe ("job labour costs": any non-VOID
revision) in the same slice as the tables, so the company base currency locks once cost exists.

## Actions and API

Shared order in `Support\Labour\JobLabourOperation`, mirroring `JobLifecycleOperation`:
exact duties by `JobAccess` → Job lookup (non-disclosing `JOB_NOT_FOUND`) → transaction → duties
again → replay by actor key, then by command identity → Job head lock → replay again → preconditions
and expected revision → source row lock → writes → receipt. Bounded retry (3) on unique race or
deadlock only when outermost; inside a caller transaction it refuses `CONCURRENT_CHANGE`.

| Action / endpoint | Duties (all ALL scope, each checked independently) | Effect |
|---|---|---|
| `RecordJobLabourCost` · `POST /jobs/{job}/labour-costs` | record + amount.declare; with `recognise: true` also recognise | New source + revision 1 (pending), or with recognition, allocation in one commit |
| `RecogniseJobLabourCost` · `POST /jobs/{job}/labour-costs/{source}/recognise` | recognise | Recognises the exact latest revision; allocation; adjustment if it replaces a recognised one |
| `CorrectJobLabourCost` · `POST /jobs/{job}/labour-costs/{source}/corrections` | correct (+ amount.declare unless VOID); with `recognise: true` also recognise | New CORRECT or VOID revision; old effective value stands until recognised |
| `ReadJobLabourCosts` · `GET /jobs/{job}/labour-costs` | cost.view | Sources with current and effective revision, status, revision/adjustment history, known actual, pending subtotal, `coverage: UNASSESSED`, `cost_sequence` |

Bodies: `request_key`, `command_identity` (lowercase UUID); record/correct add `amount` (decimal
string, 4 dp), `currency` (must be base), `occurred_from`, `occurred_to`, `basis`, optional
`source_reference`; correct adds `kind`, `reason`; recognise/correct add `expected_revision_no` and
`revision_fingerprint`. Command response: safe references (source, revision, cost event) and the
caller's own input; no Job totals unless the caller also holds cost.view.

Reason codes (new): `LABOUR_JOB_STATE`, `LABOUR_JOB_ON_HOLD`, `LABOUR_CURRENCY_UNSUPPORTED`,
`LABOUR_BASE_CURRENCY_MISSING`, `LABOUR_REVISION_STALE`, `LABOUR_ALREADY_RECOGNISED`,
`LABOUR_SOURCE_VOIDED`. Reused: `JOB_NOT_FOUND`, `REQUEST_KEY_REUSED`, `COMMAND_CONFLICT`,
`CONCURRENT_CHANGE`, `LOCK_WAIT_TIMEOUT`.

Lifecycle rules: record and correct allowed on ACTIVE/COMPLETED, also during a hold (truth capture);
recognise refused while any hold is open; everything refused on RELEASED and CLOSED. Completion
and start never look at labour.

## Permissions

Reuse the catalogue names; no new duty. The slice that delivers each consumer moves
`job.labour.record`, `job.labour.amount.declare`, `job.labour.recognise`, `job.labour.correct` and
`job.cost.view` from SPECIFIED to **STAGED**. None becomes ACTIVE, nothing is registered with the
permission registry, no grant, seed or holder. `rate.adopt`, coverage and export duties stay
SPECIFIED. Tests use the existing fixture-activated manifest. Activation is a separate owner step.

## Lock order

Sales source fences (lifecycle only) → Job head (`service_jobs` FOR UPDATE) → labour source row(s)
in ascending id. Labour writes take no Sales fence and touch no Sales row, so they never lock
against that order. `AssessJobCloseout`/`CloseJob` keep fences → Job head and read labour under the
Job lock, so a close and a recognition serialise on the Job head. Proof required: independent-
session race tests for record ∥ close, recognise ∥ correct same source, two recognisers same
revision, fresh-key duplicates, and revoke ∥ waiting command.

## Idempotency and correction behaviour

- Same actor + key + same intent: replays the original references after re-checking current
  duties. Same key, different intent: `REQUEST_KEY_REUSED`.
- Same command identity + same intent from another actor: same result, own receipt. Different
  intent: `COMMAND_CONFLICT`. The intent hash excludes key, actor and server time.
- A fresh key and identity with an equal amount and date is a new, legitimate source: equality is
  not identity. The client keeps one command identity per form submission across retries.
- Corrections append; a recognised value is replaced only by recognising the new revision. Example:
  recognised 12000.0000, corrected to 10000.0000 and recognised → effective 10000.0000, adjustment
  −2000.0000, original rows kept. Void recognised → no effective contribution, adjustment −12000.0000.
- A stale revision (someone corrected meanwhile) refuses `LABOUR_REVISION_STALE`; nothing is
  partially written.

## Effect on closeout

`JobCloseoutBlockers` gains `LABOUR_PENDING`: the Job has a source whose latest revision is not
recognised. The code carries no amount or count, so a close-only actor learns nothing about
cost. Remedy: recognise it or record and recognise a void. Recognised cost never blocks, and
closing never claims cost completeness. `job_closeouts` and `job_closeout_assessments` gain a
nullable `cost_sequence` (the cost generation observed) for the historical snapshot. After CLOSED,
all labour writes refuse until SP5b's governed closed-Job correction path.

## Screen coverage matrix

UI destination: a "Labour cost" section in the existing Job detail RecordSheet, plus sheets for
add/correct. Shown only to cost.view holders; buttons only with the matching duties.

| Contract element | UI destination | Availability | Acceptance / omission |
|---|---|---|---|
| Record (and record + recognise) | "Add labour cost" sheet; "Recognise now" checkbox | record + declare; checkbox only with recognise; ACTIVE/COMPLETED | Saved row appears; refusal text; list refresh |
| Recognise | Row action on a pending row | recognise; no open hold | Status → Recognised; totals refresh |
| Correct / void | Row action → sheet with reason | correct (+ declare) | New pending revision shown beside effective value |
| Fields: amount, dates, basis, reference, reason | Sheet form | Base currency fixed, shown read-only | Validation messages; reopening shows saved values |
| Columns: dates, basis, effective amount, status, recorded by | Section table; phone: stacked cards | cost.view | Base-currency label; "Pending" never in total |
| Known actual / pending subtotals / coverage | Section header figures | cost.view | Two figures plus "Coverage: unassessed"; no grand total |
| Revision and adjustment history | Row expand | cost.view | Signed differences shown |
| Empty, loading, error, denied, held, closed | Section states | — | "No labour cost recorded — this is not zero"; closed and held read-only |
| Filters and sort | Not applicable | — | Per-Job list is small; date order fixed |
| Coverage declaration, foreign currency, export | Deferred | — | 0147 and SP5b slices |

## Build slices

Each slice is separately reviewable; migration timestamp reserved at implementation time after
the then-current migrations (another agent is adding Purchasing migrations).

| Slice | Files |
|---|---|
| S1 storage | `backend/database/migrations/<ts>_create_job_labour_costs.php`; `backend/app/Modules/Jobs/Models/{JobCostEvent,JobLabourSource,JobLabourRevision,JobLabourRecognition,JobLabourAllocation,JobLabourAdjustment,JobLabourReceipt}.php`; `JobsServiceProvider.php` (probe); `backend/tests/Feature/Modules/Jobs/JobLabourMigrationTest.php`; module `README.md` |
| S2 Actions + closeout | `Actions/{RecordJobLabourCost,RecogniseJobLabourCost,CorrectJobLabourCost}.php`; `Support/Labour/{JobLabourOperation,JobLabourIntent,JobLabourOutcome,JobLabourRefusal}.php`; `Support/Authority/JobDutyCatalogue.php` (STAGED); `Support/Lifecycle/JobCloseoutBlockers.php`; `Actions/{AssessJobCloseout,CloseJob}.php` (cost_sequence); tests `JobLabourActionsTest`, `JobLabourCommitTest`, `JobLabourRaceTest`, `JobLabourCloseoutTest`; `docs/domain/job-labour-costs.md` |
| S3 API + read | `Http/Requests/{RecordJobLabourCostRequest,RecogniseJobLabourCostRequest,CorrectJobLabourCostRequest,ListJobLabourCostsRequest}.php`; `Http/Controllers/Api/V1/JobLabourCostController.php`; `Http/Resources/{JobLabourCostResource,JobLabourCostCommandResource}.php`; `Queries/ReadJobLabourCosts.php`; `routes.php`; regenerated `frontend/packages/core-api`; tests `JobLabourApiTest`, `JobLabourApiSecurityTest` plus route/permission ratchets |
| S4 UI | `frontend/packages/core-ui/src/features/jobs/{job-labour-cost-section,job-labour-cost-sheet,use-job-labour-costs}.tsx`; `job-detail-screen.tsx`; `frontend/apps/e2e/tests/job-labour-cost.unit.spec.ts`; journey note in `docs/journeys/execute-a-job.md` |

## Owner decisions (2026-12-10)

The owner approved building SP5a and accepted all three recommendations:

1. **Labour before the Job is started? No.** Recording opens at START; cost incurred earlier is
   recorded once the Job starts, with its true earlier dates.
2. **Does a recorded-but-unrecognised entry block closing? Yes** (`LABOUR_PENDING`), so a Job is
   never closed with a known cost left in limbo.
3. **Approval before recognition? None for SP5a.** The separate recognise permission is the
   control; configurable approval (POLICY/REQUIRED) is a later slice and is refused, not ignored,
   until then.

## Related

- [Task C J2 labour](phase-5-task-c-j2-labour.md) · [J2 reporting](phase-5-task-c-j2-reporting.md)
- [Labour recognition](../domain/job-labour-recognition.md) · [Unified costing](../domain/job-unified-costing.md)
- [Cost coverage](../domain/job-cost-coverage.md) · [Completion and closeout](../domain/job-completion-closeout.md)
- [Readiness](phase-5-implementation-readiness.md)
