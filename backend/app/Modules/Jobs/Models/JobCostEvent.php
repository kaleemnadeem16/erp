<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Models;

use App\Models\Model;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Support\Carbon;

/**
 * One entry in a Job's own cost history (separate from the lifecycle events, so recording cost never advances the Job generation). `cost_sequence` is the Job's cost generation. History.
 *
 * @property int $id
 * @property int $job_id
 * @property int $cost_sequence
 * @property string $operation
 * @property int $source_id
 * @property int $actor_id
 * @property string $command_identity
 * @property string $semantic_intent_hash
 * @property Carbon $recorded_at
 */
class JobCostEvent extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'job_cost_events';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
