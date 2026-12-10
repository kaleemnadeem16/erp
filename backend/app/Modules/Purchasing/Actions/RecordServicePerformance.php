<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Exceptions\DomainInvariantException;
use App\Models\User;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\ServicePerformanceRecord;
use App\Modules\Purchasing\Support\PurchaseOrderAccess;
use App\Modules\Purchasing\Support\PurchaseOrderStatus;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceAccess;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceInput;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceLineProgress;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Records how much of an issued service purchase-order line the supplier performed (ADR 0149). No stock effect, no money, no Job attribution.
 *
 * Locks: company access fence → actor → order header (reach judged under the lock) → order line. An exact retry (same key, same payload) returns the original
 * record after current authority and reach are re-checked under those locks; the same key with anything else refuses with REQUEST_KEY_REUSED.
 */
final class RecordServicePerformance
{
    /**
     * @param  array{performed_qty: mixed, performed_from: mixed, performed_to?: mixed, supplier_reference?: mixed, note?: mixed, request_key: mixed}  $input
     * @return array{record: ServicePerformanceRecord, replayed: bool}
     */
    public function __invoke(User $actor, int $orderId, int $lineId, array $input): array
    {
        if (! ServiceAcceptanceAccess::may($actor, ServiceAcceptanceDutyManifest::RECORD)) {
            throw new AuthorizationException('You are not permitted to record supplier service performance.');
        }
        $key = ServiceAcceptanceInput::requestKey($input['request_key'] ?? null);
        $qty = ServiceAcceptanceInput::positiveQuantity($input['performed_qty'] ?? null, 'performed_qty');
        [$from, $to] = ServiceAcceptanceInput::period($input['performed_from'] ?? null, $input['performed_to'] ?? null);
        $reference = ServiceAcceptanceInput::optionalText($input['supplier_reference'] ?? null, 120, 'supplier_reference');
        $note = ServiceAcceptanceInput::optionalText($input['note'] ?? null, 2000, 'note');
        $hash = hash('sha256', json_encode(['kind' => 'record', 'actor' => $actor->id, 'order' => $orderId, 'line' => $lineId, 'qty' => (string) $qty,
            'from' => $from, 'to' => $to, 'reference' => $reference, 'note' => $note], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $orderId, $lineId, $key, $qty, $from, $to, $reference, $note, $hash): array {
            $actor = ServiceAcceptanceAccess::requireInTransaction($actor, ServiceAcceptanceDutyManifest::RECORD, 'record supplier service performance');
            $order = PurchaseOrderAccess::make()->lockForDuty($actor, $orderId, ServiceAcceptanceDutyManifest::RECORD);
            $line = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->lockForUpdate()->findOrFail($lineId);

            $existing = ServicePerformanceRecord::query()->where('request_key', $key)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->payload_hash, $hash)) {
                    throw new DomainInvariantException('This request key was already used for a different request.', 'request_key', 'REQUEST_KEY_REUSED');
                }

                return ['record' => $existing, 'replayed' => true];
            }
            if ($order->status !== PurchaseOrderStatus::Issued) {
                throw new DomainInvariantException('Service performance can be recorded only on an issued purchase order.', 'status', 'ORDER_NOT_ISSUED');
            }
            if (! ServiceLineProgress::isEligible($line)) {
                throw new DomainInvariantException('Only a non-stocked service, labour or hire line in its own unit can carry service acceptance.', 'purchase_order_line_id', 'SERVICE_LINE_NOT_ELIGIBLE');
            }
            if ($qty->isGreaterThan(ServiceLineProgress::of($line)['open'])) {
                throw new DomainInvariantException('The performed quantity is more than the line still has open.', 'performed_qty', 'SERVICE_QUANTITY_EXCEEDS_OPEN');
            }

            $record = ServicePerformanceRecord::query()->create([
                'purchase_order_id' => $order->id, 'purchase_order_line_id' => $line->id, 'performed_qty' => (string) $qty,
                'performed_from' => $from, 'performed_to' => $to, 'supplier_reference' => $reference, 'note' => $note,
                'recorded_by' => $actor->id, 'request_key' => $key, 'payload_hash' => $hash,
            ]);

            return ['record' => $record->refresh(), 'replayed' => false];
        });
    }
}
