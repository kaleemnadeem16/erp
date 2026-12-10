<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\ServicePerformanceRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ServicePerformanceRecord */
final class ServicePerformanceRecordResource extends JsonResource
{
    /** @return array{id: int, purchase_order_id: int, purchase_order_line_id: int, performed_qty: string, performed_from: string, performed_to: string|null, supplier_reference: string|null, note: string|null, recorded_by: int, recorded_at: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'purchase_order_id' => $this->purchase_order_id, 'purchase_order_line_id' => $this->purchase_order_line_id,
            'performed_qty' => (string) $this->performed_qty, 'performed_from' => $this->performed_from->format('Y-m-d'),
            'performed_to' => $this->performed_to?->format('Y-m-d'), 'supplier_reference' => $this->supplier_reference, 'note' => $this->note,
            'recorded_by' => $this->recorded_by, 'recorded_at' => $this->recorded_at->toIso8601ZuluString(),
        ];
    }
}
