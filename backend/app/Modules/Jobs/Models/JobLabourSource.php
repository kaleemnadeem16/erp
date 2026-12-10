<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Models;

use App\Models\Model;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Support\Carbon;

/**
 * A stable internal labour component of a Job (DIRECT_AMOUNT, LABOUR_INTERNAL, the DEFAULT activity). Its money lives in its revisions. History.
 *
 * @property int $id
 * @property int $job_id
 * @property int $activity_id
 * @property int $source_no
 * @property string $method
 * @property string $category
 * @property int $cost_event_id
 * @property int $created_by
 * @property Carbon $recorded_at
 */
class JobLabourSource extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'job_labour_sources';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
