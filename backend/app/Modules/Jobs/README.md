# Jobs module

The **disabled** Phase 5 Jobs foundation (SP0b; [design](../../../../docs/phases/phase-5-sp0a-design.md), [delivery contract](../../../../docs/phases/phase-5-sp0a-delivery-contract.md)).
It is eleven tables and their models (four from SP0b, four from J1-F1, three from the Phase 5 Batch 1 receiver). **Nothing public can create a real Job**. Protected command routes are delivered but all Jobs duties remain disabled; no ACTIVE duty, registered permission or grant. The single writer of a Sales-origin Job is the internal receiver `Actions\ReceiveReleasedService`, reachable only from the Sales release coordinator inside its transaction and refused while `job.receive` is not an ACTIVE, explicitly granted duty (all are SPECIFIED).

## Phase 5 Batch 1 — the Sales-release receiver (disabled; [domain doc](../../../../docs/domain/job-receiver.md))

- Migration `2026_12_13_200000_create_job_receiver_foundation`: **`job_sales_origins`** (the Sales lineage: `(company, job)` unique, `(company, release_event)` unique, composite FKs to `job_handover_origins` and
  `handover_release_events`; kept OUT of the source-neutral generic origin, which a future maintenance/warranty origin will mirror with its own table), **`job_baseline_components`** (the accepted deliverable
  text and exact agreed conditions, bound to baseline, release event, allocation, issued line and completion basis; a guard proves they equal the release event's facts) and **`job_activities`** (exactly one
  DEFAULT activity per Job). All append-only and truncate-guarded by the Jobs guard; a deferred COMMIT constraint refuses a Sales Job without its RELEASE event, baseline v1, exactly one component and its
  default activity; `down()` refuses while any row exists.
- `ReceiveReleasedService` implements the Sales-owned port `ReleasedServiceReceiver`: it proves the verified release is current on this very connection and transaction, independently requires `job.receive`
  of the releasing actor (re-read as a current active member, the duty ACTIVE and company-wide), numbers the Job (`Numbering\JobNumbering`, series `JOB`), and writes the Job, RELEASE event (head, sequence 1,
  generation 0→1), baseline v1 (scope = the verified deliverable text), generic origin, Sales lineage, component and default activity — never committing, never starting a transaction of its own. A
  business replay is resolved by Sales before the receiver is reached; the database refuses a second Job for the same release event.
- `Support\Release\SalesJobOrigins` implements `JobSalesOrigin`. `JobExecutionContextVerifier` is bound to Sales' `SalesJobExecutionContextVerifier`, which refuses any Job without a Sales lineage row
  (`SOURCE_CONTEXT_UNAVAILABLE`); `UnavailableJobExecutionContextVerifier` remains the class for explicit fail-closed use. Completion and closeout are internal, disabled Actions (`CompleteJob`, `AssessJobCloseout`, `CloseJob`; see [completion and closeout](../../../../docs/domain/job-completion-closeout.md)): migration `2026_12_14_100000` extends the operation allowlist with COMPLETE and CLOSE and adds `job_completions`, `job_closeout_assessments` and `job_closeouts`; `job.complete` and `job.close` stay SPECIFIED.

## SP5a — internal labour cost (disabled; [domain doc](../../../../docs/domain/job-labour-costs.md))

- Migration `2026_12_19_100000_create_job_labour_costs`: `job_cost_events` (per-Job `cost_sequence`; never moves the lifecycle generation), `job_labour_sources`, `job_labour_revisions`,
  `job_labour_recognitions`, `job_labour_allocations`, `job_labour_adjustments`, `job_labour_receipts`; append-only, Job-head-locked inserts, deferred COMMIT completeness;
  `job_closeout_assessments`/`job_closeouts` gain nullable `cost_sequence`; a deferred check refuses a closeout while labour is pending. A FinancialActivity probe locks the base currency.
- Actions `RecordJobLabourCost`, `RecogniseJobLabourCost`, `CorrectJobLabourCost` through `Support\Labour\JobLabourOperation` (no Sales fence; Job head lock; replay by key and command
  identity). `JobCloseoutBlockers` adds `LABOUR_PENDING`. Duties `job.labour.record`, `.amount.declare`, `.recognise`, `.correct` and `job.cost.view` are **STAGED**.
- API: `Http\Controllers\Api\V1\JobLabourCostController` (`jobs/{job}/labour-costs`) over the Actions and `Queries\ReadJobLabourCosts` (one-statement snapshot); command answers carry no amounts.

## Read-only API (disabled)

[Contract and security checklist](../../../../docs/domain/job-read-api.md): `GET /api/v1/jobs`,
`GET /api/v1/jobs/{job}` and `GET /api/v1/jobs/{job}/history` wrap the existing
`Queries\ReadJobs`, `JobReadFilter` and safe `JobReadProjection` through Form Requests and
explicit Resources. Every endpoint requires exact current `job.view` with ALL scope in both
Request and fenced query. Missing/foreign Jobs return identical 404s. No duty or grant is activated.

## Command API (disabled)

[Jobs command API contract](../../../../docs/domain/job-write-api.md) documents the seven POST adapters
and source-eligible minimal operation-context GET. Existing Actions retain lifecycle, source,
transaction, lock and retry ownership. No general Job view duty is required for a command.

## Interactive execution UI (disabled; independent workstream)

[Interaction and lookup contract](../../../../docs/domain/job-execution-ui.md) and
[operator journey](../../../../docs/journeys/execute-a-job.md). Exact-duty commands reuse the
approved API; command-only employees enter a known Job without general Job/Sales/member reads.
The assignment selector proves current same-Job source eligibility before returning bounded
active-employee ID/name choices. Whole-deliverable completion confirmation remains deferred
pending owner approval of its minimal attestation-text disclosure contract.

## Owns

- Tables (`2026_10_22_090000_create_jobs_foundation`): `service_jobs` (code, state RELEASED/ACTIVE/COMPLETED/CLOSED, generation ≥ 1; the Laravel queue's `jobs` table is
  unrelated), `job_handover_origins` (the future receiver receipt: points at the Job, one per Job, one per purpose + business identity), `job_baselines`
  (declared scope basis, versioned, same-Job predecessor chain) and `job_events` (sequence and generation, both unique per Job).
- Origins, baselines and events are append-only through `job_evidence_append_only_guard` (this module's own, never the Documents guard). `down()` refuses while
  any row exists, fixtures included.
- J1-F1 (`2026_10_26_090000_create_job_lifecycle_foundation`; [design](../../../../docs/phases/phase-5-task-d-j1-foundation.md), [proposal](../../../../docs/phases/phase-5-task-d-j1-f1-proposal.md)) adds four more
  append-only evidence tables, each also truncate-guarded by the same `job_evidence_append_only_guard`: `job_assignment_events` (a continuous same-Job responsibility chain to a
  company user; records responsibility only, grants nothing), `job_holds` and `job_hold_resolutions` (independent JOB-scope holds; a resolution names exactly one hold) and
  `job_operation_receipts` (an actor's request key to a result event; safe references, no response payload). `job_events` gain `command_identity` and `semantic_intent_hash`
  (present together, unique per Job) and a `(company, job, id)` key for same-Job foreign keys.
- Lifecycle coherence is enforced by the database at COMMIT (`job_lifecycle_consistency_v1`, deferrable constraint triggers): the initial release, each successor against its
  predecessor, the head against the latest event, exactly one child per ASSIGN/HOLD/RESOLVE_HOLD (none for START), a receipt from each command's own actor, START only with a
  recorded responsibility and no unresolved hold, and an operation allowlist (RELEASE, ASSIGN, HOLD, RESOLVE_HOLD, START, plus COMPLETE and CLOSE from migration `2026_12_14_100000`; termination, cancellation and reopening are refused).
  Writers take the Job head lock first (`job_lifecycle_evidence_guard_v1`), so concurrent writers serialise. The head's company, id and code are fixed once it has evidence.
  A hold blocks ordinary mutation: START and ASSIGN are refused while any earlier hold is unresolved; only a further HOLD and a named RESOLVE_HOLD are exceptions.
  Lifecycle time is the database server's: the event's `recorded_at` is `clock_timestamp()` read inside `job_lifecycle_evidence_guard_v1` after the head lock is held, a hold's
  `effective_from` and a resolution's `resolved_effective_at` are taken from their event, and receipts take the server clock; any value a writer supplies is discarded
  (the columns keep whole seconds). `occurred_at` stays the writer's claim, with its stated precision.
- J1 runtime Actions (internal, issue #62; batch with J-AU0): `Actions\AssignJobResponsibility` (`job.assign`), `StartJob` (`job.start`), `PlaceJobHold` (`job.hold`) and `ResolveJobHold` (`job.hold.resolve`), all through `Support\Lifecycle\JobLifecycleOperation`. Order: exact duties by `JobAccess` (a currently active member, each duty's own ALL scope) before the Job is looked up → one non-disclosing `JOB_NOT_FOUND` for absent or foreign → **replay before freshness** (the actor's own key resolves its original event; a stable command identity already applied resolves the same event for any key or actor when the semantic intent is identical, another actor getting only its own receipt; a different request under either conflicts) → for new work only: the `JobExecutionContextVerifier` port is entered first (source fences before the Job lock, same transaction, fail-closed `UnavailableJobExecutionContextVerifier` is the only binding, so a new command is refused until a reviewed source integration exists), then the Job head is locked, replay is looked up again (the lock is the serialisation point), the declared expected versions (generation required; baseline version, assignment sequence, open holds and the source vector optional) are compared and the operation's preconditions run → event, exact child, head advance and the actor's receipt in one transaction, with database times. `JobLifecycleIntent` is the canonical v1 intent (semantic hash excludes key, actor and server time); `JobLifecycleOutcome` exposes safe references only. Preconditions: ASSIGN and START are refused while any hold is open; START needs recorded responsibility, a RELEASED Job and a ready verified context; RESOLVE_HOLD names exactly one open same-Job hold; a further HOLD is always allowed. Bounded retry (3) restarts the whole operation on a lost unique race or deadlock when this is the outermost transaction; inside a caller's transaction it refuses (`CONCURRENT_CHANGE`) because an aborted transaction cannot continue, and no durable success exists before the caller's own COMMIT. **The four duties are SPECIFIED, so every caller is refused today**; there is no Job creation, RELEASE writer, receiver, source adapter, route, permission registration or migration.
- Installing checks that stored SP0b evidence already satisfies these rules and aborts, changing nothing, if it does not. `down()` locks the tables, then refuses while any new
  table has a row or any event carries a command identity.
- `Support\ReleasedServiceInput` and `ReleasedServiceValidator`: a typed value object and a pure shape check. They are not an entry point.
- J-AU0 (non-operative access foundation, issue #63; [Task F plan](../../../../docs/phases/phase-5-task-f-jobs-access-plan.md), [batch](../../../../docs/phases/phase-5-task-f-jobs-access-batch.md)): `Support\Authority\JobDutyStatus` (SPECIFIED / STAGED / ACTIVE), `JobDuty` (exact name, operation, minimum projection, delivery gate; never automatically grantable), `JobDutyCatalogue` (the **23** proposed names exactly — `job.cancel_unused` keeps its spelling, no aliases or wildcards — the five SP5a labour cost duties **STAGED**, the rest **SPECIFIED**, none ACTIVE; rollout remains separately gated) and `JobDutyManifest` (lookup, `isActive`, `withStatus`, and `registerWith`, which registers only ACTIVE duties and strictly excludes them from every automatic grant, full-access mandates included, via `PermissionRegistry::excludeStrictly`; a no-op today because no duty is ACTIVE — Phase 5 Batch 1). `Support\JobAccess` (`may` / `mayAll` / `require`) is the module-local predicate: the duty must be ACTIVE in the manifest, the actor is re-read as a currently active member of the active company, and they must hold THAT duty with RecordScope resolving THAT duty to ALL, each duty independently (an empty list denies; limited modes refuse; there is no "any writer may read" helper). `JobsServiceProvider` binds the manifest and the (currently empty) registry hook. Nothing is registered with the permission registry, no permission row, grant or constant is introduced by the access foundation, and every shipped duty refuses everyone, hand-made rows and mandates included.

## Boundaries

- `service_jobs` holds no origin, baseline or event pointer; there is no circular FK. The latest baseline or event is derived by version or generation.
- No quantity, measure, money, acceptance, allocation, stage or upstream source id exists here; those arrive as real composite FKs with the Sales integration,
  when the origin identity also gains its stage.
- Only the stated constraints are claimed: company-scoped composite keys, state and generation checks, per-Job uniqueness and immutability. The Actions that
  write lifecycle evidence, the receiver, default activity, completion, closeout and costing belong to later slices.
- Fixture rows exist only in tests (`tests/Feature/Modules/Jobs`).

## Related

- [Read-only Job progress screens](../../../../docs/journeys/review-job-progress.md)

- [Jobs read-only API](../../../../docs/domain/job-read-api.md)
- [Job execution lifecycle](../../../../docs/domain/job-execution-lifecycle.md)
- [Job labour costs](../../../../docs/domain/job-labour-costs.md)
