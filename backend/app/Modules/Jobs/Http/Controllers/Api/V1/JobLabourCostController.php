<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Controllers\Api\V1;

use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Modules\Jobs\Actions\CorrectJobLabourCost;
use App\Modules\Jobs\Actions\RecogniseJobLabourCost;
use App\Modules\Jobs\Actions\RecordJobLabourCost;
use App\Modules\Jobs\Http\Requests\CorrectJobLabourCostRequest;
use App\Modules\Jobs\Http\Requests\ListJobLabourCostsRequest;
use App\Modules\Jobs\Http\Requests\RecogniseJobLabourCostRequest;
use App\Modules\Jobs\Http\Requests\RecordJobLabourCostRequest;
use App\Modules\Jobs\Http\Resources\JobLabourCostCommandResource;
use App\Modules\Jobs\Http\Resources\JobLabourCostResource;
use App\Modules\Jobs\Queries\ReadJobLabourCosts;
use App\Modules\Jobs\Support\Labour\JobLabourRefusal;
use App\Modules\Jobs\Support\Lifecycle\JobLifecycleRefusal;
use Closure;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class JobLabourCostController extends Controller
{
    #[Response(404, 'The Job was not found.', type: 'array{message:string}')]
    #[Response(200, 'Labour cost of the Job: recognised and pending kept apart, coverage unassessed.', type: 'array{data:JobLabourCostResource}')]
    public function jobsLabourCosts(ListJobLabourCostsRequest $request, int $job, ReadJobLabourCosts $query): JsonResponse
    {
        $data = $this->found(fn () => $query->read($request->user(), $job));

        return (new JobLabourCostResource($data))->response()->header('Cache-Control', 'private, no-store');
    }

    #[Response(404, 'The Job was not found.', type: 'array{message:string}')]
    #[Response(409, 'LOCK_WAIT_TIMEOUT: another operation held the records past the bounded wait; nothing was written, retry the same request.', type: 'array{message:string,reason_code:string,errors:array<string,list<string>>}')]
    #[Response(200, 'Safe command result, including retries.', type: 'array{data:JobLabourCostCommandResource}')]
    public function jobsRecordLabourCost(RecordJobLabourCostRequest $request, int $job, RecordJobLabourCost $action): JobLabourCostCommandResource
    {
        return new JobLabourCostCommandResource($this->found(fn () => $action->execute(
            actor: $request->user(), jobId: $job, amount: $request->string('amount')->toString(), currency: $request->string('currency')->toString(),
            occurredFrom: $request->string('occurred_from')->toString(), occurredTo: $request->string('occurred_to')->toString(), basis: $request->string('basis')->toString(),
            requestKey: $request->string('request_key')->toString(), commandIdentity: $request->string('command_identity')->toString(),
            sourceReference: $request->validated('source_reference'), recognise: $request->boolean('recognise'),
        )));
    }

    #[Response(404, 'The Job or labour cost entry was not found.', type: 'array{message:string}')]
    #[Response(409, 'LOCK_WAIT_TIMEOUT: another operation held the records past the bounded wait; nothing was written, retry the same request.', type: 'array{message:string,reason_code:string,errors:array<string,list<string>>}')]
    #[Response(200, 'Safe command result, including retries.', type: 'array{data:JobLabourCostCommandResource}')]
    public function jobsRecogniseLabourCost(RecogniseJobLabourCostRequest $request, int $job, int $source, RecogniseJobLabourCost $action): JobLabourCostCommandResource
    {
        return new JobLabourCostCommandResource($this->found(fn () => $action->execute(
            actor: $request->user(), jobId: $job, sourceId: $source, expectedRevisionNo: $request->integer('expected_revision_no'),
            revisionFingerprint: $request->string('revision_fingerprint')->toString(), requestKey: $request->string('request_key')->toString(),
            commandIdentity: $request->string('command_identity')->toString(),
        )));
    }

    #[Response(404, 'The Job or labour cost entry was not found.', type: 'array{message:string}')]
    #[Response(409, 'LOCK_WAIT_TIMEOUT: another operation held the records past the bounded wait; nothing was written, retry the same request.', type: 'array{message:string,reason_code:string,errors:array<string,list<string>>}')]
    #[Response(200, 'Safe command result, including retries.', type: 'array{data:JobLabourCostCommandResource}')]
    public function jobsCorrectLabourCost(CorrectJobLabourCostRequest $request, int $job, int $source, CorrectJobLabourCost $action): JobLabourCostCommandResource
    {
        $kind = $request->string('kind')->toString();

        return new JobLabourCostCommandResource($this->found(fn () => $action->execute(
            actor: $request->user(), jobId: $job, sourceId: $source, kind: $kind, reason: $request->string('reason')->toString(),
            money: $kind === 'VOID' ? null : [
                'amount' => $request->string('amount')->toString(), 'currency' => $request->string('currency')->toString(),
                'occurred_from' => $request->string('occurred_from')->toString(), 'occurred_to' => $request->string('occurred_to')->toString(),
                'basis' => $request->string('basis')->toString(), 'source_reference' => $request->validated('source_reference'),
            ],
            expectedRevisionNo: $request->integer('expected_revision_no'), revisionFingerprint: $request->string('revision_fingerprint')->toString(),
            requestKey: $request->string('request_key')->toString(), commandIdentity: $request->string('command_identity')->toString(), recognise: $request->boolean('recognise'),
        )));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function found(Closure $work): mixed
    {
        try {
            return $work();
        } catch (DomainInvariantException $exception) {
            if ($exception->reasonCode === 'JOB_NOT_FOUND') {
                throw new NotFoundHttpException('The Job was not found.');
            }
            if ($exception->reasonCode === JobLabourRefusal::SOURCE_NOT_FOUND) {
                throw new NotFoundHttpException('The labour cost entry was not found.');
            }
            if ($exception->reasonCode === JobLifecycleRefusal::LOCK_WAIT_TIMEOUT) {
                throw new HttpResponseException(response()->json(['message' => $exception->getMessage(), 'reason_code' => $exception->reasonCode,
                    'errors' => [($exception->field ?? 'id') => [$exception->getMessage()]]], 409));
            }
            throw $exception;
        }
    }
}
