<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\ServiceAcceptanceDecision;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ServiceAcceptanceDecision */
final class ServiceAcceptanceDecisionResource extends JsonResource
{
    /** @return array{id: int, performance_record_id: int, supersedes_decision_id: int|null, accepted_qty: string, disputed_qty: string, rejected_qty: string, reason: string|null, decided_by: int, decided_at: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'performance_record_id' => $this->performance_record_id, 'supersedes_decision_id' => $this->supersedes_decision_id,
            'accepted_qty' => (string) $this->accepted_qty, 'disputed_qty' => (string) $this->disputed_qty, 'rejected_qty' => (string) $this->rejected_qty,
            'reason' => $this->reason, 'decided_by' => $this->decided_by, 'decided_at' => $this->decided_at->toIso8601ZuluString(),
        ];
    }
}
