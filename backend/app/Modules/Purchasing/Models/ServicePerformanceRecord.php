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
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One recorded performed/chargeable portion of one service purchase-order line (ADR 0149). Immutable: corrections are decisions, never edits.
 *
 * @property int $id
 * @property int $company_id
 * @property int $purchase_order_id
 * @property int $purchase_order_line_id
 * @property string $performed_qty
 * @property CarbonImmutable $performed_from
 * @property CarbonImmutable|null $performed_to
 * @property string|null $supplier_reference
 * @property string|null $note
 * @property int $recorded_by
 * @property CarbonImmutable $recorded_at
 * @property string $request_key
 * @property string $payload_hash
 * @property-read PurchaseOrderLine $purchaseOrderLine
 * @property-read User $recorder
 */
class ServicePerformanceRecord extends Model
{
    use BelongsToCompany;
    use GuardsRelatedCompanyScope;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new DomainInvariantException('Service performance records are immutable; record a correcting decision instead.', 'id');
        });
        static::deleting(function (): void {
            throw new DomainInvariantException('Service performance records cannot be deleted.', 'id');
        });
    }

    /** @return array<string, class-string<\Illuminate\Database\Eloquent\Model>> */
    protected static function companyScopedForeignKeys(): array
    {
        return ['purchase_order_id' => PurchaseOrder::class, 'purchase_order_line_id' => PurchaseOrderLine::class, 'recorded_by' => User::class];
    }

    protected function casts(): array
    {
        return [
            'performed_qty' => 'decimal:4',
            'performed_from' => 'immutable_date',
            'performed_to' => 'immutable_date',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return HasMany<ServiceAcceptanceDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(ServiceAcceptanceDecision::class, 'performance_record_id')->orderBy('id');
    }
}
