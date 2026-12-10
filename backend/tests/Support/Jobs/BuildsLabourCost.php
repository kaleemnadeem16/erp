<?php

namespace Tests\Support\Jobs;

use App\Exceptions\DomainInvariantException;
use App\Models\User;
use App\Modules\Jobs\Actions\CorrectJobLabourCost;
use App\Modules\Jobs\Actions\RecogniseJobLabourCost;
use App\Modules\Jobs\Actions\RecordJobLabourCost;
use App\Modules\Jobs\Models\JobLabourRevision;
use App\Modules\Jobs\Support\Labour\JobLabourOutcome;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleIntent;

/**
 * Labour cost helpers on top of {@see BuildsStartedSalesJob}: the labour duties are activated through the fixture manifest only (they are STAGED in production) and
 * granted to the checker. The company base currency is PKR.
 */
trait BuildsLabourCost
{
    use BuildsStartedSalesJob;

    private const LABOUR_DUTIES = ['job.labour.record', 'job.labour.amount.declare', 'job.labour.recognise', 'job.labour.correct'];

    protected function bootLabourFixture(): void
    {
        $this->jobDuties = [...$this->jobDuties, ...self::LABOUR_DUTIES];
        $this->bootStartedJobFixture();
    }

    protected function record(int $jobId, string $amount = '12000.0000', string $key = 'r1', ?string $identity = null, bool $recognise = false, ?User $actor = null, string $currency = 'PKR', string $from = '2026-12-01', string $to = '2026-12-05'): JobLabourOutcome
    {
        $out = app(RecordJobLabourCost::class)->execute($actor ?? $this->checker, $jobId, $amount, $currency, $from, $to, 'Crew of three, site week 1', $key,
            $identity ?? JobLifecycleIntent::newCommandIdentity(), 'TS-0042', $recognise);
        $this->settleConstraints();

        return $out;
    }

    protected function recogniseLatest(int $jobId, int $sourceId, string $key = 'g1', ?string $identity = null, ?User $actor = null): JobLabourOutcome
    {
        $latest = $this->latestRevision($sourceId);
        $out = app(RecogniseJobLabourCost::class)->execute($actor ?? $this->checker, $jobId, $sourceId, $latest->revision_no, $latest->fingerprint, $key, $identity ?? JobLifecycleIntent::newCommandIdentity());
        $this->settleConstraints();

        return $out;
    }

    protected function correct(int $jobId, int $sourceId, ?string $amount, string $key = 'c1', bool $recognise = false, ?string $identity = null, ?User $actor = null): JobLabourOutcome
    {
        $latest = $this->latestRevision($sourceId);
        $money = $amount === null ? null : ['amount' => $amount, 'currency' => 'PKR', 'occurred_from' => '2026-12-01', 'occurred_to' => '2026-12-05', 'basis' => 'Corrected timesheet total', 'source_reference' => null];
        $out = app(CorrectJobLabourCost::class)->execute($actor ?? $this->checker, $jobId, $sourceId, $amount === null ? 'VOID' : 'CORRECT', 'Timesheet was wrong', $money,
            $latest->revision_no, $latest->fingerprint, $key, $identity ?? JobLifecycleIntent::newCommandIdentity(), $recognise);
        $this->settleConstraints();

        return $out;
    }

    protected function latestRevision(int $sourceId): JobLabourRevision
    {
        return JobLabourRevision::query()->where('source_id', $sourceId)->orderByDesc('revision_no')->firstOrFail();
    }

    protected function refusal(callable $work): string
    {
        try {
            $work();
            $this->fail('A refusal was expected.');
        } catch (DomainInvariantException $e) {
            return (string) $e->reasonCode;
        }
    }
}
