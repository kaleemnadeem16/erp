<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Models;

use App\Models\Model;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Support\Carbon;

/**
 * Records that an actor's request key produced a cost event, so a retry replays it. Safe references only. History.
 *
 * @property int $id
 * @property int $job_id
 * @property int $actor_id
 * @property string $request_key
 * @property string $operation
 * @property string $intent_hash
 * @property int $cost_event_id
 * @property int $contract_version
 * @property Carbon $recorded_at
 */
class JobLabourReceipt extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'job_labour_receipts';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
