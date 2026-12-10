<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Support\Labour;

use App\Models\User;
use App\Modules\Jobs\Models\JobActivity;
use App\Modules\Jobs\Models\JobCostEvent;
use App\Modules\Jobs\Models\JobHold;
use App\Modules\Jobs\Models\JobHoldResolution;
use App\Modules\Jobs\Models\JobLabourAdjustment;
use App\Modules\Jobs\Models\JobLabourAllocation;
use App\Modules\Jobs\Models\JobLabourReceipt;
use App\Modules\Jobs\Models\JobLabourRecognition;
use App\Modules\Jobs\Models\JobLabourRevision;
use App\Modules\Jobs\Models\JobLabourSource;
use App\Modules\Jobs\Models\JobSalesOrigin;
use App\Modules\Jobs\Models\ServiceJob;
use App\Modules\Jobs\Support\JobAccess;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleOperation;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleRefusal;
use App\Support\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The one transactional orchestration every Job labour cost command shares (mirrors {@see JobLifecycleOperation}), so the three Actions differ only in their duties and intent.
 *
 * Order: exact duties (each by its own ALL scope) → the Job, company-scoped, one non-disclosing JOB_NOT_FOUND → transaction → duties again → replay by the actor's key, then
 * by the stable command identity → Job head lock (`service_jobs` FOR UPDATE) → duties again (a revocation that committed while this command waited applies) → replay again (a
 * competing identical command may have committed meanwhile) → state, hold, currency and expected-revision preconditions → labour source row lock → the cost event, its
 * children and the actor's receipt. Labour takes no Sales fence and touches no Sales row. It never advances the Job lifecycle generation: the cost event advances the Job's
 * own `cost_sequence`. The deferred database checks run at the real COMMIT. A lost unique race, deadlock or serialisation failure restarts the whole operation (at most 3
 * attempts) when this is the outermost transaction; inside a caller's transaction it refuses CONCURRENT_CHANGE instead.
 */
final class JobLabourOperation
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly CompanyContext $company) {}

    /** @param  list<string>  $duties  every one must pass independently */
    public function run(User $actor, array $duties, JobLabourIntent $intent, string $requestKey): JobLabourOutcome
    {
        if (! JobAccess::mayAll($actor, ...$duties)) {
            throw new AuthorizationException('You are not permitted to change labour cost on this Job.');
        }
        $requestKey = trim($requestKey);
        if ($requestKey === '' || mb_strlen($requestKey) > 120) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::REQUEST_KEY_REQUIRED, 'A request key of at most 120 characters is required so that retrying cannot repeat the change.', 'request_key');
        }
        $job = ServiceJob::query()->find($intent->jobId) ?? throw JobLifecycleRefusal::make(JobLifecycleRefusal::JOB_NOT_FOUND, 'The Job was not found.', 'job_id');

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn (): JobLabourOutcome => $this->attempt($actor, $duties, $job, $intent, $requestKey));
            } catch (UniqueConstraintViolationException|QueryException $e) {
                if (($timeout = JobLifecycleRefusal::forLockWaitTimeout($e)) !== null) {
                    throw $timeout;
                }
                if (! JobLifecycleOperation::retryable($e)) {
                    throw $e;
                }
                if (DB::transactionLevel() > 0 || $attempt >= self::ATTEMPTS) {
                    throw JobLifecycleRefusal::make(JobLifecycleRefusal::CONCURRENT_CHANGE, 'The Job changed at the same time; retry the request.', 'job_id');
                }
            }
        }
    }

    /** True when the Job has a labour source whose latest revision is not recognised: a known cost left open. Callers that decide on it hold the Job lock. */
    public static function hasPending(int $jobId): bool
    {
        return JobLabourSource::query()->where('job_id', $jobId)->get(['id'])->contains(function (JobLabourSource $source): bool {
            $latest = JobLabourRevision::query()->where('source_id', $source->id)->orderByDesc('revision_no')->first(['id']);

            return $latest !== null && ! JobLabourRecognition::query()->where('revision_id', $latest->id)->exists();
        });
    }

    /** The Job's current cost generation: 0 before any labour cost is written. */
    public static function costSequence(int $jobId): int
    {
        return (int) (JobCostEvent::query()->where('job_id', $jobId)->max('cost_sequence') ?? 0);
    }

    /**
     * The fingerprint of a revision's canonical content; a recognition or correction names it to prove which version it was based on.
     *
     * @param  array<string, mixed>|null  $money
     */
    public static function fingerprint(int $sourceId, int $revisionNo, string $kind, ?array $money, ?string $reason, ?int $currencyId): string
    {
        return hash('sha256', json_encode([
            'source_id' => $sourceId, 'revision_no' => $revisionNo, 'kind' => $kind, 'currency_id' => $currencyId, 'reason' => $reason,
            'amount' => $money['amount'] ?? null, 'occurred_from' => $money['occurred_from'] ?? null, 'occurred_to' => $money['occurred_to'] ?? null,
            'basis' => $money['basis'] ?? null, 'source_reference' => $money['source_reference'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param list<string> $duties */
    private function attempt(User $actor, array $duties, ServiceJob $job, JobLabourIntent $intent, string $requestKey): JobLabourOutcome
    {
        if (! JobAccess::mayAll($actor, ...$duties)) {
            throw new AuthorizationException('You are not permitted to change labour cost on this Job.');
        }
        $requestHash = $intent->requestHash($actor->id, $requestKey);
        $semanticHash = $intent->semanticHash();
        if (($replay = $this->replay($actor, $job, $intent, $requestKey, $requestHash, $semanticHash)) !== null) {
            return $replay;
        }

        $locked = ServiceJob::query()->whereKey($job->id)->lockForUpdate()->first() ?? throw JobLifecycleRefusal::make(JobLifecycleRefusal::JOB_NOT_FOUND, 'The Job was not found.', 'job_id');
        // The head lock may have made this command wait: a revocation or suspension that committed meanwhile applies before anything is returned or written.
        if (! JobAccess::mayAll($actor, ...$duties)) {
            throw new AuthorizationException('You are not permitted to change labour cost on this Job.');
        }
        if (($replay = $this->replay($actor, $job, $intent, $requestKey, $requestHash, $semanticHash)) !== null) {
            return $replay;
        }
        if (! JobSalesOrigin::query()->where('job_id', $locked->id)->exists()) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::JOB_NOT_FOUND, 'The Job was not found.', 'job_id');
        }
        if (! in_array($locked->state, ['ACTIVE', 'COMPLETED'], true)) {
            throw JobLifecycleRefusal::make(JobLabourRefusal::JOB_STATE, 'Labour cost can only be recorded on a started Job that is not closed.', 'job_id');
        }
        if ($intent->recognises() && $this->hasOpenHold($locked->id)) {
            throw JobLifecycleRefusal::make(JobLabourRefusal::JOB_ON_HOLD, 'Labour cost cannot be recognised while the Job is on hold.', 'job_id');
        }
        $currencyId = isset($intent->targets['currency']) ? $this->baseCurrency($intent->targets['currency']) : null;

        $source = null;
        $latest = null;
        if (isset($intent->targets['source_id'])) {
            $source = JobLabourSource::query()->where(['job_id' => $locked->id, 'id' => $intent->targets['source_id']])->lockForUpdate()->first()
                ?? throw JobLifecycleRefusal::make(JobLabourRefusal::SOURCE_NOT_FOUND, 'The labour cost entry was not found on this Job.', 'source_id');
            $latest = JobLabourRevision::query()->where('source_id', $source->id)->orderByDesc('revision_no')->firstOrFail();
            $latestRecognised = JobLabourRecognition::query()->where('revision_id', $latest->id)->exists();
            if ($intent->revisionKind() !== null && $latest->kind === 'VOID' && $latestRecognised) {
                throw JobLifecycleRefusal::make(JobLabourRefusal::SOURCE_VOIDED, 'This labour cost entry was voided; record a new one instead.', 'source_id');
            }
            if ($latest->revision_no !== $intent->targets['expected_revision_no'] || $latest->fingerprint !== $intent->targets['revision_fingerprint']) {
                throw JobLifecycleRefusal::make(JobLabourRefusal::REVISION_STALE, 'The labour cost entry changed since it was loaded; reload it and try again.', 'expected_revision_no');
            }
            if ($intent->revisionKind() === null && $latestRecognised) {
                throw JobLifecycleRefusal::make(JobLabourRefusal::ALREADY_RECOGNISED, 'This version of the labour cost entry is already recognised.', 'source_id');
            }
        }

        // RECORD creates the source the event names: its id is reserved first, so the event and the source can name each other in one commit.
        $sourceId = $source->id ?? (int) DB::selectOne("select nextval(pg_get_serial_sequence('job_labour_sources', 'id')) as id")->id;
        $event = JobCostEvent::query()->create([
            'job_id' => $locked->id, 'cost_sequence' => self::costSequence($locked->id) + 1, 'operation' => $intent->operation, 'source_id' => $sourceId,
            'actor_id' => $actor->id, 'command_identity' => $intent->commandIdentity, 'semantic_intent_hash' => $semanticHash,
        ])->refresh();
        if ($source === null) {
            $activity = JobActivity::query()->where(['job_id' => $locked->id, 'kind' => 'DEFAULT'])->firstOrFail();
            $source = JobLabourSource::query()->forceCreate([
                'id' => $sourceId, 'company_id' => $this->company->id(), 'job_id' => $locked->id, 'activity_id' => $activity->id,
                'source_no' => (int) (JobLabourSource::query()->where('job_id', $locked->id)->max('source_no') ?? 0) + 1,
                'method' => 'DIRECT_AMOUNT', 'category' => 'LABOUR_INTERNAL', 'cost_event_id' => $event->id, 'created_by' => $actor->id,
            ]);
        }

        $revision = $latest;
        if (($kind = $intent->revisionKind()) !== null) {
            $revision = $this->writeRevision($source, $latest, $kind, $intent, $currencyId, $event, $actor);
        }
        $recognition = $intent->recognises() ? $this->recognise($source, $revision, $event, $actor) : null;
        $this->receipt($actor, $requestKey, $intent, $requestHash, $event);

        return new JobLabourOutcome($locked->id, $event->id, $event->cost_sequence, $event->operation, $source->id, $revision->id, $revision->revision_no, $recognition?->id, false);
    }

    private function writeRevision(JobLabourSource $source, ?JobLabourRevision $latest, string $kind, JobLabourIntent $intent, ?int $currencyId, JobCostEvent $event, User $actor): JobLabourRevision
    {
        $t = $intent->targets;
        $money = $kind === 'VOID' ? null : $t;
        $reason = $kind === 'RECORD' ? null : $t['reason'];
        $revisionNo = ($latest->revision_no ?? 0) + 1;

        return JobLabourRevision::query()->create([
            'job_id' => $source->job_id, 'source_id' => $source->id, 'revision_no' => $revisionNo, 'predecessor_id' => $latest?->id, 'kind' => $kind,
            'amount' => $money['amount'] ?? null, 'currency_id' => $money === null ? null : $currencyId, 'fx_rate' => $money === null ? null : '1',
            'base_amount' => $money['amount'] ?? null, 'occurred_from' => $money['occurred_from'] ?? null, 'occurred_to' => $money['occurred_to'] ?? null,
            'occurrence_precision' => $money === null ? null : ($money['occurred_from'] === $money['occurred_to'] ? 'DAY' : 'PERIOD'),
            'basis' => $money['basis'] ?? null, 'source_reference' => $money['source_reference'] ?? null, 'reason' => $reason,
            'fingerprint' => self::fingerprint($source->id, $revisionNo, $kind, $money, $reason, $money === null ? null : $currencyId),
            'cost_event_id' => $event->id, 'declared_by' => $actor->id,
        ])->refresh();
    }

    /** Recognises the revision: its allocation (none for a void) supersedes the source's effective one, and the signed difference is kept as an adjustment. */
    private function recognise(JobLabourSource $source, JobLabourRevision $revision, JobCostEvent $event, User $actor): JobLabourRecognition
    {
        $previous = JobLabourRecognition::query()->where('source_id', $source->id)
            ->whereIn('revision_id', JobLabourRevision::query()->where('source_id', $source->id)->where('revision_no', '<', $revision->revision_no)->select('id'))
            ->orderByDesc('revision_id')->first();
        $effective = $previous === null ? null : JobLabourAllocation::query()->where('recognition_id', $previous->id)->first();

        $recognition = JobLabourRecognition::query()->create([
            'job_id' => $source->job_id, 'source_id' => $source->id, 'revision_id' => $revision->id, 'revision_fingerprint' => $revision->fingerprint,
            'approval_mode' => 'NONE', 'cost_event_id' => $event->id, 'actor_id' => $actor->id,
        ]);
        $allocation = null;
        if ($revision->kind !== 'VOID') {
            $allocation = JobLabourAllocation::query()->create([
                'job_id' => $source->job_id, 'source_id' => $source->id, 'recognition_id' => $recognition->id, 'activity_id' => $source->activity_id,
                'category' => $source->category, 'amount' => $revision->amount, 'currency_id' => $revision->currency_id, 'fx_rate' => $revision->fx_rate,
                'base_amount' => $revision->base_amount, 'supersedes_id' => $effective?->id,
            ]);
        }
        if ($effective !== null) {
            JobLabourAdjustment::query()->create([
                'job_id' => $source->job_id, 'source_id' => $source->id, 'recognition_id' => $recognition->id, 'from_allocation_id' => $effective->id,
                'to_allocation_id' => $allocation?->id, 'delta_base_amount' => bcsub($allocation === null ? '0' : (string) $allocation->base_amount, (string) $effective->base_amount, 4),
            ]);
        }

        return $recognition;
    }

    /** The company base currency's id when the code names it; refused otherwise. */
    private function baseCurrency(string $code): int
    {
        $base = DB::table('companies')->join('currencies', 'currencies.id', '=', 'companies.base_currency_id')
            ->where('companies.id', $this->company->id())->first(['currencies.id', 'currencies.code']);
        if ($base === null) {
            throw JobLifecycleRefusal::make(JobLabourRefusal::BASE_CURRENCY_MISSING, 'The company has no base currency yet, so labour cost cannot be recorded.', 'currency');
        }
        if (strtoupper((string) $base->code) !== $code) {
            throw JobLifecycleRefusal::make(JobLabourRefusal::CURRENCY_UNSUPPORTED, 'Labour cost is recorded in the company base currency only.', 'currency');
        }

        return (int) $base->id;
    }

    private function hasOpenHold(int $jobId): bool
    {
        return JobHold::query()->where('job_id', $jobId)->whereNotIn('id', JobHoldResolution::query()->where('job_id', $jobId)->select('hold_id'))->exists();
    }

    /**
     * The original outcome when this actor's key, or this stable command, was already applied; a different request under either is refused.
     *
     * @phpstan-impure
     */
    private function replay(User $actor, ServiceJob $job, JobLabourIntent $intent, string $requestKey, string $requestHash, string $semanticHash): ?JobLabourOutcome
    {
        $receipt = JobLabourReceipt::query()->where(['actor_id' => $actor->id, 'request_key' => $requestKey])->first();
        if ($receipt !== null) {
            if ($receipt->intent_hash !== $requestHash) {
                throw JobLifecycleRefusal::make(JobLifecycleRefusal::REQUEST_KEY_REUSED, 'That request key was already used for a different request.', 'request_key');
            }

            return $this->outcome(JobCostEvent::query()->findOrFail($receipt->cost_event_id), true);
        }
        $applied = JobCostEvent::query()->where(['job_id' => $job->id, 'command_identity' => $intent->commandIdentity])->first();
        if ($applied !== null) {
            if ($applied->semantic_intent_hash !== $semanticHash) {
                throw JobLifecycleRefusal::make(JobLifecycleRefusal::COMMAND_CONFLICT, 'That command was already applied with a different intent.', 'command_identity');
            }
            $this->receipt($actor, $requestKey, $intent, $requestHash, $applied);

            return $this->outcome($applied, true);
        }

        return null;
    }

    private function receipt(User $actor, string $requestKey, JobLabourIntent $intent, string $requestHash, JobCostEvent $event): void
    {
        JobLabourReceipt::query()->create([
            'job_id' => $event->job_id, 'actor_id' => $actor->id, 'request_key' => $requestKey, 'operation' => $intent->operation, 'intent_hash' => $requestHash,
            'cost_event_id' => $event->id, 'contract_version' => JobLabourIntent::CONTRACT_VERSION,
        ]);
    }

    private function outcome(JobCostEvent $event, bool $replayed): JobLabourOutcome
    {
        $recognition = JobLabourRecognition::query()->where('cost_event_id', $event->id)->first();
        $revision = JobLabourRevision::query()->where('cost_event_id', $event->id)->first()
            ?? JobLabourRevision::query()->findOrFail($recognition?->revision_id);

        return new JobLabourOutcome($event->job_id, $event->id, $event->cost_sequence, $event->operation, $event->source_id, $revision->id, $revision->revision_no, $recognition?->id, $replayed);
    }
}
