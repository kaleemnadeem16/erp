<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Support\ServiceAcceptance;

use App\Modules\Inventory\Models\Item;
use App\Modules\Inventory\Support\ItemType;
use App\Modules\Purchasing\Models\GoodsReceiptLine;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\ServiceAcceptanceDecision;
use App\Modules\Purchasing\Models\ServicePerformanceRecord;
use App\Modules\Purchasing\Support\GoodsReceiptStatus;
use Brick\Math\BigDecimal;

/**
 * Where one purchase-order line stands (ADR 0149): for a service line, how much is pending a decision, accepted, disputed and rejected, from each record's
 * EFFECTIVE decision (the one nothing supersedes); and, for every line, whether it is complete — the single predicate goods receipt, short-close and
 * service acceptance use to close or reopen an order.
 */
final class ServiceLineProgress
{
    public const SERVICE_TYPES = [ItemType::Service, ItemType::Labour, ItemType::Plant];

    /** A line may carry service acceptance only for a non-stocked service, labour or hire item, in its own unit (no conversion). */
    public static function isEligible(PurchaseOrderLine $line, ?Item $item = null): bool
    {
        $item ??= Item::query()->find($line->item_id);

        return $item !== null && ! $item->is_stocked && in_array($item->type, self::SERVICE_TYPES, true)
            && $line->purchase_uom_id === $line->stock_uom_id && BigDecimal::of($line->uom_factor)->isEqualTo(1);
    }

    /**
     * @return array{pending: BigDecimal, accepted: BigDecimal, disputed: BigDecimal, rejected: BigDecimal, held: BigDecimal, open: BigDecimal, records: int}
     */
    public static function of(PurchaseOrderLine $line): array
    {
        $zero = BigDecimal::zero();
        $totals = ['pending' => $zero, 'accepted' => $zero, 'disputed' => $zero, 'rejected' => $zero, 'held' => $zero];
        $records = ServicePerformanceRecord::query()->where('purchase_order_line_id', $line->id)->get(['id', 'performed_qty']);
        $heads = self::effectiveDecisions($records->pluck('id')->all());
        foreach ($records as $record) {
            $head = $heads[$record->id] ?? null;
            if ($head === null) {
                $totals['pending'] = $totals['pending']->plus($record->performed_qty);
                $totals['held'] = $totals['held']->plus($record->performed_qty);

                continue;
            }
            $totals['accepted'] = $totals['accepted']->plus($head->accepted_qty);
            $totals['disputed'] = $totals['disputed']->plus($head->disputed_qty);
            $totals['rejected'] = $totals['rejected']->plus($head->rejected_qty);
            $totals['held'] = $totals['held']->plus($head->accepted_qty)->plus($head->disputed_qty);
        }
        $totals['open'] = BigDecimal::of($line->ordered_qty)->minus($line->short_closed_stock_qty)->minus($totals['held']);
        $totals['records'] = $records->count();

        return $totals;
    }

    /**
     * The effective (unsuperseded) decision of each record.
     *
     * @param  list<int>  $recordIds
     * @return array<int, ServiceAcceptanceDecision>
     */
    public static function effectiveDecisions(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        return ServiceAcceptanceDecision::query()->whereIn('performance_record_id', $recordIds)
            ->whereNotExists(fn ($q) => $q->from('service_acceptance_decisions as s')->whereColumn('s.company_id', 'service_acceptance_decisions.company_id')
                ->whereColumn('s.supersedes_decision_id', 'service_acceptance_decisions.id'))
            ->get()->keyBy('performance_record_id')->all();
    }

    /** Complete: short-closed, fully received (goods), or fully accepted (service). */
    public static function isComplete(PurchaseOrderLine $line): bool
    {
        if (BigDecimal::of($line->short_closed_stock_qty)->isGreaterThan(0)) {
            return true;
        }
        $received = GoodsReceiptLine::query()->where('purchase_order_line_id', $line->id)
            ->whereHas('goodsReceipt', fn ($query) => $query->where('status', GoodsReceiptStatus::Posted->value))
            ->sum('stock_qty');
        if (BigDecimal::of((string) $received)->isGreaterThanOrEqualTo(BigDecimal::of($line->ordered_stock_qty))) {
            return true;
        }
        if (! ServicePerformanceRecord::query()->where('purchase_order_line_id', $line->id)->exists()) {
            return false;
        }

        return self::of($line)['accepted']->isGreaterThanOrEqualTo(BigDecimal::of($line->ordered_qty));
    }
}
