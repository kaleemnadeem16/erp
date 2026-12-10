<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Models;

use App\Models\Model;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Support\Carbon;

/**
 * The signed base-currency difference a recognition makes against the value it replaces. It explains the change and is never added to the total. History.
 *
 * @property int $id
 * @property int $job_id
 * @property int $source_id
 * @property int $recognition_id
 * @property int $from_allocation_id
 * @property int|null $to_allocation_id
 * @property string $delta_base_amount
 * @property Carbon $recorded_at
 */
class JobLabourAdjustment extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'job_labour_adjustments';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
