<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Models;

use App\Exceptions\DomainInvariantException;
use App\Models\Model;
use App\Models\User;
use App\Support\Concerns\BelongsToCompany;
use App\Support\Concerns\GuardsRelatedCompanyScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How one performance record's whole quantity splits into accepted / disputed / rejected (ADR 0149). Immutable; a correction is a new decision superseding the
 * current head, so each record's decisions form one linear chain and the effective decision is the one nothing supersedes.
 *
 * @property int $id
 * @property int $company_id
 * @property int $performance_record_id
 * @property int $purchase_order_line_id
 * @property string $performed_qty
 * @property int|null $supersedes_decision_id
 * @property string $accepted_qty
 * @property string $disputed_qty
 * @property string $rejected_qty
 * @property string|null $reason
 * @property int $decided_by
 * @property CarbonImmutable $decided_at
 * @property string $request_key
 * @property string $payload_hash
 * @property-read ServicePerformanceRecord $performanceRecord
 * @property-read User $decider
 */
class ServiceAcceptanceDecision extends Model
{
    use BelongsToCompany;
    use GuardsRelatedCompanyScope;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new DomainInvariantException('Service acceptance decisions are immutable; record a correcting decision instead.', 'id');
        });
        static::deleting(function (): void {
            throw new DomainInvariantException('Service acceptance decisions cannot be deleted.', 'id');
        });
    }

    /** @return array<string, class-string<\Illuminate\Database\Eloquent\Model>> */
    protected static function companyScopedForeignKeys(): array
    {
        return ['performance_record_id' => ServicePerformanceRecord::class, 'purchase_order_line_id' => PurchaseOrderLine::class, 'decided_by' => User::class];
    }

    protected function casts(): array
    {
        return [
            'performed_qty' => 'decimal:4', 'accepted_qty' => 'decimal:4', 'disputed_qty' => 'decimal:4', 'rejected_qty' => 'decimal:4',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ServicePerformanceRecord, $this> */
    public function performanceRecord(): BelongsTo
    {
        return $this->belongsTo(ServicePerformanceRecord::class, 'performance_record_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
