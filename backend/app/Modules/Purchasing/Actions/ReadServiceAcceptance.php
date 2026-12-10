<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Inventory\Models\Item;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\ServiceAcceptanceDecision;
use App\Modules\Purchasing\Models\ServicePerformanceRecord;
use App\Modules\Purchasing\Support\PurchaseOrderAccess;
use App\Modules\Purchasing\Support\PurchaseOrderStatus;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceAccess;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceLineProgress;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Where an order's service lines stand (ADR 0149): per eligible line, the quantities and every performance record with its full decision history and which
 * decision is effective. Quantities, dates, names and written reasons only — never a price, amount or currency.
 */
final class ReadServiceAcceptance
{
    /**
     * @return array{purchase_order_id: int, status: string, can: array{record: bool, decide: bool}, lines: list<array<string, mixed>>}
     */
    public function __invoke(User $user, PurchaseOrder $order): array
    {
        if (! ServiceAcceptanceAccess::mayAny($user, ...ServiceAcceptanceAccess::READ_DUTIES)) {
            throw new AuthorizationException('You are not permitted to view supplier service acceptance.');
        }
        ServiceAcceptanceAccess::requireReadableOrder($user, $order);

        $lines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->with('purchaseUom')->orderBy('line_number')->get();
        $items = Item::query()->whereIn('id', $lines->pluck('item_id')->unique()->all())->get()->keyBy('id');
        $records = ServicePerformanceRecord::query()->where('purchase_order_id', $order->id)->with(['recorder:id,name', 'decisions.decider:id,name'])->orderBy('id')->get()->groupBy('purchase_order_line_id');

        $out = [];
        foreach ($lines as $line) {
            if (! ServiceLineProgress::isEligible($line, $items->get($line->item_id))) {
                continue;
            }
            $progress = ServiceLineProgress::of($line);
            $out[] = [
                'id' => $line->id, 'line_number' => $line->line_number, 'item_code' => $line->item_code, 'description' => $line->description,
                'unit' => $line->purchaseUom?->code, 'ordered_qty' => (string) $line->ordered_qty, 'short_closed_qty' => (string) $line->short_closed_stock_qty,
                'pending_qty' => (string) $progress['pending']->toScale(4), 'accepted_qty' => (string) $progress['accepted']->toScale(4), 'disputed_qty' => (string) $progress['disputed']->toScale(4),
                'rejected_qty' => (string) $progress['rejected']->toScale(4), 'open_qty' => (string) $progress['open']->toScale(4),
                'records' => ($records->get($line->id) ?? collect())->map(fn (ServicePerformanceRecord $record): array => $this->record($record))->values()->all(),
            ];
        }

        $reach = fn (string $duty): bool => ServiceAcceptanceAccess::may($user, $duty)
            && PurchaseOrderAccess::make()->scopeForDuty(PurchaseOrder::query(), $user, $duty)->whereKey($order->id)->exists();

        return [
            'purchase_order_id' => $order->id,
            'status' => $order->status->value,
            'can' => [
                'record' => $order->status === PurchaseOrderStatus::Issued && $reach(ServiceAcceptanceDutyManifest::RECORD),
                'decide' => in_array($order->status, [PurchaseOrderStatus::Issued, PurchaseOrderStatus::Closed], true) && $reach(ServiceAcceptanceDutyManifest::DECIDE),
            ],
            'lines' => $out,
        ];
    }

    /** @return array<string, mixed> */
    private function record(ServicePerformanceRecord $record): array
    {
        $superseded = $record->decisions->pluck('supersedes_decision_id')->filter()->all();
        $effective = $record->decisions->first(fn (ServiceAcceptanceDecision $d): bool => ! in_array($d->id, $superseded, true));

        return [
            'id' => $record->id, 'performed_qty' => (string) $record->performed_qty,
            'performed_from' => $record->performed_from->format('Y-m-d'), 'performed_to' => $record->performed_to?->format('Y-m-d'),
            'supplier_reference' => $record->supplier_reference, 'note' => $record->note,
            'recorded_by' => ['id' => $record->recorder->id, 'name' => $record->recorder->name], 'recorded_at' => $record->recorded_at->toIso8601ZuluString(),
            'state' => $effective === null ? 'PENDING' : 'DECIDED',
            'effective_decision_id' => $effective?->id,
            'decisions' => $record->decisions->map(fn (ServiceAcceptanceDecision $d): array => [
                'id' => $d->id, 'supersedes_decision_id' => $d->supersedes_decision_id, 'accepted_qty' => (string) $d->accepted_qty,
                'disputed_qty' => (string) $d->disputed_qty, 'rejected_qty' => (string) $d->rejected_qty, 'reason' => $d->reason,
                'decided_by' => ['id' => $d->decider->id, 'name' => $d->decider->name], 'decided_at' => $d->decided_at->toIso8601ZuluString(),
                'is_effective' => $d->id === $effective?->id,
            ])->values()->all(),
        ];
    }
}
