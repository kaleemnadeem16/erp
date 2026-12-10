<?php

declare(strict_types=1);

namespace App\Modules\Purchasing;

use App\Modules\Approvals\Support\ApprovalSubjectRegistry;
use App\Modules\Imports\Support\ImportTargetRegistry;
use App\Modules\Numbering\Support\NumberingRegistry;
use App\Modules\Purchasing\Imports\OpenPurchaseOrderImportTarget;
use App\Modules\Purchasing\Models\GoodsReceipt;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Numbering\GoodsReceiptNumbering;
use App\Modules\Purchasing\Numbering\PurchaseOrderNumbering;
use App\Modules\Purchasing\Numbering\SupplierReturnNumbering;
use App\Modules\Purchasing\Support\JobSource\PurchasingJobSourceApplicability;
use App\Modules\Purchasing\Support\PermissionVocabulary;
use App\Modules\Purchasing\Support\PurchaseOrderApprovalSubject;
use App\Modules\Purchasing\Support\PurchaseOrderScopeAdapter;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use App\Support\CompanyLocks\ExistsProbe;
use App\Support\CompanyLocks\FinancialActivity;
use App\Support\JobSource\JobSourceFamilies;
use App\Support\PermissionRegistry;
use App\Support\Scope\ResourceScopeAdapters;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PurchasingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Supplier service acceptance duties ship STAGED (ADR 0149): registers nothing until a separately authorised release marks one ACTIVE.
        $this->app->singleton(ServiceAcceptanceDutyManifest::class);

        $this->app->afterResolving(ResourceScopeAdapters::class, static function (ResourceScopeAdapters $adapters): void {
            $adapters->register(PurchaseOrderScopeAdapter::RESOURCE, new PurchaseOrderScopeAdapter);
        });

        $this->app->afterResolving(JobSourceFamilies::class, static function (JobSourceFamilies $families): void {
            $families->register(new PurchasingJobSourceApplicability);
        });

        $this->app->afterResolving(ImportTargetRegistry::class, static function (ImportTargetRegistry $registry): void {
            $registry->register(new OpenPurchaseOrderImportTarget);
        });

        $this->app->afterResolving(ApprovalSubjectRegistry::class, static function (ApprovalSubjectRegistry $registry): void {
            $registry->register(new PurchaseOrderApprovalSubject);
        });

        // Purchase orders and goods receipts are numbered by the central framework (ADR 0079); this is all they declare.
        $this->app->afterResolving(NumberingRegistry::class, static function (NumberingRegistry $registry): void {
            $registry->register(new PurchaseOrderNumbering);
            $registry->register(new GoodsReceiptNumbering);
            $registry->register(new SupplierReturnNumbering);
        });

        // Purchase orders and receipts pin base-currency amounts when they are saved, so they lock the company's base currency.
        $this->app->afterResolving(FinancialActivity::class, static function (FinancialActivity $activity): void {
            $activity->register(new ExistsProbe('purchase orders', fn (): bool => PurchaseOrder::query()->exists()));
            $activity->register(new ExistsProbe('goods receipts', fn (): bool => GoodsReceipt::query()->exists()));
        });

        $this->app->afterResolving(PermissionRegistry::class, static function (PermissionRegistry $registry): void {
            $registry->registerVocabulary('purchasing', PermissionVocabulary::all());
            app(ServiceAcceptanceDutyManifest::class)->registerWith($registry);
        });
    }

    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/routes.php');
    }
}
