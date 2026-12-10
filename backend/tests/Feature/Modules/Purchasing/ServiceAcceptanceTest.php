<?php

namespace Tests\Feature\Modules\Purchasing;

use App\Exceptions\DomainInvariantException;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Uom;
use App\Models\User;
use App\Modules\Accounting\Models\ChartOfAccount;
use App\Modules\Accounting\Support\AccountType;
use App\Modules\Administration\Models\AccessScopeLimit;
use App\Modules\Inventory\Actions\CreateWarehouse;
use App\Modules\Inventory\Models\Category;
use App\Modules\Inventory\Models\Item;
use App\Modules\Parties\Models\Party;
use App\Modules\Parties\Models\SupplierAccount;
use App\Modules\Purchasing\Actions\CancelPurchaseOrder;
use App\Modules\Purchasing\Actions\DecideServiceAcceptance;
use App\Modules\Purchasing\Actions\IssuePurchaseOrder;
use App\Modules\Purchasing\Actions\RecordServicePerformance;
use App\Modules\Purchasing\Actions\ShortClosePurchaseOrderLine;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest as Duties;
use App\Support\CompanyContext;
use App\Support\PermissionRegistry;
use App\Support\UomDimension;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PurchasingActor;
use Tests\TestCase;

/** Supplier service acceptance (ADR 0149, docs/domain/supplier-service-acceptance.md). */
class ServiceAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private PurchaseOrder $order;

    private PurchaseOrderLine $line;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->order, $this->line] = $this->issuedServiceOrder('10.0000');
        $this->clerk = PurchasingActor::make([Duties::VIEW, Duties::RECORD, Duties::DECIDE]);
        $this->activate();
        $this->actingAs($this->clerk);
    }

    private function activate(string $status = 'ACTIVE'): void
    {
        $this->app->instance(Duties::class, new Duties([Duties::VIEW => $status, Duties::RECORD => $status, Duties::DECIDE => $status]));
    }

    private ?User $buyer = null;

    private function buyer(): User
    {
        return $this->buyer ??= PurchasingActor::make(['purchasing.purchase-order.create', 'purchasing.purchase-order.issue', 'purchasing.purchase-order.cancel',
            'purchasing.purchase-order.short-close', 'inventory.item.manage']);
    }

    /** @return array{PurchaseOrder, PurchaseOrderLine} */
    private function issuedServiceOrder(string $qty, bool $stocked = false): array
    {
        $code = bin2hex(random_bytes(3));
        $usd = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$']);
        if (Company::query()->findOrFail(1)->base_currency_id === null) {
            Company::query()->findOrFail(1)->update(['base_currency_id' => $usd->id]);
        }
        $party = Party::create(['code' => 'S'.$code, 'name' => 'Scaffolders '.$code]);
        $payable = ChartOfAccount::create(['code' => 'pay-'.$code, 'name' => 'Payable '.$code, 'type' => AccountType::Liability]);
        $supplier = SupplierAccount::create(['party_id' => $party->id, 'code' => 'S'.$code, 'payment_terms_days' => 30, 'payable_account_id' => $payable->id]);
        $uom = Uom::create(['code' => 'day'.$code, 'name' => 'Day '.$code, 'dimension' => UomDimension::Count, 'factor_to_base' => '1']);
        $category = Category::create(['code' => 'c'.$code, 'name' => 'Services '.$code, 'default_valuation_method' => 'AVCO']);
        $item = Item::create(['code' => 'svc-'.$code, 'name' => 'Scaffold hire', 'type' => $stocked ? 'RAW' : 'PLANT', 'stock_uom_id' => $uom->id, 'category_id' => $category->id]);
        $order = PurchaseOrder::create(['supplier_account_id' => $supplier->id, 'currency_id' => $usd->id, 'fx_rate' => '1.000000000',
            'fx_rate_date' => '2026-09-02', 'fx_rate_type' => 'SPOT', 'fx_rate_source' => 'manual', 'order_date' => '2026-09-02']);
        $line = PurchaseOrderLine::create(['purchase_order_id' => $order->id, 'line_number' => 1, 'item_id' => $item->id, 'description' => 'Scaffold hire',
            'ordered_qty' => $qty, 'purchase_uom_id' => $uom->id, 'ordered_stock_qty' => $qty, 'stock_uom_id' => $uom->id, 'uom_factor' => '1.000000000',
            'unit_price' => '100.0000', 'line_amount' => '1000.0000', 'base_unit_price' => '100.0000', 'base_line_amount' => '1000.0000']);
        app(IssuePurchaseOrder::class)($order, $this->buyer());

        return [$order->refresh(), $line->refresh()];
    }

    private function record(string $qty, string $key = 'r1', ?int $lineId = null, ?int $orderId = null): TestResponse
    {
        return $this->postJson('/api/v1/purchase-orders/'.($orderId ?? $this->order->id).'/service-acceptance/lines/'.($lineId ?? $this->line->id).'/records', [
            'performed_qty' => $qty, 'performed_from' => '2026-12-01', 'performed_to' => '2026-12-03', 'supplier_reference' => 'SES-1', 'request_key' => $key,
        ]);
    }

    private function decide(int $recordId, array $split, string $key, ?int $head = null, ?string $reason = null): TestResponse
    {
        return $this->postJson('/api/v1/purchase-orders/'.$this->order->id.'/service-acceptance/records/'.$recordId.'/decisions', [
            'accepted_qty' => $split[0], 'disputed_qty' => $split[1], 'rejected_qty' => $split[2], 'reason' => $reason,
            'expected_head_decision_id' => $head, 'request_key' => $key,
        ]);
    }

    private function show(): TestResponse
    {
        return $this->getJson('/api/v1/purchase-orders/'.$this->order->id.'/service-acceptance');
    }

    public function test_staged_duties_refuse_everyone_and_register_nothing(): void
    {
        $this->activate('STAGED');
        $this->show()->assertForbidden();
        $this->record('1')->assertForbidden();
        $this->decide(1, ['1', '0', '0'], 'd')->assertForbidden();
        try {
            app(RecordServicePerformance::class)($this->clerk, $this->order->id, $this->line->id, ['performed_qty' => '1', 'performed_from' => '2026-12-01', 'request_key' => 'x']);
            $this->fail('A staged duty must refuse the Action.');
        } catch (AuthorizationException) {
        }
        $this->assertSame(0, DB::table('service_performance_records')->count());

        $this->app->forgetInstance(Duties::class);
        $shipped = new Duties;
        $this->assertSame([Duties::VIEW => 'STAGED', Duties::RECORD => 'STAGED', Duties::DECIDE => 'STAGED'], $shipped->statuses());
        $this->assertEmpty(array_intersect([Duties::VIEW, Duties::RECORD, Duties::DECIDE], app(PermissionRegistry::class)->all()));
    }

    public function test_record_accept_dispute_reject_without_stock_or_money(): void
    {
        $moves = DB::table('stock_moves')->count();
        $id = $this->record('6.0000')->assertCreated()->assertJsonPath('data.performed_qty', '6.0000')->json('data.id');
        $this->show()->assertOk()->assertJsonPath('data.lines.0.pending_qty', '6.0000')->assertJsonPath('data.lines.0.open_qty', '4.0000')
            ->assertJsonPath('data.can.record', true)->assertJsonPath('data.can.decide', true);

        $this->decide($id, ['4', '1', '1'], 'd1')->assertUnprocessable()->assertJsonPath('reason_code', 'REASON_REQUIRED');
        $this->decide($id, ['4', '1', '0'], 'd2', null, 'x')->assertUnprocessable()->assertJsonPath('reason_code', 'SPLIT_MUST_EQUAL_PERFORMED');
        $this->decide($id, ['4', '1', '1'], 'd3', null, 'One day weather-bound, one day disputed')->assertCreated();

        $body = $this->show()->assertOk()
            ->assertJsonPath('data.lines.0.accepted_qty', '4.0000')->assertJsonPath('data.lines.0.disputed_qty', '1.0000')
            ->assertJsonPath('data.lines.0.rejected_qty', '1.0000')->assertJsonPath('data.lines.0.pending_qty', '0.0000')
            ->assertJsonPath('data.lines.0.open_qty', '5.0000')->assertJsonPath('data.lines.0.records.0.state', 'DECIDED')->getContent();
        foreach (['unit_price', 'line_amount', 'currency', 'amount'] as $money) {
            $this->assertStringNotContainsString($money, (string) $body);
        }
        $this->assertSame($moves, DB::table('stock_moves')->count());
        $this->assertSame(0, DB::table('goods_receipts')->count());
        $this->assertSame('ISSUED', $this->order->refresh()->status->value);
    }

    public function test_corrections_append_and_stale_heads_conflict(): void
    {
        $id = $this->record('5')->json('data.id');
        $first = $this->decide($id, ['3', '2', '0'], 'd1', null, 'Two days disputed')->assertCreated()->json('data.id');
        $this->decide($id, ['5', '0', '0'], 'd2')->assertStatus(409)->assertJsonPath('reason_code', 'STALE_DECISION');
        $this->decide($id, ['3', '2', '0'], 'd3', $first, 'same')->assertUnprocessable()->assertJsonPath('reason_code', 'NO_CHANGE');
        $this->decide($id, ['5', '0', '0'], 'd4', $first)->assertUnprocessable()->assertJsonPath('reason_code', 'REASON_REQUIRED');
        $second = $this->decide($id, ['4', '0', '1'], 'd5', $first, 'Dispute settled: one day rejected')->assertCreated()
            ->assertJsonPath('data.supersedes_decision_id', $first)->json('data.id');
        $this->decide($id, ['5', '0', '0'], 'd6', $first, 'late')->assertStatus(409)->assertJsonPath('reason_code', 'STALE_DECISION');

        $history = $this->show()->json('data.lines.0.records.0');
        $this->assertSame($second, $history['effective_decision_id']);
        $this->assertSame([false, true], array_column($history['decisions'], 'is_effective'));

        foreach (['UPDATE service_acceptance_decisions SET accepted_qty = 5', 'DELETE FROM service_acceptance_decisions', 'UPDATE service_performance_records SET performed_qty = 9'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("Evidence must be append-only: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        // A second root or a fork of the chain is refused by the database.
        $this->expectException(QueryException::class);
        DB::table('service_acceptance_decisions')->insert(['company_id' => 1, 'performance_record_id' => $id, 'purchase_order_line_id' => $this->line->id,
            'performed_qty' => '5', 'supersedes_decision_id' => $first, 'accepted_qty' => '5', 'disputed_qty' => '0', 'rejected_qty' => '0', 'reason' => 'fork',
            'decided_by' => $this->clerk->id, 'request_key' => 'raw', 'payload_hash' => str_repeat('a', 64)]);
    }

    public function test_exact_retries_replay_changed_intent_conflicts_and_retry_rechecks_authority(): void
    {
        $id = $this->record('2', 'same')->assertCreated()->json('data.id');
        $this->record('2', 'same')->assertOk()->assertJsonPath('data.id', $id);
        $this->record('3', 'same')->assertStatus(409)->assertJsonPath('reason_code', 'REQUEST_KEY_REUSED');
        $this->assertSame(1, DB::table('service_performance_records')->count());

        $decision = $this->decide($id, ['2', '0', '0'], 'dk')->assertCreated()->json('data.id');
        $this->decide($id, ['2', '0', '0'], 'dk')->assertOk()->assertJsonPath('data.id', $decision);
        $this->decide($id, ['1', '0', '1'], 'dk', null, 'r')->assertStatus(409)->assertJsonPath('reason_code', 'REQUEST_KEY_REUSED');

        $this->clerk->revokePermissionTo(Duties::RECORD);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->record('2', 'same')->assertForbidden();
        DB::table('users')->where('id', $this->clerk->id)->update(['status' => 'SUSPENDED']);
        $this->expectException(AuthorizationException::class);
        app(DecideServiceAcceptance::class)($this->clerk->refresh()->setAttribute('status', 'ACTIVE'), $this->order->id, $id,
            ['accepted_qty' => '2', 'disputed_qty' => '0', 'rejected_qty' => '0', 'expected_head_decision_id' => null, 'request_key' => 'dk']);
    }

    public function test_capacity_eligibility_and_status_are_enforced_by_action_and_database(): void
    {
        $this->record('8', 'a')->assertCreated();
        $this->record('3', 'b')->assertUnprocessable()->assertJsonPath('reason_code', 'SERVICE_QUANTITY_EXCEEDS_OPEN');
        $this->record('0', 'c')->assertUnprocessable();
        $this->record('1.12345', 'd')->assertUnprocessable();
        try {
            DB::transaction(fn () => DB::table('service_performance_records')->insert(['company_id' => 1, 'purchase_order_id' => $this->order->id,
                'purchase_order_line_id' => $this->line->id, 'performed_qty' => '3', 'performed_from' => '2026-12-01', 'recorded_by' => $this->clerk->id,
                'request_key' => 'raw', 'payload_hash' => str_repeat('b', 64)]));
            $this->fail('The database must refuse capacity beyond the open ordered quantity.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('exceed', $e->getMessage());
        }

        [$goods, $goodsLine] = $this->issuedServiceOrder('5', stocked: true);
        $this->record('1', 'g', $goodsLine->id, $goods->id)->assertUnprocessable()->assertJsonPath('reason_code', 'SERVICE_LINE_NOT_ELIGIBLE');
        $this->record('1', 'h', $goodsLine->id)->assertNotFound();
    }

    public function test_cancel_refuses_recorded_service_and_short_close_respects_accepted_quantity(): void
    {
        $id = $this->record('4', 'a')->json('data.id');
        $buyer = $this->buyer();
        try {
            app(CancelPurchaseOrder::class)($this->order, 'Supplier left', $buyer);
            $this->fail('Recorded service must block cancellation.');
        } catch (DomainInvariantException $e) {
            $this->assertSame('SERVICE_PERFORMANCE_RECORDED', $e->reasonCode);
        }
        try {
            DB::transaction(fn () => DB::table('purchase_orders')->where('id', $this->order->id)->update(['status' => 'CANCELLED']));
            $this->fail('The database must refuse cancelling an order with recorded service.');
        } catch (QueryException) {
        }
        try {
            app(ShortClosePurchaseOrderLine::class)($this->line, $buyer);
            $this->fail('Undecided service must block short-close.');
        } catch (DomainInvariantException $e) {
            $this->assertSame('SERVICE_DECISION_OPEN', $e->reasonCode);
        }
        $this->decide($id, ['3', '0', '1'], 'd', null, 'One visit not done')->assertCreated();
        $closed = app(ShortClosePurchaseOrderLine::class)($this->line, $buyer);
        $this->assertSame('7.0000', $closed->short_closed_stock_qty);
        $this->assertSame('CLOSED', $this->order->refresh()->status->value);

        $this->actingAs($this->clerk);
        $this->show()->assertJsonPath('data.lines.0.open_qty', '0.0000')->assertJsonPath('data.can.record', false);
        // Re-accepting the rejected visit would exceed what the line still has: refused, and the short-close is never undercut in the database.
        $head = $this->show()->json('data.lines.0.records.0.effective_decision_id');
        $this->decide($id, ['4', '0', '0'], 'd2', $head, 'Visit found done')->assertUnprocessable()->assertJsonPath('reason_code', 'SERVICE_QUANTITY_EXCEEDS_OPEN');
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('purchase_order_lines')->where('id', $this->line->id)->update(['short_closed_stock_qty' => '8']));
    }

    public function test_full_acceptance_closes_the_order_and_a_correction_reopens_it(): void
    {
        $id = $this->record('10', 'a')->json('data.id');
        $head = $this->decide($id, ['10', '0', '0'], 'd1')->assertCreated()->json('data.id');
        $this->assertSame('CLOSED', $this->order->refresh()->status->value);
        $this->record('1', 'late')->assertUnprocessable()->assertJsonPath('reason_code', 'ORDER_NOT_ISSUED');
        $this->decide($id, ['9', '1', '0'], 'd2', $head, 'Snag list: one day disputed')->assertCreated();
        $this->assertSame('ISSUED', $this->order->refresh()->status->value);
    }

    public function test_record_and_decide_are_independent_duties_and_reach_is_record_scoped(): void
    {
        $recorder = PurchasingActor::make([Duties::RECORD]);
        $this->actingAs($recorder);
        $id = $this->record('1', 'a')->assertCreated()->json('data.id');
        $this->show()->assertOk()->assertJsonPath('data.can.decide', false);
        $this->decide($id, ['1', '0', '0'], 'd')->assertForbidden();

        AccessScopeLimit::create(['user_id' => $recorder->id, 'permission' => Duties::RECORD, 'scope' => 'OWN']);
        $this->record('1', 'b')->assertNotFound();
        $this->show()->assertNotFound();
    }

    public function test_other_company_orders_and_records_are_absent_by_id(): void
    {
        $id = $this->record('1', 'a')->json('data.id');
        $this->app->instance(CompanyContext::class, new class extends CompanyContext
        {
            public function id(): int
            {
                return 2;
            }
        });
        $this->show()->assertNotFound();
        $this->record('1', 'b')->assertNotFound();
        $this->decide($id, ['1', '0', '0'], 'd')->assertNotFound();
    }

    public function test_a_goods_receipt_cannot_stand_in_for_service_acceptance(): void
    {
        $warehouse = app(CreateWarehouse::class)(['code' => 'main', 'name' => 'Main', 'location_code' => 'main', 'location_name' => 'Main'],
            PurchasingActor::make(['inventory.warehouse.manage']));
        $receiver = PurchasingActor::make(['purchasing.goods-receipt.create', 'purchasing.goods-receipt.post']);
        $this->actingAs($receiver);
        $moves = DB::table('stock_moves')->count();
        $created = $this->postJson('/api/v1/goods-receipts', [
            'supplier_account_id' => $this->order->supplier_account_id, 'physical_arrival_at' => now()->toIso8601String(), 'posting_date' => now()->format('Y-m-d'),
            'lines' => [['purchase_order_line_id' => $this->line->id, 'item_id' => $this->line->item_id, 'location_id' => $warehouse->locations()->sole()->id,
                'received_qty' => '2.0000', 'received_uom_id' => $this->line->purchase_uom_id, 'provisional_unit_cost' => '100.0000',
                'currency_id' => $this->order->currency_id, 'fx_rate' => '1.000000000', 'fx_rate_date' => now()->format('Y-m-d'), 'fx_rate_type' => 'SPOT', 'fx_rate_source' => 'manual']],
        ]);
        if ($created->status() === 201) {
            $this->postJson('/api/v1/goods-receipts/'.$created->json('data.id').'/post')->assertUnprocessable();
        } else {
            $created->assertUnprocessable();
        }
        $this->assertSame($moves, DB::table('stock_moves')->count());
        $this->assertSame(0, DB::table('goods_receipts')->where('status', 'POSTED')->count());
    }
}
