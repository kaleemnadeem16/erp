<?php

namespace Tests\Feature\Modules\Jobs;

use App\Modules\Jobs\Actions\AssessJobCloseout;
use App\Modules\Jobs\Actions\CloseJob;
use App\Modules\Jobs\Actions\CompleteJob;
use App\Modules\Jobs\Models\ServiceJob;
use App\Modules\Jobs\Support\Lifecycle\JobCloseoutOutcome;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleIntent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Jobs\BuildsLabourCost;
use Tests\TestCase;

/**
 * Phase 5 SP5a — labour and closeout (owner decision 2): a recorded but unrecognised labour entry blocks closing as LABOUR_PENDING, with no amount or count; recognised cost
 * never blocks. Assessments and closeouts keep the cost generation they observed; after CLOSED every labour write refuses. Completion never looks at labour.
 */
class JobLabourCloseoutTest extends TestCase
{
    use BuildsLabourCost;
    use RefreshDatabase;

    private ServiceJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLabourFixture();
        $this->job = $this->startedJob();
    }

    private function complete(): void
    {
        app(CompleteJob::class)->execute($this->checker, $this->job->id, (int) $this->job->fresh()->generation, 'complete', JobLifecycleIntent::newCommandIdentity(), 'Delivered in full.');
        $this->settleConstraints();
    }

    private function assess(string $key): JobCloseoutOutcome
    {
        $out = app(AssessJobCloseout::class)->execute($this->checker, $this->job->id, (int) $this->job->fresh()->generation, $key);
        $this->settleConstraints();

        return $out;
    }

    private function close(int $assessment, string $key): void
    {
        app(CloseJob::class)->execute($this->checker, $this->job->id, (int) $this->job->fresh()->generation, $assessment, $key, JobLifecycleIntent::newCommandIdentity(), 'Closed.');
        $this->settleConstraints();
    }

    public function test_pending_labour_blocks_closing_until_recognised_and_the_cost_generation_is_kept(): void
    {
        $src = $this->record($this->job->id)->sourceId;
        $this->complete();
        $this->assertSame('COMPLETED', $this->job->fresh()->state, 'pending labour never blocks completion');
        $blocked = $this->assess('a1');
        $this->assertSame(['LABOUR_PENDING'], $blocked->blockers);
        $this->assertSame(1, (int) DB::table('job_closeout_assessments')->where('id', $blocked->assessmentId)->value('cost_sequence'));

        $this->recogniseLatest($this->job->id, $src);
        $ready = $this->assess('a2');
        $this->assertSame('READY', $ready->status);
        $this->assertSame(2, (int) DB::table('job_closeout_assessments')->where('id', $ready->assessmentId)->value('cost_sequence'));

        // Labour does not move the lifecycle generation, so a READY assessment can be overtaken: the close re-runs the rule under the Job lock.
        $this->record($this->job->id, '100', 'late');
        $this->assertSame('CLOSEOUT_BLOCKED', $this->refusal(fn () => $this->close($ready->assessmentId, 'k1')));
        $this->correct($this->job->id, (int) DB::table('job_labour_sources')->max('id'), null, 'void-late', recognise: true);
        $ready = $this->assess('a3');
        $this->close($ready->assessmentId, 'k2');
        $this->assertSame('CLOSED', $this->job->fresh()->state);
        $this->assertSame(4, (int) DB::table('job_closeouts')->where('job_id', $this->job->id)->value('cost_sequence'));

        // After CLOSED every labour write refuses (closed-Job corrections are a later, governed path).
        $this->assertSame('LABOUR_JOB_STATE', $this->refusal(fn () => $this->record($this->job->id, key: 'after')));
        $this->assertSame('LABOUR_JOB_STATE', $this->refusal(fn () => $this->correct($this->job->id, $src, '1', 'after-c')));
    }

    public function test_a_job_without_labour_closes_with_cost_generation_zero(): void
    {
        $this->complete();
        $ready = $this->assess('a1');
        $this->assertSame('READY', $ready->status);
        $this->close($ready->assessmentId, 'k1');
        $this->assertSame(0, (int) DB::table('job_closeouts')->value('cost_sequence'));
    }

    public function test_the_database_refuses_a_closeout_while_labour_is_pending(): void
    {
        $this->complete();
        $ready = $this->assess('a1');
        app(CloseJob::class)->execute($this->checker, $this->job->id, (int) $this->job->fresh()->generation, $ready->assessmentId, 'k1', JobLifecycleIntent::newCommandIdentity(), 'Closed.');
        // A writer that bypassed every labour guard leaves a pending entry in the same transaction: the deferred closeout check still refuses at COMMIT.
        DB::statement('SET session_replication_role = replica');
        try {
            $activity = (int) DB::table('job_activities')->where('job_id', $this->job->id)->value('id');
            $event = (int) DB::table('job_cost_events')->insertGetId(['company_id' => 1, 'job_id' => $this->job->id, 'cost_sequence' => 1, 'operation' => 'RECORD', 'source_id' => 0,
                'actor_id' => $this->checker->id, 'command_identity' => (string) Str::uuid(), 'semantic_intent_hash' => str_repeat('a', 64)]);
            $source = (int) DB::table('job_labour_sources')->insertGetId(['company_id' => 1, 'job_id' => $this->job->id, 'activity_id' => $activity, 'source_no' => 1,
                'method' => 'DIRECT_AMOUNT', 'category' => 'LABOUR_INTERNAL', 'cost_event_id' => $event, 'created_by' => $this->checker->id]);
            DB::table('job_labour_revisions')->insert(['company_id' => 1, 'job_id' => $this->job->id, 'source_id' => $source, 'revision_no' => 1, 'kind' => 'RECORD',
                'amount' => '1', 'currency_id' => DB::table('companies')->where('id', 1)->value('base_currency_id'), 'fx_rate' => 1, 'base_amount' => '1',
                'occurred_from' => '2026-12-01', 'occurred_to' => '2026-12-01', 'occurrence_precision' => 'DAY', 'basis' => 'x', 'fingerprint' => str_repeat('c', 64),
                'cost_event_id' => $event, 'declared_by' => $this->checker->id]);
        } finally {
            DB::statement('SET session_replication_role = DEFAULT');
        }
        try {
            $this->settleConstraints();
            $this->fail('The database must refuse the closeout.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('not recognised and cannot be closed', $e->getMessage());
        }
    }
}
