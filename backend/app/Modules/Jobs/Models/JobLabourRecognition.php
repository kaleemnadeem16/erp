<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Models;

use App\Models\Model;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Support\Carbon;

/**
 * Recognises one exact labour revision (the latest, by fingerprint) as a real Job cost. No approval step: approval_mode is NONE. History.
 *
 * @property int $id
 * @property int $job_id
 * @property int $source_id
 * @property int $revision_id
 * @property string $revision_fingerprint
 * @property string $approval_mode
 * @property int $cost_event_id
 * @property int $actor_id
 * @property Carbon $recorded_at
 */
class JobLabourRecognition extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'job_labour_recognitions';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
