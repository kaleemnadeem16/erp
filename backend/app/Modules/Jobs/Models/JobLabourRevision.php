<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Models;

use App\Models\Model;
use App\Support\Concerns\BelongsToCompany;
use Illuminate\Support\Carbon;

/**
 * One append-only version of a labour source: RECORD (revision 1), CORRECT or VOID. A VOID carries no money or dates. History.
 *
 * @property int $id
 * @property int $job_id
 * @property int $source_id
 * @property int $revision_no
 * @property int|null $predecessor_id
 * @property string $kind
 * @property string|null $amount
 * @property int|null $currency_id
 * @property string|null $fx_rate
 * @property string|null $base_amount
 * @property string|null $occurred_from
 * @property string|null $occurred_to
 * @property string|null $occurrence_precision
 * @property string|null $basis
 * @property string|null $source_reference
 * @property string|null $reason
 * @property string $fingerprint
 * @property int $cost_event_id
 * @property int $declared_by
 * @property Carbon $recorded_at
 */
class JobLabourRevision extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $table = 'job_labour_revisions';

    protected $guarded = ['id'];

    protected $casts = ['recorded_at' => 'datetime'];
}
