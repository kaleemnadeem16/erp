<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Actions\CorrectJobLabourCost;

final class CorrectJobLabourCostRequest extends JobLabourCostRequest
{
    protected function duties(): array
    {
        // Anything but an explicit VOID is judged as a CORRECT, the stricter of the two.
        return CorrectJobLabourCost::duties($this->input('kind') === 'VOID' ? 'VOID' : 'CORRECT', $this->boolean('recognise'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $money = ['required_if:kind,CORRECT', 'prohibited_if:kind,VOID', 'string'];

        return $this->commandRules() + $this->expectedRules() + [
            'kind' => ['required', 'string', 'in:CORRECT,VOID'],
            'reason' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
            'amount' => [...$money, 'regex:/\A\d{1,15}(\.\d{1,4})?\z/'],
            'currency' => [...$money, 'size:3'],
            'occurred_from' => [...$money, 'date_format:Y-m-d'],
            'occurred_to' => [...$money, 'date_format:Y-m-d'],
            'basis' => [...$money, 'max:500', 'regex:/\S/u'],
            'source_reference' => ['sometimes', 'nullable', 'prohibited_if:kind,VOID', 'string', 'max:120'],
            'recognise' => ['sometimes', 'boolean'],
        ];
    }
}
