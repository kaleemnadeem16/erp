<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Exceptions\DomainInvariantException;
use App\Models\User;
use App\Modules\Approvals\Actions\InvalidateApprovals;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\ServicePerformanceRecord;
use App\Modules\Purchasing\Support\PurchaseOrderAccess;
use App\Modules\Purchasing\Support\PurchaseOrderApprovalSubject;
use App\Modules\Purchasing\Support\PurchaseOrderStatus;
use App\Support\Scope\DecisionActor;
use Illuminate\Support\Facades\DB;

final class CancelPurchaseOrder
{
    public function __construct(private readonly InvalidateApprovals $invalidateApprovals) {}

    public function __invoke(PurchaseOrder $order, string $reason, User $actor): PurchaseOrder
    {
        if (! $actor->can('purchasing.purchase-order.cancel')) {
            throw new DomainInvariantException('The actor is not permitted to cancel a purchase order.', 'cancelled_by');
        }

        return DB::transaction(function () use ($order, $reason, $actor): PurchaseOrder {
            // The early check only fails fast. The decision is taken from the stored actor, under the company access barrier, before any row lock.
            $actor = DecisionActor::require($actor, 'purchasing.purchase-order.cancel', 'cancel a purchase order', 'cancelled_by');
            $order = PurchaseOrderAccess::make()->lockForDuty($actor, $order->id, 'purchasing.purchase-order.cancel');
            if (! in_array($order->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Issued], true)) {
                throw new DomainInvariantException('This purchase order cannot be cancelled.', 'status');
            }
            // Recorded supplier service is history the order must keep (ADR 0149): end the unperformed rest by short-closing its lines instead.
            if (ServicePerformanceRecord::query()->where('purchase_order_id', $order->id)->exists()) {
                throw new DomainInvariantException('Supplier service has been recorded on this order, so it cannot be cancelled. Short-close the lines that will not be performed instead.', 'status', 'SERVICE_PERFORMANCE_RECORDED');
            }
            $this->invalidateApprovals->forSubject(PurchaseOrderApprovalSubject::CODE, $order->id, 'The order was cancelled.');
            $order->update(['status' => PurchaseOrderStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => $reason]);

            return $order->refresh()->load('lines');
        });
    }
}
