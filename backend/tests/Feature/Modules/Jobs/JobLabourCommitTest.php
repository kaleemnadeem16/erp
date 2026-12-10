<?php

namespace Tests\Feature\Modules\Jobs;

use App\Modules\Jobs\Models\ServiceJob;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Jobs\BuildsLabourCost;
use Tests\TestCase;

/**
 * Phase 5 SP5a — the database refuses labour evidence the Actions would never write, at insert or at COMMIT: a cost event without its children, a recognised cost
 * without its allocation, an allocation that differs from its revision, a wrong adjustment, recognising an old revision, a foreign currency, and cross-company rows.
 */
class JobLabourCommitTest extends TestCase
{
    use BuildsLabourCost;
    use RefreshDatabase;

    private ServiceJob $job;

    private int $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLabourFixture();
        $this->job = $this->startedJob();
        $this->base = (int) DB::table('companies')->where('id', 1)->value('base_currency_id');
    }

    /** Runs raw SQL in a savepoint and settles the deferred checks; returns the database's refusal message. */
    private function refused(callable $work): string
    {
        DB::statement('SAVEPOINT forged');
        try {
            $work();
            $this->settleConstraints();
            $this->fail('The database must refuse this.');
        } catch (QueryException $e) {
            DB::statement('ROLLBACK TO SAVEPOINT forged');
            DB::statement('SET CONSTRAINTS ALL DEFERRED');

            return $e->getMessage();
        }
    }

    private function event(string $operation, int $sourceId, int $sequence): int
    {
        return (int) DB::table('job_cost_events')->insertGetId(['company_id' => 1, 'job_id' => $this->job->id, 'cost_sequence' => $sequence, 'operation' => $operation,
            'source_id' => $sourceId, 'actor_id' => $this->checker->id, 'command_identity' => (string) Str::uuid(), 'semantic_intent_hash' => str_repeat('a', 64)]);
    }

    public function test_a_cost_event_without_exactly_its_children_never_commits(): void
    {
        $out = $this->record($this->job->id);
        $this->assertStringContainsString('exactly the labour evidence', $this->refused(fn () => $this->event('RECOGNISE', $out->sourceId, 2)));
        $this->assertStringContainsString('cost sequence must follow', $this->refused(fn () => $this->event('RECOGNISE', $out->sourceId, 7)));
    }

    public function test_a_recognition_needs_the_latest_exact_revision_and_its_equal_allocation(): void
    {
        $out = $this->record($this->job->id);
        $rev = $this->latestRevision($out->sourceId);
        $recognise = function (string $fingerprint) use ($out, $rev): int {
            $event = $this->event('RECOGNISE', $out->sourceId, (int) DB::table('job_cost_events')->max('cost_sequence') + 1);

            return (int) DB::table('job_labour_recognitions')->insertGetId(['company_id' => 1, 'job_id' => $this->job->id, 'source_id' => $out->sourceId, 'revision_id' => $rev->id,
                'revision_fingerprint' => $fingerprint, 'approval_mode' => 'NONE', 'cost_event_id' => $event, 'actor_id' => $this->checker->id]);
        };
        $this->assertStringContainsString('exact revision', $this->refused(fn () => $recognise(str_repeat('b', 64))));
        $this->assertStringContainsString('exactly its allocation', $this->refused(fn () => $recognise($rev->fingerprint)));
        $this->assertStringContainsString('must equal its recognised revision', $this->refused(function () use ($recognise, $rev, $out): void {
            $r = $recognise($rev->fingerprint);
            DB::table('job_labour_allocations')->insert(['company_id' => 1, 'job_id' => $this->job->id, 'source_id' => $out->sourceId, 'recognition_id' => $r,
                'activity_id' => DB::table('job_labour_sources')->where('id', $out->sourceId)->value('activity_id'), 'category' => 'LABOUR_INTERNAL',
                'amount' => '1.0000', 'currency_id' => $this->base, 'fx_rate' => 1, 'base_amount' => '1.0000']);
        }));

        // An older revision cannot be recognised once a newer one exists.
        $this->correct($this->job->id, $out->sourceId, '5000');
        $this->assertStringContainsString('Only the latest', $this->refused(fn () => $recognise($rev->fingerprint)));
    }

    public function test_a_replacement_needs_the_exact_signed_adjustment(): void
    {
        $out = $this->record($this->job->id, recognise: true);
        $this->correct($this->job->id, $out->sourceId, '10000');
        $rev = $this->latestRevision($out->sourceId);
        $old = (int) DB::table('job_labour_allocations')->value('id');
        $this->assertStringContainsString('exact signed difference', $this->refused(function () use ($out, $rev, $old): void {
            $event = $this->event('RECOGNISE', $out->sourceId, 3);
            $r = (int) DB::table('job_labour_recognitions')->insertGetId(['company_id' => 1, 'job_id' => $this->job->id, 'source_id' => $out->sourceId, 'revision_id' => $rev->id,
                'revision_fingerprint' => $rev->fingerprint, 'approval_mode' => 'NONE', 'cost_event_id' => $event, 'actor_id' => $this->checker->id]);
            $a = (int) DB::table('job_labour_allocations')->insertGetId(['company_id' => 1, 'job_id' => $this->job->id, 'source_id' => $out->sourceId, 'recognition_id' => $r,
                'activity_id' => DB::table('job_labour_sources')->where('id', $out->sourceId)->value('activity_id'), 'category' => 'LABOUR_INTERNAL',
                'amount' => '10000', 'currency_id' => $this->base, 'fx_rate' => 1, 'base_amount' => '10000', 'supersedes_id' => $old]);
            DB::table('job_labour_adjustments')->insert(['company_id' => 1, 'job_id' => $this->job->id, 'source_id' => $out->sourceId, 'recognition_id' => $r,
                'from_allocation_id' => $old, 'to_allocation_id' => $a, 'delta_base_amount' => '2000']);
        }));
    }

    public function test_only_base_currency_money_and_no_cross_company_reference(): void
    {
        $out = $this->record($this->job->id);
        $other = (int) DB::table('currencies')->insertGetId(['code' => 'ZZQ', 'name' => 'Other', 'symbol' => 'Z', 'decimal_places' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('base currency', $this->refused(function () use ($out, $other): void {
            $event = $this->event('CORRECT', $out->sourceId, 2);
            DB::table('job_labour_revisions')->insert(['company_id' => 1, 'job_id' => $this->job->id, 'source_id' => $out->sourceId, 'revision_no' => 2,
                'predecessor_id' => $this->latestRevision($out->sourceId)->id, 'kind' => 'CORRECT', 'amount' => '1', 'currency_id' => $other, 'fx_rate' => 1, 'base_amount' => '1',
                'occurred_from' => '2026-12-01', 'occurred_to' => '2026-12-01', 'occurrence_precision' => 'DAY', 'basis' => 'x', 'reason' => 'y',
                'fingerprint' => str_repeat('c', 64), 'cost_event_id' => $event, 'declared_by' => $this->checker->id]);
        }));

        $company = (int) DB::table('companies')->insertGetId(['name' => 'Other Co', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('names no Job of its company', $this->refused(fn () => DB::table('job_cost_events')->insert(['company_id' => $company,
            'job_id' => $this->job->id, 'cost_sequence' => 1, 'operation' => 'RECOGNISE', 'source_id' => $out->sourceId, 'actor_id' => $this->checker->id,
            'command_identity' => (string) Str::uuid(), 'semantic_intent_hash' => str_repeat('a', 64)])));
    }
}
