<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where a purchase order's service lines stand (ADR 0149): quantities per line, every performance record and its full decision history, and what the caller may
 * do. Quantities in the line's own unit, dates, names and written reasons only — never a price, amount or currency.
 */
final class ServiceAcceptanceResource extends JsonResource
{
    /**
     * @return array{
     *     purchase_order_id: int, status: string, can: array{record: bool, decide: bool},
     *     lines: list<array{id: int, line_number: int, item_code: string|null, description: string, unit: string|null, ordered_qty: string, short_closed_qty: string,
     *         pending_qty: string, accepted_qty: string, disputed_qty: string, rejected_qty: string, open_qty: string,
     *         records: list<array{id: int, performed_qty: string, performed_from: string, performed_to: string|null, supplier_reference: string|null, note: string|null,
     *             recorded_by: array{id: int, name: string}, recorded_at: string, state: string, effective_decision_id: int|null,
     *             decisions: list<array{id: int, supersedes_decision_id: int|null, accepted_qty: string, disputed_qty: string, rejected_qty: string, reason: string|null,
     *                 decided_by: array{id: int, name: string}, decided_at: string, is_effective: bool}>}>}>
     * }
     */
    public function toArray(Request $request): array
    {
        /** @var array{purchase_order_id: int, status: string, can: array{record: bool, decide: bool}, lines: list<array{id: int, line_number: int, item_code: string|null, description: string, unit: string|null, ordered_qty: string, short_closed_qty: string, pending_qty: string, accepted_qty: string, disputed_qty: string, rejected_qty: string, open_qty: string, records: list<array{id: int, performed_qty: string, performed_from: string, performed_to: string|null, supplier_reference: string|null, note: string|null, recorded_by: array{id: int, name: string}, recorded_at: string, state: string, effective_decision_id: int|null, decisions: list<array{id: int, supersedes_decision_id: int|null, accepted_qty: string, disputed_qty: string, rejected_qty: string, reason: string|null, decided_by: array{id: int, name: string}, decided_at: string, is_effective: bool}>}>}>} $data */
        $data = $this->resource;

        return $data;
    }
}
