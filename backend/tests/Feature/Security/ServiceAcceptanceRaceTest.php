<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use App\Modules\Purchasing\Actions\CancelPurchaseOrder;
use App\Modules\Purchasing\Actions\RecordServicePerformance;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest as Duties;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use Tests\Feature\Security\Concerns\TwoSessionRace;
use Tests\TestCase;

/**
 * Supplier service acceptance (ADR 0149) on real separate PostgreSQL sessions. Every writer takes the company access fence, then the purchase-order header, then
 * the line. The holder stages each race by holding one of those locks while the forked Action waits on it, then commits a competing change:
 *  - capacity taken by another record while a record waits on the header → the waiting record re-reads under the lock and refuses;
 *  - service recorded while a cancel waits on the header → the cancel refuses;
 *  - the duty revoked while a record waits on the fence → refused on the actor re-read, nothing written.
 */
class ServiceAcceptanceRaceTest extends TestCase
{
    use RefreshDatabase;
    use TwoSessionRace;

    /** @return array{pdo: PDO, company: int, order: int, line: int, actor: int} */
    private function fixture(): array
    {
        $pdo = $this->raceSession();
        $pdo->exec("SET lock_timeout = '5s'");
        $prefix = 'sa'.bin2hex(random_bytes(3));
        $r = $this->raceCompany($pdo, $prefix);
        $actor = $this->raceUser($pdo, $r['company'], $prefix, 'clerk');
        foreach ([Duties::RECORD, 'purchasing.purchase-order.cancel'] as $permission) {
            $this->raceGrant($pdo, $r['company'], $actor, $permission);
        }
        $q = fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        $category = $q("select id from categories where company_id = {$r['company']} limit 1");
        $service = $q("insert into items (company_id, code, name, type, stock_uom_id, is_stocked, valuation_method, category_id, status, created_at, updated_at) values ({$r['company']}, '{$prefix}_svc', '{$prefix} Hire', 'PLANT', {$r['uom']}, false, 'AVCO', {$category}, 'ACTIVE', now(), now()) returning id");
        $order = $q("insert into purchase_orders (company_id, supplier_account_id, currency_id, fx_rate, fx_rate_date, fx_rate_type, fx_rate_source, order_date, created_at, updated_at) values ({$r['company']}, {$r['supplier']}, {$r['currency']}, 1, current_date, 'SPOT', 'manual', current_date, now(), now()) returning id");
        $line = $q("insert into purchase_order_lines (company_id, purchase_order_id, line_number, item_id, description, ordered_qty, purchase_uom_id, ordered_stock_qty, stock_uom_id, uom_factor, unit_price, line_amount, base_unit_price, base_line_amount, qa_required, created_at, updated_at) values ({$r['company']}, {$order}, 1, {$service}, 'Hire', 10, {$r['uom']}, 10, {$r['uom']}, 1, 10, 100, 10, 100, false, now(), now()) returning id");
        $pdo->exec("update purchase_orders set status = 'ISSUED', number = '{$prefix}-1', issued_at = now() where id = {$order}");
        $this->raceBindCompany($r['company']);
        $this->app->instance(Duties::class, new Duties([Duties::VIEW => 'ACTIVE', Duties::RECORD => 'ACTIVE', Duties::DECIDE => 'ACTIVE']));

        return ['pdo' => $pdo, 'company' => $r['company'], 'order' => $order, 'line' => $line, 'actor' => $actor];
    }

    private function recordAction(array $f, string $qty): \Closure
    {
        return function () use ($f, $qty): void {
            app(RecordServicePerformance::class)(User::query()->findOrFail($f['actor']), $f['order'], $f['line'],
                ['performed_qty' => $qty, 'performed_from' => '2026-12-01', 'request_key' => 'child-'.$qty]);
        };
    }

    private function insertRecord(array $f, string $qty): \Closure
    {
        return fn (PDO $holder) => $holder->exec("insert into service_performance_records (company_id, purchase_order_id, purchase_order_line_id, performed_qty, performed_from, recorded_by, request_key, payload_hash) values ({$f['company']}, {$f['order']}, {$f['line']}, {$qty}, current_date, {$f['actor']}, 'holder', '".str_repeat('c', 64)."')");
    }

    private function header(array $f): string
    {
        return "select id from purchase_orders where id = {$f['order']} for update";
    }

    private function records(array $f): int
    {
        return (int) $f['pdo']->query("select count(*) from service_performance_records where purchase_order_id = {$f['order']}")->fetchColumn();
    }

    public function test_capacity_taken_while_a_record_waits_is_seen_under_the_lock(): void
    {
        $f = $this->fixture();
        try {
            $outcome = $this->raceAction($f['pdo'], $this->header($f), $this->recordAction($f, '5'), $this->insertRecord($f, '8'));

            $this->assertFalse($outcome['success'], json_encode($outcome));
            $this->assertStringContainsString('more than the line still has open', (string) $outcome['message']);
            $this->assertSame(1, $this->records($f));
        } finally {
            $this->purgeRaceCompany($f['pdo'], $f['company']);
        }
    }

    public function test_control_a_record_that_still_fits_commits_after_the_wait(): void
    {
        $f = $this->fixture();
        try {
            $outcome = $this->raceAction($f['pdo'], $this->header($f), $this->recordAction($f, '2'), $this->insertRecord($f, '8'));

            $this->assertTrue($outcome['success'], json_encode($outcome));
            $this->assertSame(2, $this->records($f));
        } finally {
            $this->purgeRaceCompany($f['pdo'], $f['company']);
        }
    }

    public function test_service_recorded_while_a_cancel_waits_blocks_the_cancel(): void
    {
        $f = $this->fixture();
        try {
            $cancel = function () use ($f): void {
                app(CancelPurchaseOrder::class)(PurchaseOrder::query()->findOrFail($f['order']), 'No longer needed', User::query()->findOrFail($f['actor']));
            };
            $outcome = $this->raceAction($f['pdo'], $this->header($f), $cancel, $this->insertRecord($f, '3'));

            $this->assertFalse($outcome['success'], json_encode($outcome));
            $this->assertStringContainsString('cannot be cancelled', (string) $outcome['message']);
            $this->assertSame('ISSUED', $f['pdo']->query("select status from purchase_orders where id = {$f['order']}")->fetchColumn());
        } finally {
            $this->purgeRaceCompany($f['pdo'], $f['company']);
        }
    }

    public function test_a_duty_revoked_while_a_record_waits_on_the_fence_writes_nothing(): void
    {
        $f = $this->fixture();
        try {
            $fence = "select company_id from company_access_generations where company_id = {$f['company']} for update";
            $f['pdo']->exec("insert into company_access_generations (company_id) values ({$f['company']}) on conflict do nothing");
            $outcome = $this->raceAction($f['pdo'], $fence, $this->recordAction($f, '1'), fn (PDO $holder) => $this->raceRevoke($holder, $f['actor'], Duties::RECORD));

            $this->assertFalse($outcome['success'], json_encode($outcome));
            $this->assertSame(0, $this->records($f));
        } finally {
            $this->purgeRaceCompany($f['pdo'], $f['company']);
        }
    }
}
