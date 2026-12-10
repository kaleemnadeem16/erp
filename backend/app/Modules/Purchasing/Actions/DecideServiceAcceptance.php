<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Exceptions\DomainInvariantException;
use App\Models\User;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\ServiceAcceptanceDecision;
use App\Modules\Purchasing\Models\ServicePerformanceRecord;
use App\Modules\Purchasing\Support\PurchaseOrderAccess;
use App\Modules\Purchasing\Support\PurchaseOrderStatus;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceAccess;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceInput;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceLineProgress;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Accepts, disputes or rejects one performance record's whole quantity, or corrects the record's current decision (ADR 0149). History is never edited: a
 * correction is a new decision superseding the head the caller saw (`expected_head_decision_id`); a moved head refuses with STALE_DECISION.
 *
 * Locks: company access fence → actor → order header (reach under the lock) → order line → performance record. When the decision completes the order's last
 * open line the order closes; a correction that reopens a line reopens a closed order — the same rule goods receipt uses.
 */
final class DecideServiceAcceptance
{
    /**
     * @param  array{accepted_qty: mixed, disputed_qty: mixed, rejected_qty: mixed, reason?: mixed, expected_head_decision_id?: mixed, request_key: mixed}  $input
     * @return array{decision: ServiceAcceptanceDecision, replayed: bool}
     */
    public function __invoke(User $actor, int $orderId, int $recordId, array $input): array
    {
        if (! ServiceAcceptanceAccess::may($actor, ServiceAcceptanceDutyManifest::DECIDE)) {
            throw new AuthorizationException('You are not permitted to decide supplier service acceptance.');
        }
        $key = ServiceAcceptanceInput::requestKey($input['request_key'] ?? null);
        $accepted = ServiceAcceptanceInput::quantity($input['accepted_qty'] ?? null, 'accepted_qty');
        $disputed = ServiceAcceptanceInput::quantity($input['disputed_qty'] ?? null, 'disputed_qty');
        $rejected = ServiceAcceptanceInput::quantity($input['rejected_qty'] ?? null, 'rejected_qty');
        $reason = ServiceAcceptanceInput::optionalText($input['reason'] ?? null, 2000, 'reason');
        $expectedHead = $input['expected_head_decision_id'] ?? null;
        if ($expectedHead !== null && (! is_int($expectedHead) || $expectedHead < 1)) {
            throw new DomainInvariantException('The decision you are correcting is not valid.', 'expected_head_decision_id');
        }
        $hash = hash('sha256', json_encode(['kind' => 'decide', 'actor' => $actor->id, 'order' => $orderId, 'record' => $recordId, 'head' => $expectedHead,
            'accepted' => (string) $accepted, 'disputed' => (string) $disputed, 'rejected' => (string) $rejected, 'reason' => $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $orderId, $recordId, $key, $accepted, $disputed, $rejected, $reason, $expectedHead, $hash): array {
            $actor = ServiceAcceptanceAccess::requireInTransaction($actor, ServiceAcceptanceDutyManifest::DECIDE, 'decide supplier service acceptance');
            $order = PurchaseOrderAccess::make()->lockForDuty($actor, $orderId, ServiceAcceptanceDutyManifest::DECIDE);
            $record = ServicePerformanceRecord::query()->where('purchase_order_id', $order->id)->find($recordId);
            if ($record === null) {
                throw (new ModelNotFoundException)->setModel(ServicePerformanceRecord::class, [$recordId]);
            }
            $line = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->lockForUpdate()->findOrFail($record->purchase_order_line_id);
            ServicePerformanceRecord::query()->whereKey($record->id)->lockForUpdate()->first();

            $existing = ServiceAcceptanceDecision::query()->where('request_key', $key)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->payload_hash, $hash)) {
                    throw new DomainInvariantException('This request key was already used for a different request.', 'request_key', 'REQUEST_KEY_REUSED');
                }

                return ['decision' => $existing, 'replayed' => true];
            }
            if (! in_array($order->status, [PurchaseOrderStatus::Issued, PurchaseOrderStatus::Closed], true)) {
                throw new DomainInvariantException('Service acceptance can be decided only on an issued or closed purchase order.', 'status', 'ORDER_NOT_OPEN_FOR_ACCEPTANCE');
            }
            $head = ServiceLineProgress::effectiveDecisions([$record->id])[$record->id] ?? null;
            if ($head?->id !== $expectedHead) {
                throw new DomainInvariantException('This record was decided or corrected since you opened it. Reload and review it again.', 'expected_head_decision_id', 'STALE_DECISION');
            }
            $performed = BigDecimal::of($record->performed_qty);
            if (! $accepted->plus($disputed)->plus($rejected)->isEqualTo($performed)) {
                throw new DomainInvariantException('Accepted, disputed and rejected must add up to the performed quantity.', 'accepted_qty', 'SPLIT_MUST_EQUAL_PERFORMED');
            }
            if ($reason === null && ($head !== null || $disputed->isPositive() || $rejected->isPositive())) {
                throw new DomainInvariantException('Give a reason for a dispute, a rejection or a correction.', 'reason', 'REASON_REQUIRED');
            }
            if ($head !== null && $accepted->isEqualTo($head->accepted_qty) && $disputed->isEqualTo($head->disputed_qty) && $rejected->isEqualTo($head->rejected_qty)) {
                throw new DomainInvariantException('A correction must change the decision.', 'accepted_qty', 'NO_CHANGE');
            }
            $progress = ServiceLineProgress::of($line);
            $before = $head === null ? $performed : BigDecimal::of($head->accepted_qty)->plus($head->disputed_qty);
            if ($accepted->plus($disputed)->minus($before)->isGreaterThan($progress['open'])) {
                throw new DomainInvariantException('The decision would hold more than the line still has open.', 'accepted_qty', 'SERVICE_QUANTITY_EXCEEDS_OPEN');
            }

            $decision = ServiceAcceptanceDecision::query()->create([
                'performance_record_id' => $record->id, 'purchase_order_line_id' => $line->id, 'performed_qty' => (string) $performed,
                'supersedes_decision_id' => $head?->id, 'accepted_qty' => (string) $accepted, 'disputed_qty' => (string) $disputed,
                'rejected_qty' => (string) $rejected, 'reason' => $reason, 'decided_by' => $actor->id, 'request_key' => $key, 'payload_hash' => $hash,
            ]);
            $this->settleOrderStatus($order);

            return ['decision' => $decision->refresh(), 'replayed' => false];
        });
    }

    private function settleOrderStatus(PurchaseOrder $order): void
    {
        $complete = $order->lines()->get()->every(fn (PurchaseOrderLine $line): bool => ServiceLineProgress::isComplete($line));
        if ($order->status === PurchaseOrderStatus::Issued && $complete) {
            $order->update(['status' => PurchaseOrderStatus::Closed, 'closed_at' => now()]);
        } elseif ($order->status === PurchaseOrderStatus::Closed && ! $complete) {
            $order->update(['status' => PurchaseOrderStatus::Issued, 'closed_at' => null]);
        }
    }
}
