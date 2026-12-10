<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Support\JobAccess;
use Dedoc\Scramble\Attributes\IgnoreParam;

#[IgnoreParam('include', in: 'query')]
final class ListJobLabourCostsRequest extends ShowJobRequest
{
    public function authorize(): bool
    {
        return JobAccess::may($this->user(), 'job.cost.view');
    }
}
