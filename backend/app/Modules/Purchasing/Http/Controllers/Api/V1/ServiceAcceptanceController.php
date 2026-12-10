<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Http\Controllers\Api\V1;

use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Modules\Purchasing\Actions\DecideServiceAcceptance;
use App\Modules\Purchasing\Actions\ReadServiceAcceptance;
use App\Modules\Purchasing\Actions\RecordServicePerformance;
use App\Modules\Purchasing\Http\Requests\ServiceAcceptance\DecideServiceAcceptanceRequest;
use App\Modules\Purchasing\Http\Requests\ServiceAcceptance\RecordServicePerformanceRequest;
use App\Modules\Purchasing\Http\Requests\ServiceAcceptance\ShowServiceAcceptanceRequest;
use App\Modules\Purchasing\Http\Resources\ServiceAcceptanceDecisionResource;
use App\Modules\Purchasing\Http\Resources\ServiceAcceptanceResource;
use App\Modules\Purchasing\Http\Resources\ServicePerformanceRecordResource;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Support\PurchaseOrderAccess;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use Closure;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * Supplier service acceptance on a purchase order (ADR 0149): read where its service lines stand, record a performed portion, accept / dispute / reject it or
 * correct a decision. Every duty is STAGED, so today every caller is refused. No price, amount or stock effect.
 */
class ServiceAcceptanceController extends Controller
{
    /** Where the order's service lines stand. Needs any active service acceptance duty that reaches the order. */
    #[Response(404, 'The order does not exist or is not visible to the caller; the answer never says which.', type: 'array{message: string}')]
    public function show(ShowServiceAcceptanceRequest $request, PurchaseOrder $purchaseOrder, ReadServiceAcceptance $read): ServiceAcceptanceResource
    {
        return new ServiceAcceptanceResource($read($request->user(), $purchaseOrder));
    }

    /** Records how much of a service line the supplier performed. */
    #[Response(201, 'The performance was recorded.', type: 'array{data: ServicePerformanceRecordResource}')]
    #[Response(200, 'An exact retry: the original record.', type: 'array{data: ServicePerformanceRecordResource}')]
    #[Response(404, 'The order or line does not exist or is not visible to the caller.', type: 'array{message: string}')]
    #[Response(409, 'The request_key was already used for a different request (reason_code REQUEST_KEY_REUSED).', type: 'array{message: string, reason_code: string, errors: array<string, list<string>>}')]
    public function record(RecordServicePerformanceRequest $request, PurchaseOrder $purchaseOrder, int $line, RecordServicePerformance $action): JsonResponse
    {
        PurchaseOrderAccess::make()->requireDuty($request->user(), $purchaseOrder, ServiceAcceptanceDutyManifest::RECORD);
        $out = $this->conflicts(fn (): array => $action($request->user(), $purchaseOrder->id, $line, $request->only(['performed_qty', 'performed_from', 'performed_to', 'supplier_reference', 'note', 'request_key'])));

        return (new ServicePerformanceRecordResource($out['record']))->response()->setStatusCode($out['replayed'] ? 200 : 201);
    }

    /** Accepts, disputes or rejects one record's whole quantity, or corrects its current decision (`expected_head_decision_id`). */
    #[Response(201, 'The decision was recorded.', type: 'array{data: ServiceAcceptanceDecisionResource}')]
    #[Response(200, 'An exact retry: the original decision.', type: 'array{data: ServiceAcceptanceDecisionResource}')]
    #[Response(404, 'The order or record does not exist or is not visible to the caller.', type: 'array{message: string}')]
    #[Response(409, 'The record was decided since the caller looked (STALE_DECISION) or the request_key was used for a different request (REQUEST_KEY_REUSED).', type: 'array{message: string, reason_code: string, errors: array<string, list<string>>}')]
    public function decide(DecideServiceAcceptanceRequest $request, PurchaseOrder $purchaseOrder, int $record, DecideServiceAcceptance $action): JsonResponse
    {
        PurchaseOrderAccess::make()->requireDuty($request->user(), $purchaseOrder, ServiceAcceptanceDutyManifest::DECIDE);
        $input = $request->only(['accepted_qty', 'disputed_qty', 'rejected_qty', 'reason', 'request_key']);
        $input['expected_head_decision_id'] = $request->input('expected_head_decision_id') === null ? null : $request->integer('expected_head_decision_id');
        $out = $this->conflicts(fn (): array => $action($request->user(), $purchaseOrder->id, $record, $input));

        return (new ServiceAcceptanceDecisionResource($out['decision']))->response()->setStatusCode($out['replayed'] ? 200 : 201);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function conflicts(Closure $call): mixed
    {
        try {
            return $call();
        } catch (DomainInvariantException $e) {
            if (in_array($e->reasonCode, ['REQUEST_KEY_REUSED', 'STALE_DECISION'], true)) {
                throw new HttpResponseException(response()->json(['message' => $e->getMessage(), 'reason_code' => $e->reasonCode, 'errors' => [($e->field ?? 'id') => [$e->getMessage()]]], 409));
            }
            throw $e;
        }
    }
}
