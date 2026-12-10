<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Modules\Jobs\Actions\AssessJobCloseout;
use App\Modules\Jobs\Actions\AssignJobResponsibility;
use App\Modules\Jobs\Actions\CloseJob;
use App\Modules\Jobs\Actions\CompleteJob;
use App\Modules\Jobs\Actions\RecogniseJobLabourCost;
use App\Modules\Jobs\Actions\RecordJobLabourCost;
use App\Modules\Jobs\Actions\StartJob;
use App\Modules\Jobs\Support\Authority\JobDuty;
use App\Modules\Jobs\Support\Authority\JobDutyManifest;
use App\Modules\Jobs\Support\Authority\JobDutyStatus;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleIntent;
use App\Modules\Sales\Actions\PrepareHandoverPlan;
use App\Modules\Sales\Actions\PreviewHandover;
use App\Modules\Sales\Actions\PreviewServiceRelease;
use App\Modules\Sales\Actions\ReleaseHandoverComponent;
use App\Modules\Sales\Support\PermissionVocabulary as P;
use App\Modules\Sales\Support\Quotation\Issue\QuotationControlsProvider;
use App\Modules\Sales\Support\Quotation\Issue\QuotationTaxProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\Feature\Modules\Sales\Concerns\BuildsHandoverFixture;
use Tests\Feature\Security\Concerns\TwoSessionRace;
use Tests\Support\Sales\FakeQuotationControlsProvider;
use Tests\Support\Sales\FakeQuotationTaxProvider;
use Tests\Support\Sales\ScopedReleaseFixtures;
use Tests\TestCase;

/**
 * Phase 5 SP5a — labour cost across two committed PostgreSQL sessions, through the real Sales release and Job lifecycle. The holder takes the Job head row; the labour or
 * close command waits on it (labour takes no Sales fence), then a competing command or an authority change commits. Each race fails without its guard: the Job head lock
 * (the command must be seen waiting on the Job row before it writes), the post-lock state, duty and replay checks, and the LABOUR_PENDING closeout rule read under the lock.
 */
class JobLabourRaceTest extends TestCase
{
    use BuildsHandoverFixture;
    use RefreshDatabase;
    use ScopedReleaseFixtures;
    use TwoSessionRace;

    private const JOB_DUTIES = ['job.receive', 'job.assign', 'job.start', 'job.complete', 'job.close',
        'job.labour.record', 'job.labour.amount.declare', 'job.labour.recognise', 'job.labour.correct'];

    private const TABLES = ['job_cost_events', 'job_labour_sources', 'job_labour_revisions', 'job_labour_recognitions', 'job_labour_allocations', 'job_labour_receipts', 'job_closeouts'];

    protected function handoverDuties(): array
    {
        return [P::QUOTATION_PREPARE, P::QUOTATION_VIEW, P::QUOTATION_ISSUE, P::QUOTATION_WITHDRAW, P::CUSTOMER_DECISION_ACCEPT, P::CUSTOMER_DECISION_VIEW, P::HANDOVER_PREPARE,
            P::HANDOVER_COMPLETION_BASIS_RECORD, P::HANDOVER_RELEASE];
    }

    /** A committed company with a started Job (optionally completed and assessed READY, optionally with one pending labour entry) and two actors who may do everything. */
    private function fixture(bool $complete = false, bool $pending = false): array
    {
        $pdo = $this->raceSession();
        $prefix = 'jl'.bin2hex(random_bytes(3));
        $r = $this->raceCompany($pdo, $prefix);
        $actor = $this->raceUser($pdo, $r['company'], $prefix, 'actor');
        $other = $this->raceUser($pdo, $r['company'], $prefix, 'other');
        foreach ([$actor, $other] as $who) {
            foreach ([...$this->handoverDuties(), ...self::JOB_DUTIES] as $duty) {
                $this->raceGrant($pdo, $r['company'], $who, $duty);
            }
        }
        $pdo->exec("update companies set timezone='Asia/Karachi' where id={$r['company']}");
        $this->raceBindCompany($r['company']);
        $this->activateHandover();
        $this->app->instance(JobDutyManifest::class, new JobDutyManifest(array_map(fn (string $n): JobDuty => new JobDuty($n, JobDutyStatus::Active, 'op', 'projection', 'gate'), self::JOB_DUTIES)));
        $this->app->instance(QuotationTaxProvider::class, new FakeQuotationTaxProvider);
        $this->app->instance(QuotationControlsProvider::class, new FakeQuotationControlsProvider);
        $this->registerSourceFamilies();
        $data = $this->raceCommitted(function () use ($actor, $complete, $pending): array {
            $user = User::findOrFail($actor);
            $party = (int) DB::table('parties')->where('company_id', (int) $user->company_id)->value('id');
            $data = $this->serviceAcceptance($user, $party);
            $token = app(PreviewHandover::class)($user, $data['acceptance'], $data['inputs'])['preview_token'];
            app(PrepareHandoverPlan::class)($user, 'prepare', $data['acceptance'], $data['inputs'], $token);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            $basis = $this->recordScopedBasis($user, 'basis', $data['acceptance'], $data['case']);
            $stage = (int) DB::table('handover_stages')->value('id');
            $preview = app(PreviewServiceRelease::class)($user, $stage);
            $job = (int) app(ReleaseHandoverComponent::class)($user, 'release', $stage, $basis['basis_id'], $preview['fingerprint'])['job_id'];
            $assigned = app(AssignJobResponsibility::class)->execute($user, $job, $user->id, 1, 'assign', JobLifecycleIntent::newCommandIdentity());
            $out = ['job' => $job, 'generation' => app(StartJob::class)->execute($user, $job, $assigned->generation, 'start', JobLifecycleIntent::newCommandIdentity(), 'Go')->generation];
            if ($complete) {
                $out['generation'] = app(CompleteJob::class)->execute($user, $job, $out['generation'], 'complete', JobLifecycleIntent::newCommandIdentity(), 'Delivered.')->generation;
                $out['assessment'] = app(AssessJobCloseout::class)->execute($user, $job, $out['generation'], 'assess')->assessmentId;
            }
            if ($pending) {
                $out['source'] = $this->recordOn($job, $user, 'setup')->sourceId;
                $latest = DB::table('job_labour_revisions')->where('source_id', $out['source'])->orderByDesc('revision_no')->first();
                $out['revision_no'] = (int) $latest->revision_no;
                $out['fingerprint'] = (string) $latest->fingerprint;
            }

            return $out;
        });

        return $data + compact('pdo', 'r', 'actor', 'other');
    }

    private function recordOn(int $job, User $user, string $key)
    {
        return app(RecordJobLabourCost::class)->execute($user, $job, '1500.0000', 'GCX', '2026-12-01', '2026-12-02', 'Crew day', $key, JobLifecycleIntent::newCommandIdentity());
    }

    private function jobGate(array $f): string
    {
        return "select id from service_jobs where id={$f['job']} for update";
    }

    /** The waiting command is blocked ON THE JOB ROW and has written no cost event yet: without the head lock it would not wait there at all. */
    private function assertWaitingOnTheJobLockBeforeAnyWrite(PDO $holder): void
    {
        $pid = (int) $holder->query("select pid from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock' and pid <> pg_backend_pid() limit 1")->fetchColumn();
        $locks = fn (string $relation, string $type, string $mode): int => (int) $holder->query("select count(*) from pg_locks l join pg_class c on c.oid = l.relation
            where l.pid = {$pid} and c.relname = '{$relation}' and l.locktype = '{$type}' and l.mode = '{$mode}'")->fetchColumn();
        $this->assertSame(1, $locks('service_jobs', 'tuple', 'AccessExclusiveLock'), 'it waits on the Job row itself');
        $this->assertSame(0, $locks('job_cost_events', 'relation', 'RowExclusiveLock'), 'it has not written a cost event before holding the Job lock');
    }

    private function onHolder(PDO $holder, callable $work): void
    {
        $original = config('database.default');
        config(['database.connections.race_holder' => config('database.connections.testing'), 'database.default' => 'race_holder']);
        DB::connection()->setPdo($holder);
        (new \ReflectionProperty(DB::connection(), 'transactions'))->setValue(DB::connection(), 1);
        try {
            $work();
        } finally {
            config(['database.default' => $original]);
            DB::purge('race_holder');
        }
    }

    private function rows(array $f, string $table, string $where = ''): int
    {
        $extra = $where === '' ? '' : " and {$where}";

        return (int) $f['pdo']->query("select count(*) from {$table} where company_id={$f['r']['company']}{$extra}")->fetchColumn();
    }

    /** @return array<string,int> */
    private function counts(array $f): array
    {
        return array_combine(self::TABLES, array_map(fn (string $t): int => $this->rows($f, $t), self::TABLES));
    }

    private function recognise(array $f, string $who, string $key, string $identity): \Closure
    {
        return fn () => app(RecogniseJobLabourCost::class)->execute(User::findOrFail($f[$who]), $f['job'], $f['source'], $f['revision_no'], $f['fingerprint'], $key, $identity);
    }

    public function test_a_record_waiting_on_the_job_lock_is_refused_after_a_close_commits(): void
    {
        $f = $this->fixture(complete: true);
        try {
            $waiting = fn () => $this->recordOn($f['job'], User::findOrFail($f['other']), 'waiting');
            $o = $this->raceAction($f['pdo'], $this->jobGate($f), $waiting, function (PDO $h) use ($f): void {
                $this->assertWaitingOnTheJobLockBeforeAnyWrite($h);
                $this->onHolder($h, fn () => app(CloseJob::class)->execute(User::findOrFail($f['actor']), $f['job'], $f['generation'], $f['assessment'], 'close', JobLifecycleIntent::newCommandIdentity(), 'Closed.'));
            });
            $this->assertFalse($o['success']);
            $this->assertStringContainsString('started Job that is not closed', (string) $o['message'], 'refused by the state read under the Job lock');
            $this->assertSame(0, $this->rows($f, 'job_cost_events'));
            $this->assertSame(1, $this->rows($f, 'job_closeouts'));
        } finally {
            $this->purgeRaceCompany($f['pdo'], $f['r']['company']);
        }
    }

    public function test_a_close_waiting_on_the_job_lock_is_blocked_by_labour_recorded_meanwhile(): void
    {
        // Without the LABOUR_PENDING rule read under the Job lock the close would succeed (or fail only at COMMIT with a raw database error).
        $f = $this->fixture(complete: true);
        try {
            $waiting = fn () => app(CloseJob::class)->execute(User::findOrFail($f['other']), $f['job'], $f['generation'], $f['assessment'], 'close', JobLifecycleIntent::newCommandIdentity(), 'Closed.');
            $o = $this->raceAction($f['pdo'], $this->jobGate($f), $waiting, fn (PDO $h) => $this->onHolder($h, fn () => $this->recordOn($f['job'], User::findOrFail($f['actor']), 'meanwhile')));
            $this->assertFalse($o['success']);
            $this->assertStringContainsString('can no longer be closed', (string) $o['message']);
            $this->assertSame(0, $this->rows($f, 'job_closeouts'));
            $this->assertSame(1, $this->rows($f, 'job_labour_sources'));
        } finally {
            $this->purgeRaceCompany($f['pdo'], $f['r']['company']);
        }
    }

    public function test_two_recognisers_of_the_same_revision_recognise_it_exactly_once(): void
    {
        // Same command: the waiting one replays (post-lock replay); a different command is refused as already recognised. Never two recognitions or allocations.
        foreach (['same' => true, 'different' => false] as $label => $same) {
            $f = $this->fixture(pending: true);
            try {
                $identity = JobLifecycleIntent::newCommandIdentity();
                $waiting = $this->recognise($f, 'other', 'waiting', $same ? $identity : JobLifecycleIntent::newCommandIdentity());
                $o = $this->raceAction($f['pdo'], $this->jobGate($f), $waiting, function (PDO $h) use ($f, $identity): void {
                    $this->assertWaitingOnTheJobLockBeforeAnyWrite($h);
                    $this->onHolder($h, $this->recognise($f, 'actor', 'first', $identity));
                });
                $this->assertSame($same, $o['success'], $label.': '.(string) $o['message']);
                $this->assertSame(1, $this->rows($f, 'job_labour_recognitions'), $label);
                $this->assertSame(1, $this->rows($f, 'job_labour_allocations'), $label);
                if ($same) {
                    $this->assertSame(1, $this->rows($f, 'job_labour_receipts', "actor_id={$f['other']} and request_key='waiting'"), 'the waiting actor got its own receipt');
                } else {
                    $this->assertStringContainsString('already recognised', (string) $o['message']);
                }
            } finally {
                $this->purgeRaceCompany($f['pdo'], $f['r']['company']);
            }
        }
    }

    public function test_revoking_the_duty_or_suspending_the_actor_while_a_recognition_waits_refuses_before_any_write(): void
    {
        foreach (['revoke', 'suspend'] as $change) {
            $f = $this->fixture(pending: true);
            try {
                $before = $this->counts($f);
                $o = $this->raceAction($f['pdo'], $this->jobGate($f), $this->recognise($f, 'other', 'late', JobLifecycleIntent::newCommandIdentity()), function (PDO $h) use ($f, $change): void {
                    $change === 'revoke' ? $this->raceRevoke($h, $f['other'], 'job.labour.recognise') : $h->exec("update users set status='SUSPENDED' where id={$f['other']}");
                });
                $this->assertFalse($o['success'], $change);
                $this->assertStringContainsString('not permitted', (string) $o['message'], $change);
                $this->assertSame($before, $this->counts($f), "{$change}: nothing was written");
            } finally {
                $this->purgeRaceCompany($f['pdo'], $f['r']['company']);
            }
        }
    }
}
