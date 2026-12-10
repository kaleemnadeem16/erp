<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Actions;

use App\Models\User;
use App\Modules\Jobs\Support\Labour\JobLabourIntent;
use App\Modules\Jobs\Support\Labour\JobLabourOperation;
use App\Modules\Jobs\Support\Labour\JobLabourOutcome;

/**
 * Records the internal direct labour cost of a started (ACTIVE or COMPLETED) Job as an amount in the company base currency, with the dates and the basis: a new labour
 * source and its first revision, pending until recognised. With `recognise` the same commit also recognises it. Allowed during a hold (truth capture). Needs
 * `job.labour.record` AND `job.labour.amount.declare` (plus `job.labour.recognise` to recognise), each STAGED, so every caller is refused until they are activated.
 */
final class RecordJobLabourCost
{
    public function __construct(private readonly JobLabourOperation $operation) {}

    /** @return list<string> */
    public static function duties(bool $recognise): array
    {
        return ['job.labour.record', 'job.labour.amount.declare', ...($recognise ? ['job.labour.recognise'] : [])];
    }

    public function execute(
        User $actor,
        int $jobId,
        string $amount,
        string $currency,
        string $occurredFrom,
        string $occurredTo,
        string $basis,
        string $requestKey,
        string $commandIdentity,
        ?string $sourceReference = null,
        bool $recognise = false,
    ): JobLabourOutcome {
        $intent = JobLabourIntent::record($jobId, $commandIdentity, $amount, $currency, $occurredFrom, $occurredTo, $basis, $sourceReference, $recognise);

        return $this->operation->run($actor, self::duties($recognise), $intent, $requestKey);
    }
}
