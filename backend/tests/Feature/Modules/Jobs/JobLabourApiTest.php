<?php

namespace Tests\Feature\Modules\Jobs;

use App\Modules\Jobs\Support\Lifecycle\JobLifecycleIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\Jobs\BuildsLabourCost;
use Tests\TestCase;

/** The labour cost endpoints: record, recognise, correct, void and the read, over HTTP with the duties activated by the fixture manifest. */
class JobLabourApiTest extends TestCase
{
    use BuildsLabourCost;
    use RefreshDatabase;

    private int $jobId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->jobDuties = [...$this->jobDuties, 'job.cost.view'];
        $this->bootLabourFixture();
        $this->jobId = $this->startedJob()->id;
        $this->actingAs($this->checker);
    }

    private function url(string $suffix = ''): string
    {
        return "/api/v1/jobs/{$this->jobId}/labour-costs{$suffix}";
    }

    private function keys(): array
    {
        return ['request_key' => 'http-'.bin2hex(random_bytes(8)), 'command_identity' => JobLifecycleIntent::newCommandIdentity()];
    }

    private function money(string $amount = '12000.0000'): array
    {
        return ['amount' => $amount, 'currency' => 'PKR', 'occurred_from' => '2026-12-01', 'occurred_to' => '2026-12-05', 'basis' => 'Crew week 1'];
    }

    private function write(string $suffix, array $body): TestResponse
    {
        $response = $this->postJson($this->url($suffix), $body + $this->keys());
        $this->settleConstraints();

        return $response;
    }

    private function costs(): array
    {
        return $this->getJson($this->url())->assertOk()->json('data');
    }

    private function expected(array $entry): array
    {
        $latest = end($entry['revisions']);

        return ['expected_revision_no' => $latest['revision_no'], 'revision_fingerprint' => $latest['fingerprint']];
    }

    public function test_an_empty_job_reports_nothing_recorded_rather_than_zero(): void
    {
        $this->assertSame(['job_id' => $this->jobId, 'currency' => 'PKR', 'cost_sequence' => 0, 'coverage' => 'UNASSESSED', 'known_actual' => null,
            'pending_subtotal' => null, 'pending_count' => 0, 'entries' => []], $this->costs());
    }

    public function test_record_recognise_correct_and_void_keep_pending_apart_from_recognised_cost(): void
    {
        $out = $this->write('', $this->money())->assertOk()->json('data');
        $this->assertSame(['job_id', 'cost_event_id', 'cost_sequence', 'operation', 'source_id', 'revision_id', 'revision_no', 'recognition_id', 'replayed'], array_keys($out));
        $source = $out['source_id'];

        $data = $this->costs();
        $this->assertSame([null, '12000.0000', 1, 'PENDING'], [$data['known_actual'], $data['pending_subtotal'], $data['pending_count'], $data['entries'][0]['status']]);

        $this->write("/{$source}/recognise", $this->expected($data['entries'][0]))->assertOk();
        $data = $this->costs();
        $this->assertSame(['12000.0000', null, 'RECOGNISED', '12000.0000'], [$data['known_actual'], $data['pending_subtotal'], $data['entries'][0]['status'], $data['entries'][0]['effective_amount']]);

        $this->write("/{$source}/corrections", ['kind' => 'CORRECT', 'reason' => 'Timesheet was wrong'] + $this->money('10000') + $this->expected($data['entries'][0]))->assertOk();
        $data = $this->costs();
        $this->assertSame(['12000.0000', '10000.0000', 'CORRECTION_PENDING'], [$data['known_actual'], $data['pending_subtotal'], $data['entries'][0]['status']]);

        $this->write("/{$source}/recognise", $this->expected($data['entries'][0]))->assertOk();
        $data = $this->costs();
        $this->assertSame(['10000.0000', '-2000.0000'], [$data['known_actual'], $data['entries'][0]['revisions'][1]['adjustment']]);

        $this->write("/{$source}/corrections", ['kind' => 'VOID', 'reason' => 'Entered on the wrong Job', 'recognise' => true] + $this->expected($data['entries'][0]))->assertOk();
        $data = $this->costs();
        $this->assertSame([null, null, 0, 'VOIDED', null], [$data['known_actual'], $data['pending_subtotal'], $data['pending_count'], $data['entries'][0]['status'], $data['entries'][0]['effective_amount']]);
        $this->assertSame('-10000.0000', $data['entries'][0]['revisions'][2]['adjustment']);
        $this->assertSame(5, $data['cost_sequence']);
    }

    public function test_a_retry_replays_and_a_changed_request_is_refused_with_stable_codes(): void
    {
        $body = $this->money() + ['recognise' => true] + $this->keys();
        $first = $this->postJson($this->url(), $body)->assertOk()->json('data');
        $this->settleConstraints();
        $again = $this->postJson($this->url(), $body)->assertOk()->json('data');
        $this->assertSame([$first['source_id'], true], [$again['source_id'], $again['replayed']]);
        $this->postJson($this->url(), ['amount' => '1.0000'] + $body)->assertUnprocessable()->assertJsonPath('reason_code', 'REQUEST_KEY_REUSED');
        $this->assertSame('12000.0000', $this->costs()['known_actual']);

        $entry = $this->costs()['entries'][0];
        $this->write("/{$first['source_id']}/recognise", $this->expected($entry))->assertUnprocessable()->assertJsonPath('reason_code', 'LABOUR_ALREADY_RECOGNISED');
        $this->write("/{$first['source_id']}/recognise", ['expected_revision_no' => 9, 'revision_fingerprint' => str_repeat('a', 64)])->assertUnprocessable()->assertJsonPath('reason_code', 'LABOUR_REVISION_STALE');
        $this->write('', ['currency' => 'USD'] + $this->money())->assertUnprocessable()->assertJsonPath('reason_code', 'LABOUR_CURRENCY_UNSUPPORTED');
    }

    public function test_validation_refuses_numbers_unknown_fields_and_money_on_a_void(): void
    {
        $this->write('', ['amount' => 12000] + $this->money())->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->write('', ['amount' => '1.00001'] + $this->money())->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->write('', $this->money() + ['worker' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('worker');
        $this->write('/1/corrections', ['kind' => 'VOID', 'reason' => 'x', 'amount' => '1', 'expected_revision_no' => 1, 'revision_fingerprint' => str_repeat('a', 64)])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->write('/1/corrections', ['kind' => 'CORRECT', 'reason' => 'x', 'expected_revision_no' => 1, 'revision_fingerprint' => str_repeat('a', 64)])
            ->assertUnprocessable()->assertJsonValidationErrors(['amount', 'basis', 'occurred_from']);
        $this->assertSame([], $this->costs()['entries']);
    }
}
