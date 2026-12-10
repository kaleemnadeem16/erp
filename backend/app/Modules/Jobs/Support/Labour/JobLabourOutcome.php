<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Support\Labour;

/** What a labour command reports: safe references to the cost event and the rows it wrote. No amount, total, hash or payload. */
final readonly class JobLabourOutcome
{
    public function __construct(
        public int $jobId,
        public int $costEventId,
        public int $costSequence,
        public string $operation,
        public int $sourceId,
        public int $revisionId,
        public int $revisionNo,
        public ?int $recognitionId,
        public bool $replayed,
    ) {}
}
