<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Actions\RecogniseJobLabourCost;

final class RecogniseJobLabourCostRequest extends JobLabourCostRequest
{
    protected function duties(): array
    {
        return RecogniseJobLabourCost::duties();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->commandRules() + $this->expectedRules();
    }
}
