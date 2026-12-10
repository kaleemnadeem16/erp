<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Actions;

use App\Models\User;
use App\Modules\Jobs\Support\Labour\JobLabourIntent;
use App\Modules\Jobs\Support\Labour\JobLabourOperation;
use App\Modules\Jobs\Support\Labour\JobLabourOutcome;

/**
 * Recognises the exact latest revision of one labour source (named by its number and fingerprint) as a real Job cost: its allocation supersedes the previous effective value
 * and the signed difference is kept. Refused while any hold is open. No separate approval: the `job.labour.recognise` duty is the control (STAGED, so every caller is refused
 * until it is activated).
 */
final class RecogniseJobLabourCost
{
    public function __construct(private readonly JobLabourOperation $operation) {}

    /** @return list<string> */
    public static function duties(): array
    {
        return ['job.labour.recognise'];
    }

    public function execute(User $actor, int $jobId, int $sourceId, int $expectedRevisionNo, string $revisionFingerprint, string $requestKey, string $commandIdentity): JobLabourOutcome
    {
        $intent = JobLabourIntent::recognise($jobId, $commandIdentity, $sourceId, $expectedRevisionNo, $revisionFingerprint);

        return $this->operation->run($actor, self::duties(), $intent, $requestKey);
    }
}
