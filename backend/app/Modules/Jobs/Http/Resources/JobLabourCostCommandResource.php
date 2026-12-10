<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Support\Labour\JobLabourOutcome;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Safe references only: no amount or Job total, so a writer without job.cost.view learns nothing about cost.
 *
 * @mixin JobLabourOutcome
 */
final class JobLabourCostCommandResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var JobLabourOutcome $outcome */
        $outcome = $this->resource;

        return [
            'job_id' => $outcome->jobId,
            'cost_event_id' => $outcome->costEventId,
            'cost_sequence' => $outcome->costSequence,
            'operation' => $outcome->operation,
            'source_id' => $outcome->sourceId,
            'revision_id' => $outcome->revisionId,
            'revision_no' => $outcome->revisionNo,
            'recognition_id' => $outcome->recognitionId,
            'replayed' => $outcome->replayed,
        ];
    }
}
