<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Support\Lifecycle;

use App\Exceptions\DomainInvariantException;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * The stable internal refusal reasons of the Job lifecycle Actions. A Job that is absent, in another company or not reachable gives the one JOB_NOT_FOUND, saying
 * nothing about whether it exists elsewhere. No HTTP status contract is defined here: there is no route.
 */
final class JobLifecycleRefusal
{
    public const JOB_NOT_FOUND = 'JOB_NOT_FOUND';

    public const REQUEST_KEY_REQUIRED = 'REQUEST_KEY_REQUIRED';

    public const REQUEST_KEY_REUSED = 'REQUEST_KEY_REUSED';

    public const COMMAND_CONFLICT = 'COMMAND_CONFLICT';

    public const INVALID_INPUT = 'INVALID_INPUT';

    public const JOB_STATE_NOT_ALLOWED = 'JOB_STATE_NOT_ALLOWED';

    public const STALE_GENERATION = 'STALE_GENERATION';

    public const STALE_VERSION_VECTOR = 'STALE_VERSION_VECTOR';

    public const STALE_SOURCE_CONTEXT = 'STALE_SOURCE_CONTEXT';

    public const JOB_HELD = 'JOB_HELD';

    public const RESPONSIBILITY_REQUIRED = 'RESPONSIBILITY_REQUIRED';

    public const ASSIGNEE_NOT_ELIGIBLE = 'ASSIGNEE_NOT_ELIGIBLE';

    public const HOLD_NOT_FOUND = 'HOLD_NOT_FOUND';

    public const HOLD_ALREADY_RESOLVED = 'HOLD_ALREADY_RESOLVED';

    public const SOURCE_CONTEXT_UNAVAILABLE = 'SOURCE_CONTEXT_UNAVAILABLE';

    public const NOT_READY_TO_START = 'NOT_READY_TO_START';

    public const CONCURRENT_CHANGE = 'CONCURRENT_CHANGE';

    public const NOT_READY_TO_COMPLETE = 'NOT_READY_TO_COMPLETE';

    public const CLOSEOUT_ASSESSMENT_REQUIRED = 'CLOSEOUT_ASSESSMENT_REQUIRED';

    public const CLOSEOUT_BLOCKED = 'CLOSEOUT_BLOCKED';

    /**
     * A bounded lock wait expired (SQLSTATE 55P03: the company access fence sets a transaction-local `lock_timeout` that every later wait in the command inherits) because
     * another operation held the records. The whole transaction was rolled back, nothing was written; the same request may be retried. The API answers 409.
     */
    public const LOCK_WAIT_TIMEOUT = 'LOCK_WAIT_TIMEOUT';

    public static function make(string $code, string $message, ?string $field = null): DomainInvariantException
    {
        return new DomainInvariantException($message, $field, $code);
    }

    /** The LOCK_WAIT_TIMEOUT refusal for a lock-wait timeout, or null for any other failure. Never retried in place: a retry would wait beyond the fence's bound. */
    public static function forLockWaitTimeout(Throwable $e): ?DomainInvariantException
    {
        if (! $e instanceof QueryException || (string) ($e->errorInfo[0] ?? '') !== '55P03') {
            return null;
        }

        return self::make(self::LOCK_WAIT_TIMEOUT, 'Another operation is changing these records; nothing was changed. Retry the request in a moment.', 'job_id');
    }
}
