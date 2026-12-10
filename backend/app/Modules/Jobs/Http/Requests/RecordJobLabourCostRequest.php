<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Actions\RecordJobLabourCost;

final class RecordJobLabourCostRequest extends JobLabourCostRequest
{
    protected function duties(): array
    {
        return RecordJobLabourCost::duties($this->boolean('recognise'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->commandRules() + [
            // Money is a decimal string, never a JSON number.
            'amount' => ['required', 'string', 'regex:/\A\d{1,15}(\.\d{1,4})?\z/'],
            'currency' => ['required', 'string', 'size:3'],
            'occurred_from' => ['required', 'string', 'date_format:Y-m-d'],
            'occurred_to' => ['required', 'string', 'date_format:Y-m-d'],
            'basis' => ['required', 'string', 'max:500', 'regex:/\S/u'],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'recognise' => ['sometimes', 'boolean'],
        ];
    }
}
