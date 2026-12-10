<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Actions;

use App\Models\User;
use App\Modules\Jobs\Support\Labour\JobLabourIntent;
use App\Modules\Jobs\Support\Labour\JobLabourOperation;
use App\Modules\Jobs\Support\Labour\JobLabourOutcome;

/**
 * Appends a CORRECT (new amount, dates and basis) or VOID revision to one labour source, with a reason. Nothing is edited: the earlier effective value stands until the new
 * revision is recognised (here with `recognise`, or later). Needs `job.labour.correct`, plus `job.labour.amount.declare` for a CORRECT and `job.labour.recognise` to recognise;
 * all STAGED, so every caller is refused until they are activated.
 */
final class CorrectJobLabourCost
{
    public function __construct(private readonly JobLabourOperation $operation) {}

    /** @return list<string> */
    public static function duties(string $kind, bool $recognise): array
    {
        return ['job.labour.correct', ...($kind === 'CORRECT' ? ['job.labour.amount.declare'] : []), ...($recognise ? ['job.labour.recognise'] : [])];
    }

    /** @param  array{amount: string, currency: string, occurred_from: string, occurred_to: string, basis: string, source_reference: ?string}|null  $money  null for a VOID */
    public function execute(
        User $actor,
        int $jobId,
        int $sourceId,
        string $kind,
        string $reason,
        ?array $money,
        int $expectedRevisionNo,
        string $revisionFingerprint,
        string $requestKey,
        string $commandIdentity,
        bool $recognise = false,
    ): JobLabourOutcome {
        $intent = JobLabourIntent::correct($jobId, $commandIdentity, $sourceId, $kind, $reason, $money, $expectedRevisionNo, $revisionFingerprint, $recognise);

        return $this->operation->run($actor, self::duties($kind, $recognise), $intent, $requestKey);
    }
}
