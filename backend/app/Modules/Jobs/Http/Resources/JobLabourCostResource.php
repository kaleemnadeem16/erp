<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Queries\ReadJobLabourCosts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The cost projection of {@see ReadJobLabourCosts}; money is decimal text in the company base currency. */
final class JobLabourCostResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $fields */
        $fields = $this->resource;

        return [
            /** @var int */
            'job_id' => $fields['job_id'],
            /** @var string|null */
            'currency' => $fields['currency'],
            /** @var int */
            'cost_sequence' => $fields['cost_sequence'],
            /** @var 'UNASSESSED' */
            'coverage' => $fields['coverage'],
            /** @var string|null */
            'known_actual' => $fields['known_actual'],
            /** @var string|null */
            'pending_subtotal' => $fields['pending_subtotal'],
            /** @var int */
            'pending_count' => $fields['pending_count'],
            /** @var list<array{id:int,source_no:int,status:'PENDING'|'RECOGNISED'|'CORRECTION_PENDING'|'VOID_PENDING'|'VOIDED',effective_amount:string|null,effective_revision_no:int|null,revisions:list<array{revision_no:int,fingerprint:string,kind:'RECORD'|'CORRECT'|'VOID',amount:string|null,occurred_from:string|null,occurred_to:string|null,basis:string|null,source_reference:string|null,reason:string|null,recorded_at:string,recorded_by:string|null,recognised_at:string|null,recognised_by:string|null,adjustment:string|null}>}> */
            'entries' => $fields['entries'],
        ];
    }
}
