<?php

namespace Tests\Feature\Modules\Jobs;

use App\Models\User;
use App\Modules\Jobs\Actions\PlaceJobHold;
use App\Modules\Jobs\Actions\RecogniseJobLabourCost;
use App\Modules\Jobs\Actions\RecordJobLabourCost;
use App\Modules\Jobs\Models\JobLabourAllocation;
use App\Modules\Jobs\Models\ServiceJob;
use App\Modules\Jobs\Support\Authority\JobDutyManifest;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleIntent;
use App\Support\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Jobs\BuildsLabourCost;
use Tests\TestCase;

/**
 * Phase 5 SP5a — recording, recognising and correcting internal labour cost on a Job through the Actions: pending until recognised, appended corrections with exact signed
 * adjustments, base currency only, started Jobs only, recognition refused on hold, each duty checked on its own, idempotent replay, and no reach into another company.
 */
class JobLabourActionsTest extends TestCase
{
    use BuildsLabourCost;
    use RefreshDatabase;

    private ServiceJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLabourFixture();
        if ($this->name() !== 'test_labour_is_refused_before_the_job_is_started') {
            $this->job = $this->startedJob();
        }
    }

    /** Sum of effective allocations: the latest recognised revision's allocation of each source (none for a void). */
    private function knownActual(): string
    {
        $total = '0.0000';
        foreach (DB::table('job_labour_sources')->where('job_id', $this->job->id)->pluck('id') as $source) {
            $last = DB::table('job_labour_recognitions as r')->join('job_labour_revisions as v', 'v.id', '=', 'r.revision_id')
                ->where('r.source_id', $source)->orderByDesc('v.revision_no')->value('r.id');
            $amount = $last === null ? null : JobLabourAllocation::query()->where('recognition_id', $last)->value('base_amount');
            $total = bcadd($total, (string) ($amount ?? '0'), 4);
        }

        return $total;
    }

    public function test_recorded_cost_is_pending_until_recognised_and_then_allocated_once(): void
    {
        $generation = (int) $this->job->fresh()->generation;
        $out = $this->record($this->job->id);
        $this->assertSame('RECORD', $out->operation);
        $this->assertSame(1, $out->costSequence);
        $this->assertNull($out->recognitionId);
        $this->assertSame('0.0000', $this->knownActual(), 'pending cost is never in the known actual');
        $this->assertSame($generation, (int) $this->job->fresh()->generation, 'labour never advances the lifecycle generation');
        $revision = $this->latestRevision($out->sourceId);
        $this->assertSame(['12000.0000', 'PERIOD', 'TS-0042'], [$revision->amount, $revision->occurrence_precision, $revision->source_reference]);

        $rec = $this->recogniseLatest($this->job->id, $out->sourceId);
        $this->assertSame(2, $rec->costSequence);
        $this->assertNotNull($rec->recognitionId);
        $this->assertSame('12000.0000', $this->knownActual());
        $this->assertSame(0, DB::table('job_labour_adjustments')->count());
        $this->assertSame('LABOUR_ALREADY_RECOGNISED', $this->refusal(fn () => $this->recogniseLatest($this->job->id, $out->sourceId, 'g2')));

        $both = $this->record($this->job->id, '500', 'r2', recognise: true);
        $this->assertSame('RECORD_RECOGNISE', $both->operation);
        $this->assertSame('12500.0000', $this->knownActual());
        $this->assertSame(2, (int) DB::table('job_labour_sources')->where('job_id', $this->job->id)->max('source_no'));
    }

    public function test_a_correction_appends_and_replaces_the_effective_value_only_when_recognised(): void
    {
        $src = $this->record($this->job->id, recognise: true)->sourceId;
        $this->correct($this->job->id, $src, '10000');
        $this->assertSame('12000.0000', $this->knownActual(), 'the old figure stands until the correction is recognised');
        $this->recogniseLatest($this->job->id, $src);
        $this->assertSame('10000.0000', $this->knownActual());
        $this->assertSame(['-2000.0000'], DB::table('job_labour_adjustments')->pluck('delta_base_amount')->all());
        $this->assertSame(2, DB::table('job_labour_revisions')->where('source_id', $src)->count(), 'the original revision is kept');

        // A recognised void removes the contribution: the adjustment is the whole effective value, and the source takes no further revision.
        $this->correct($this->job->id, $src, null, 'void', recognise: true);
        $this->assertSame('0.0000', $this->knownActual());
        $this->assertSame(['-2000.0000', '-10000.0000'], DB::table('job_labour_adjustments')->orderBy('id')->pluck('delta_base_amount')->all());
        $this->assertSame('LABOUR_SOURCE_VOIDED', $this->refusal(fn () => $this->correct($this->job->id, $src, '1', 'after-void')));
    }

    public function test_a_stale_revision_is_refused_and_nothing_is_written(): void
    {
        $src = $this->record($this->job->id)->sourceId;
        $stale = $this->latestRevision($src);
        $this->correct($this->job->id, $src, '9000');
        $before = DB::table('job_cost_events')->count();
        $this->assertSame('LABOUR_REVISION_STALE', $this->refusal(fn () => app(RecogniseJobLabourCost::class)->execute(
            $this->checker, $this->job->id, $src, $stale->revision_no, $stale->fingerprint, 'stale', JobLifecycleIntent::newCommandIdentity())));
        $this->assertSame($before, DB::table('job_cost_events')->count());
        $this->assertSame(0, DB::table('job_labour_recognitions')->count());
    }

    public function test_only_started_open_jobs_in_base_currency_take_labour_and_a_hold_stops_recognition_only(): void
    {
        $this->assertSame('LABOUR_CURRENCY_UNSUPPORTED', $this->refusal(fn () => $this->record($this->job->id, currency: 'USD')));
        $this->assertSame('INVALID_INPUT', $this->refusal(fn () => $this->record($this->job->id, '-5')));
        $this->assertSame('INVALID_INPUT', $this->refusal(fn () => $this->record($this->job->id, from: '2026-12-09', to: '2026-12-01')));

        app(PlaceJobHold::class)->execute($this->checker, $this->job->id, 'Waiting on access', (int) $this->job->fresh()->generation, 'hold', JobLifecycleIntent::newCommandIdentity());
        $this->settleConstraints();
        $src = $this->record($this->job->id, key: 'during-hold')->sourceId;
        $this->assertSame('LABOUR_JOB_ON_HOLD', $this->refusal(fn () => $this->recogniseLatest($this->job->id, $src)));
        $this->assertSame('LABOUR_JOB_ON_HOLD', $this->refusal(fn () => $this->record($this->job->id, key: 'r-hold', recognise: true)));
        $this->assertSame(0, DB::table('job_labour_recognitions')->count());
    }

    public function test_labour_is_refused_before_the_job_is_started(): void
    {
        // Released, not started: owner decision 1, no recording before START. Recorded once started, with the true earlier dates.
        $job = ServiceJob::query()->findOrFail($this->releaseTheService()['job_id']);
        $this->assertSame('RELEASED', $job->state);
        $this->assertSame('LABOUR_JOB_STATE', $this->refusal(fn () => $this->record($job->id)));
        $this->assertSame('JOB_NOT_FOUND', $this->refusal(fn () => $this->record(999999)), 'an absent Job is not disclosed');
        $this->assertSame(0, DB::table('job_cost_events')->count());
    }

    public function test_each_duty_is_judged_on_its_own_and_staged_duties_refuse_everyone(): void
    {
        $other = User::factory()->create();
        $this->grantJobDuties($other, 'job.labour.record');
        try {
            $this->record($this->job->id, actor: $other);
            $this->fail('recording also needs amount.declare');
        } catch (AuthorizationException) {
        }
        $this->grantJobDuties($other, 'job.labour.amount.declare');
        $src = $this->record($this->job->id, actor: $other, key: 'o1')->sourceId;
        foreach ([fn () => $this->record($this->job->id, actor: $other, key: 'o2', recognise: true), fn () => $this->recogniseLatest($this->job->id, $src, actor: $other),
            fn () => $this->correct($this->job->id, $src, '1', actor: $other)] as $denied) {
            try {
                $denied();
                $this->fail('recognising and correcting are separate duties');
            } catch (AuthorizationException) {
            }
        }

        // Production manifest: the labour duties are STAGED, so even a holder of every permission row is refused.
        $this->app->instance(JobDutyManifest::class, JobDutyManifest::shipped());
        $this->expectException(AuthorizationException::class);
        $this->record($this->job->id, key: 'shipped');
    }

    public function test_replays_and_conflicts_follow_the_key_and_the_command_identity(): void
    {
        $identity = JobLifecycleIntent::newCommandIdentity();
        $first = $this->record($this->job->id, key: 'k', identity: $identity);
        $again = $this->record($this->job->id, key: 'k', identity: $identity);
        $this->assertTrue($again->replayed);
        $this->assertSame([$first->costEventId, $first->sourceId], [$again->costEventId, $again->sourceId]);
        $this->assertSame('REQUEST_KEY_REUSED', $this->refusal(fn () => $this->record($this->job->id, '1', key: 'k', identity: $identity)));

        $other = User::factory()->create();
        $this->grantJobDuties($other, 'job.labour.record', 'job.labour.amount.declare');
        $theirs = $this->record($this->job->id, key: 'their-key', identity: $identity, actor: $other);
        $this->assertTrue($theirs->replayed);
        $this->assertSame($first->costEventId, $theirs->costEventId);
        $this->assertSame(2, DB::table('job_labour_receipts')->where('cost_event_id', $first->costEventId)->count(), 'each actor has its own receipt');
        $this->assertSame('COMMAND_CONFLICT', $this->refusal(fn () => $this->record($this->job->id, '99', key: 'k3', identity: $identity)));

        // Equality is not identity: a fresh key and identity with the same amount is a new, legitimate entry.
        $this->record($this->job->id, key: 'k4');
        $this->assertSame(2, DB::table('job_labour_sources')->count());
        $this->assertSame(2, DB::table('job_cost_events')->count());
    }

    public function test_another_company_cannot_reach_the_job(): void
    {
        $this->record($this->job->id, recognise: true);
        $company = (int) DB::table('companies')->insertGetId(['name' => 'Other Co', 'created_at' => now(), 'updated_at' => now()]);
        $this->app->instance(CompanyContext::class, new class($company) extends CompanyContext
        {
            public function __construct(private int $company) {}

            public function id(): int
            {
                return $this->company;
            }
        });
        app(PermissionRegistrar::class)->setPermissionsTeamId($company);
        $outsider = User::factory()->create(['company_id' => $company]);
        $this->grantJobDuties($outsider, ...self::LABOUR_DUTIES);
        $this->assertSame('JOB_NOT_FOUND', $this->refusal(fn () => app(RecordJobLabourCost::class)->execute(
            $outsider, $this->job->id, '1', 'PKR', '2026-12-01', '2026-12-01', 'x', 'outsider', JobLifecycleIntent::newCommandIdentity())));
        $this->assertSame(1, DB::table('job_cost_events')->count());
    }
}
