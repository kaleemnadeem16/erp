<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Models;

use App\Models\Model;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Support\Carbon;

/**
 * The money a recognition puts on the Job's DEFAULT activity; supersedes the source's previous effective allocation. Never written for a void. History.
 *
 * @property int $id
 * @property int $job_id
 * @property int $source_id
 * @property int $recognition_id
 * @property int $activity_id
 * @property string $category
 * @property string $amount
 * @property int $currency_id
 * @property string $fx_rate
 * @property string $base_amount
 * @property int|null $supersedes_id
 * @property Carbon $recorded_at
 */
class JobLabourAllocation extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'job_labour_allocations';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
