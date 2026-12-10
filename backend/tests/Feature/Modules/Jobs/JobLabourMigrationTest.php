<?php

namespace Tests\Feature\Modules\Jobs;

use App\Support\CompanyLocks\FinancialActivity;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\Jobs\BuildsLabourCost;
use Tests\TestCase;

/**
 * Phase 5 SP5a — installing and removing the labour cost store: an empty store rolls back and applies again, a populated one refuses before dropping anything, every
 * table is append-only, and recorded labour locks the company base currency.
 */
class JobLabourMigrationTest extends TestCase
{
    use BuildsLabourCost;
    use RefreshDatabase;

    private const TABLES = ['job_cost_events', 'job_labour_sources', 'job_labour_revisions', 'job_labour_recognitions', 'job_labour_allocations', 'job_labour_adjustments', 'job_labour_receipts'];

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_19_100000_create_job_labour_costs.php');
    }

    public function test_an_empty_store_rolls_back_and_applies_again(): void
    {
        $migration = $this->migration();
        $migration->down();
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertFalse(Schema::hasColumn('job_closeouts', 'cost_sequence'));
        $this->assertFalse(Schema::hasColumn('job_closeout_assessments', 'cost_sequence'));
        $this->assertSame(0, (int) DB::selectOne("select count(*) as n from pg_proc where proname like 'job_labour_%'")->n);
        $this->assertTrue(Schema::hasTable('job_events'), 'the lifecycle store is untouched');

        $migration->up();
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $guards = DB::select("select c.relname from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_proc p on p.oid = t.tgfoid
            where not t.tgisinternal and c.relname like 'job_%' and p.proname = 'job_evidence_append_only_guard' and c.relname in ('".implode("','", self::TABLES)."')");
        $this->assertCount(14, $guards, 'a row guard and a truncate guard on each table');
    }

    public function test_a_populated_store_refuses_backout_and_its_rows_are_append_only_and_lock_the_base_currency(): void
    {
        $this->bootLabourFixture();
        $job = $this->startedJob();
        $this->assertNotContains('job labour costs', app(FinancialActivity::class)->existing());
        $source = $this->record($job->id, recognise: true)->sourceId;
        $this->correct($job->id, $source, '10000', recognise: true);
        $this->assertContains('job labour costs', app(FinancialActivity::class)->existing(), 'recorded labour cost locks the base currency');

        foreach (self::TABLES as $table) {
            foreach (["update {$table} set recorded_at = now()", "delete from {$table}", "truncate {$table} cascade"] as $sql) {
                DB::statement('SAVEPOINT t');
                try {
                    DB::statement($sql);
                    $this->fail("{$sql} must be refused");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('append-only', $e->getMessage(), $sql);
                }
                DB::statement('ROLLBACK TO SAVEPOINT t');
            }
        }

        try {
            $this->migration()->down();
            $this->fail('A populated store must refuse rollback.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('has rows', $e->getMessage());
        }
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }
}
