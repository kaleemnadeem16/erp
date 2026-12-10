<?php

namespace Tests\Feature\Modules\Jobs;

use App\Models\User;
use App\Modules\Administration\Models\AccessScopeLimit;
use App\Modules\Jobs\Support\Authority\JobDutyManifest;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Jobs\BuildsLabourCost;
use Tests\TestCase;

/** Who may reach the labour cost endpoints: exact duties, ALL scope, nothing while STAGED, and no disclosure of other companies' or other Jobs' records. */
class JobLabourApiSecurityTest extends TestCase
{
    use BuildsLabourCost;
    use RefreshDatabase;

    private int $jobId;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->jobDuties = [...$this->jobDuties, 'job.cost.view'];
        $this->bootLabourFixture();
        $this->jobId = $this->startedJob()->id;
        $this->operator = User::factory()->create();
        $this->grantJobDuties($this->operator, ...self::LABOUR_DUTIES, ...['job.cost.view']);
        $this->actingAs($this->operator);
    }

    private function body(array $extra = []): array
    {
        return $extra + ['amount' => '10.0000', 'currency' => 'PKR', 'occurred_from' => '2026-12-01', 'occurred_to' => '2026-12-01', 'basis' => 'Day',
            'request_key' => 'http-'.bin2hex(random_bytes(8)), 'command_identity' => JobLifecycleIntent::newCommandIdentity()];
    }

    private function expectedBody(array $extra = []): array
    {
        return $extra + ['expected_revision_no' => 1, 'revision_fingerprint' => str_repeat('a', 64),
            'request_key' => 'http-'.bin2hex(random_bytes(8)), 'command_identity' => JobLifecycleIntent::newCommandIdentity()];
    }

    private function statuses(int $jobId): array
    {
        $base = "/api/v1/jobs/{$jobId}/labour-costs";

        return [
            $this->getJson($base)->getStatusCode(),
            $this->postJson($base, $this->body())->getStatusCode(),
            $this->postJson($base.'/1/recognise', $this->expectedBody())->getStatusCode(),
            $this->postJson($base.'/1/corrections', $this->expectedBody(['kind' => 'VOID', 'reason' => 'x']))->getStatusCode(),
        ];
    }

    public function test_the_shipped_manifest_refuses_every_endpoint_even_to_a_holder_of_the_permissions(): void
    {
        $this->app->instance(JobDutyManifest::class, JobDutyManifest::shipped());
        $this->assertSame([403, 403, 403, 403], $this->statuses($this->jobId));
        $this->assertSame(0, DB::table('job_cost_events')->count());
    }

    public function test_guests_other_people_and_limited_scopes_are_refused(): void
    {
        $this->app['auth']->forgetGuards();
        $this->assertSame([401, 401, 401, 401], $this->statuses($this->jobId));
        $this->actingAs(User::factory()->create());
        $this->assertSame([403, 403, 403, 403], $this->statuses($this->jobId));
        $this->actingAs($this->operator);
        AccessScopeLimit::create(['user_id' => $this->operator->id, 'permission' => 'job.cost.view', 'scope' => 'OWN']);
        $this->getJson("/api/v1/jobs/{$this->jobId}/labour-costs")->assertForbidden();
    }

    public function test_each_command_needs_every_one_of_its_duties_and_writers_cannot_read_cost(): void
    {
        $base = "/api/v1/jobs/{$this->jobId}/labour-costs";
        foreach (['job.labour.record' => false, 'job.labour.amount.declare' => false, 'job.labour.recognise' => true] as $duty => $recognise) {
            $this->operator->revokePermissionTo($duty);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->postJson($base, $this->body(['recognise' => $recognise]))->assertForbidden();
            $this->grantJobDuties($this->operator, $duty);
        }
        $this->operator->revokePermissionTo(['job.cost.view', 'job.labour.recognise']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->getJson($base)->assertForbidden();
        $response = $this->postJson($base, $this->body(['amount' => '4321.0000']))->assertOk();
        $this->assertStringNotContainsString('4321', (string) $response->getContent());
    }

    public function test_missing_and_foreign_jobs_and_another_jobs_entry_are_not_disclosed(): void
    {
        $foreignCompany = DB::table('companies')->insertGetId(['name' => 'Elsewhere', 'created_at' => now(), 'updated_at' => now()]);
        $foreign = DB::table('service_jobs')->insertGetId(['company_id' => $foreignCompany, 'code' => 'SECRET', 'state' => 'ACTIVE', 'generation' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([404, 404, 404, 404], $this->statuses($foreign));
        $this->assertSame(
            $this->getJson("/api/v1/jobs/{$foreign}/labour-costs")->json(),
            $this->getJson('/api/v1/jobs/99999999/labour-costs')->json(),
        );
        $this->postJson("/api/v1/jobs/{$this->jobId}/labour-costs/99999999/recognise", $this->expectedBody())->assertNotFound()
            ->assertExactJson(['message' => 'The labour cost entry was not found.']);
    }
}
