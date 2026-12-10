<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Support\ServiceAcceptance;

use App\Models\User;
use App\Modules\Administration\Support\MemberStatus;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Support\PurchaseOrderAccess;
use App\Support\CompanyContext;
use App\Support\Scope\DecisionActor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The one question every supplier service acceptance surface asks (ADR 0149): may this person use this duty, now, here?
 *
 *  - The duty must be ACTIVE in {@see ServiceAcceptanceDutyManifest}. Today every duty is STAGED, so everyone is refused, whatever rows or mandates exist.
 *  - The actor is read again in the active company and must be an ACTIVE member holding exactly that duty.
 *  - Which orders it reaches is purchase-order record scope (ADR 0192) judged under that exact duty; out of reach is absent (404).
 */
final class ServiceAcceptanceAccess
{
    public const READ_DUTIES = [ServiceAcceptanceDutyManifest::VIEW, ServiceAcceptanceDutyManifest::RECORD, ServiceAcceptanceDutyManifest::DECIDE];

    /** @phpstan-impure reads the member and the permissions from the database on every call */
    public static function may(?User $user, string $duty): bool
    {
        if ($user === null || ! app(ServiceAcceptanceDutyManifest::class)->isActive($duty)) {
            return false;
        }
        $current = User::query()->where('company_id', app(CompanyContext::class)->id())->whereKey($user->id)->first();

        return $current !== null && $current->status === MemberStatus::Active && $current->can($duty);
    }

    /** @phpstan-impure */
    public static function mayAny(?User $user, string ...$duties): bool
    {
        foreach ($duties as $duty) {
            if (self::may($user, $duty)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Action boundary, inside the caller's transaction: the company access fence first, then the stored actor afresh, then the duty. Returns the fresh actor.
     *
     * @throws AuthorizationException
     */
    public static function requireInTransaction(User $held, string $duty, string $doing): User
    {
        $fresh = DecisionActor::fresh($held, $doing);
        if (! app(ServiceAcceptanceDutyManifest::class)->isActive($duty) || ! $fresh->can($duty)) {
            throw new AuthorizationException("You are not permitted to {$doing}.");
        }

        return $fresh;
    }

    /** Read entry: the order must be reachable under at least one held, active acceptance duty, each judged by its own reach; else 404. */
    public static function requireReadableOrder(User $user, PurchaseOrder $order): void
    {
        foreach (self::READ_DUTIES as $duty) {
            if (self::may($user, $duty) && PurchaseOrderAccess::make()->scopeForDuty(PurchaseOrder::query(), $user, $duty)->whereKey($order->id)->exists()) {
                return;
            }
        }
        throw (new ModelNotFoundException)->setModel(PurchaseOrder::class, [$order->id]);
    }
}
