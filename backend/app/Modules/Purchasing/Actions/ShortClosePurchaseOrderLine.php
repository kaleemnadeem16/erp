<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Exceptions\DomainInvariantException;
use App\Models\User;
use App\Modules\Purchasing\Models\GoodsReceiptLine;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\ServicePerformanceRecord;
use App\Modules\Purchasing\Support\GoodsReceiptStatus;
use App\Modules\Purchasing\Support\PurchaseOrderAccess;
use App\Modules\Purchasing\Support\PurchaseOrderStatus;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceLineProgress;
use App\Support\Scope\DecisionActor;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

final class ShortClosePurchaseOrderLine
{
    public function __invoke(PurchaseOrderLine $line, User $actor): PurchaseOrderLine
    {
        if (! $actor->can('purchasing.purchase-order.short-close')) {
            throw new DomainInvariantException('The actor is not permitted to short-close a purchase-order line.', 'status');
        }

        return DB::transaction(function () use ($line, $actor): PurchaseOrderLine {
            // The early check only fails fast. The decision is taken from the stored actor, under the company access barrier, before any row lock.
            $actor = DecisionActor::require($actor, 'purchasing.purchase-order.short-close', 'short-close a purchase-order line', 'status');
            try {
                $order = PurchaseOrderAccess::make()->lockForDuty($actor, $line->purchase_order_id, 'purchasing.purchase-order.short-close');
            } catch (ModelNotFoundException) {
                throw (new ModelNotFoundException)->setModel(PurchaseOrderLine::class, [$line->id]);
            }
            $line = PurchaseOrderLine::query()->lockForUpdate()->findOrFail($line->id);
            if ($order->status !== PurchaseOrderStatus::Issued) {
                throw new DomainInvariantException('Only an issued purchase-order line can be short-closed.', 'status');
            }
            if (ServicePerformanceRecord::query()->where('purchase_order_line_id', $line->id)->exists()) {
                // A service line (ADR 0149): only what was never performed may be closed, and nothing may still await a decision or be in dispute.
                $service = ServiceLineProgress::of($line);
                if ($service['pending']->isPositive() || $service['disputed']->isPositive()) {
                    throw new DomainInvariantException('Decide the recorded service on this line, including any dispute, before short-closing it.', 'status', 'SERVICE_DECISION_OPEN');
                }
                $remaining = BigDecimal::of($line->ordered_stock_qty)->minus($service['accepted']);
            } else {
                $remaining = BigDecimal::of($line->ordered_stock_qty)->minus($this->effectiveReceived($line));
            }
            if (! $remaining->isGreaterThan(0)) {
                throw new DomainInvariantException('A fully received PO line cannot be short-closed.', 'status');
            }
            $line->update(['short_closed_stock_qty' => (string) $remaining]);

            $hasOpenLines = $order->lines()->get()->contains(fn (PurchaseOrderLine $orderLine): bool => ! ServiceLineProgress::isComplete($orderLine));
            if (! $hasOpenLines) {
                $order->update(['status' => PurchaseOrderStatus::Closed, 'closed_at' => now()]);
            }

            return $line->refresh();
        });
    }

    private function effectiveReceived(PurchaseOrderLine $line): BigDecimal
    {
        return BigDecimal::of((string) GoodsReceiptLine::query()
            ->where('purchase_order_line_id', $line->id)
            ->whereHas('goodsReceipt', fn ($query) => $query->where('status', GoodsReceiptStatus::Posted->value))
            ->sum('stock_qty'));
    }
}
