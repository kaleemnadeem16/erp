<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Support;

use App\Modules\Administration\Models\AccessScopeLimit;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceAccess;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use App\Support\CompanyContext;
use App\Support\Scope\RecordScope;
use App\Support\Scope\ResolvedScope;
use App\Support\Scope\ResourceScopeAdapter;
use Illuminate\Database\Eloquent\Builder;

/**
 * Exact-duty purchase-order scope (Q26, ADR 0192). Declares which duties an administrator may limit, and turns a resolved scope into a query predicate.
 *
 *  - OWN        = the order's immutable creator (`created_by`) is the actor. It is NOT "owner" in the Sales sense and does not include the assigned buyer.
 *  - ASSIGNED   = the order's `buyer_user_id` is the actor. It is its own scope: it does not include orders the actor merely created, and naming someone buyer gives them no capability.
 *  - MY_UNITS   = the order's ship-to warehouse belongs to one of the actor's active organisation units (or their descendants).
 *  - ALL        = no limit; every existing grant stays this until an administrator sets a limit.
 *  - OWN_OR_DELEGATED is a Sales concept (named delegation) and is unsupported here: it fails closed.
 *
 * An order with no creator, buyer or ship-to (history older than ADR 0191) matches no limited path, so a limited person never reaches it
 * and an unrestricted person always does. No identity is ever inferred for it.
 */
final class PurchaseOrderScopeAdapter implements ResourceScopeAdapter
{
    public const RESOURCE = 'purchase_order';

    /** Duties an administrator may limit. Field/approval duties are deliberately absent: they never confer record reach. */
    public const LIMITABLE = [
        'purchasing.purchase-order.view',
        'purchasing.purchase-order.create',
        'purchasing.purchase-order.submit',
        'purchasing.purchase-order.issue',
        'purchasing.purchase-order.cancel',
        'purchasing.purchase-order.short-close',
        // A field permission, not a record duty: listed only so a limited buyer's role may also carry it (it never widens reach).
        'purchasing.commercial-cost.view',
    ];

    public function supports(string $duty, string $scope): bool
    {
        // Supplier service acceptance duties (ADR 0149) reach orders through this same scope, but only once their manifest marks them ACTIVE: a STAGED duty
        // reaches nothing and cannot be given a limit.
        $limitable = in_array($duty, self::LIMITABLE, true)
            || (in_array($duty, ServiceAcceptanceAccess::READ_DUTIES, true) && app(ServiceAcceptanceDutyManifest::class)->isActive($duty));

        return $limitable && in_array($scope, ['ALL', AccessScopeLimit::OWN, AccessScopeLimit::ASSIGNED, AccessScopeLimit::MY_UNITS], true);
    }

    /**
     * @param  Builder<PurchaseOrder>  $query
     * @return Builder<PurchaseOrder>
     */
    public function apply(Builder $query, ResolvedScope $scope, int $actorId): Builder
    {
        $query->where('purchase_orders.company_id', app(CompanyContext::class)->id());
        if ($scope->isAll()) {
            return $query;
        }
        $warehouses = app(RecordScope::class)->resourceIds($scope, 'warehouse') ?? [];
        if (! $scope->ownsRecords() && ! $scope->allowsAssigned() && $warehouses === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $paths) use ($scope, $actorId, $warehouses): void {
            if ($scope->ownsRecords()) {
                $paths->where('purchase_orders.created_by', $actorId);
            }
            if ($scope->allowsAssigned()) {
                $paths->orWhere('purchase_orders.buyer_user_id', $actorId);
            }
            if ($warehouses !== []) {
                $paths->orWhereIn('purchase_orders.ship_to_warehouse_id', $warehouses);
            }
        });
    }

    /** Would this order, as it now stands, still be reachable? Used before saving a create or an edit, so nobody files or moves an order out of their own sight. */
    public function reaches(ResolvedScope $scope, int $actorId, ?int $createdBy, ?int $shipToWarehouseId, ?int $buyerUserId): bool
    {
        return PurchaseOrderReach::of($scope, $actorId)->includes($createdBy, $shipToWarehouseId, $buyerUserId);
    }
}
