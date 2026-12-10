<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Support\Labour;

use App\Modules\Jobs\Support\Lifecycle\JobLifecycleRefusal;

/**
 * The stable refusal reasons of the Job labour cost Actions, beyond the lifecycle ones they reuse (JOB_NOT_FOUND, REQUEST_KEY_REUSED, COMMAND_CONFLICT, CONCURRENT_CHANGE,
 * LOCK_WAIT_TIMEOUT, INVALID_INPUT, REQUEST_KEY_REQUIRED from {@see JobLifecycleRefusal}). No refusal carries an amount or a count.
 */
final class JobLabourRefusal
{
    /** The Job is not ACTIVE or COMPLETED (not started yet, or already closed). */
    public const JOB_STATE = 'LABOUR_JOB_STATE';

    /** Recognition is refused while any hold on the Job is open; recording and correcting are not. */
    public const JOB_ON_HOLD = 'LABOUR_JOB_ON_HOLD';

    public const CURRENCY_UNSUPPORTED = 'LABOUR_CURRENCY_UNSUPPORTED';

    public const BASE_CURRENCY_MISSING = 'LABOUR_BASE_CURRENCY_MISSING';

    /** The source's latest revision is not the one the request was based on. */
    public const REVISION_STALE = 'LABOUR_REVISION_STALE';

    public const ALREADY_RECOGNISED = 'LABOUR_ALREADY_RECOGNISED';

    /** The source's void is recognised: it takes no further revision. */
    public const SOURCE_VOIDED = 'LABOUR_SOURCE_VOIDED';

    /** The named labour source is not one of this Job's. */
    public const SOURCE_NOT_FOUND = 'LABOUR_SOURCE_NOT_FOUND';
}
