<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Queries;

use App\Models\User;
use App\Modules\Jobs\Support\JobAccess;
use App\Modules\Jobs\Support\JobsException;
use App\Support\CompanyContext;
use App\Support\Scope\CompanyAccessFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The labour cost of one Job, for exact ACTIVE job.cost.view / ALL (STAGED, so every real caller is refused). Read under the company access fence in ONE SQL statement, so
 * the entries, their history and the cost generation are one snapshot. `known_actual` sums each entry's latest recognised revision (nothing for a void);
 * `pending_subtotal` sums the unrecognised latest amounts. They are never added together, and both are null (not zero) when there is nothing to add. Coverage is always
 * UNASSESSED. Money stays decimal text. Missing and foreign Jobs share JOB_NOT_FOUND.
 */
final class ReadJobLabourCosts
{
    /** @return array<string, mixed> */
    public function read(?User $actor, int $jobId): array
    {
        JobAccess::require($actor, 'job.cost.view', 'read Job costs');

        return DB::transaction(function () use ($actor, $jobId): array {
            app(CompanyAccessFence::class)->lock();
            JobAccess::require($actor, 'job.cost.view', 'read Job costs');

            $row = DB::selectOne(<<<'SQL'
                select j.id, cur.code as currency,
                    coalesce((select max(e.cost_sequence) from job_cost_events e where e.company_id = j.company_id and e.job_id = j.id), 0) as cost_sequence,
                    (select coalesce(jsonb_agg(jsonb_build_object(
                            'source_id', s.id, 'source_no', s.source_no, 'revision_no', r.revision_no, 'fingerprint', r.fingerprint, 'kind', r.kind,
                            'amount', r.base_amount::text, 'occurred_from', r.occurred_from, 'occurred_to', r.occurred_to, 'basis', r.basis,
                            'source_reference', r.source_reference, 'reason', r.reason, 'recorded_at', r.recorded_at, 'recorded_by', declarer.name,
                            'recognised_at', g.recorded_at, 'recognised_by', recogniser.name, 'adjustment', a.delta_base_amount::text
                        ) order by s.source_no, r.revision_no), '[]'::jsonb)
                     from job_labour_sources s
                     join job_labour_revisions r on r.company_id = s.company_id and r.job_id = s.job_id and r.source_id = s.id
                     left join job_labour_recognitions g on g.company_id = r.company_id and g.revision_id = r.id
                     left join job_labour_adjustments a on a.company_id = g.company_id and a.recognition_id = g.id
                     left join users declarer on declarer.company_id = r.company_id and declarer.id = r.declared_by
                     left join users recogniser on recogniser.company_id = g.company_id and recogniser.id = g.actor_id
                     where s.company_id = j.company_id and s.job_id = j.id) as revisions
                from service_jobs j
                join companies c on c.id = j.company_id
                left join currencies cur on cur.id = c.base_currency_id
                where j.company_id = ? and j.id = ?
                SQL, [app(CompanyContext::class)->id(), $jobId]) ?? throw new JobsException('The Job was not found.', 'job_id', 'JOB_NOT_FOUND');

            return $this->project((int) $row->id, $row->currency, (int) $row->cost_sequence, json_decode($row->revisions, true, 512, JSON_THROW_ON_ERROR));
        });
    }

    /**
     * @param  list<array<string, mixed>>  $revisions  ordered by source and revision number
     * @return array<string, mixed>
     */
    private function project(int $jobId, ?string $currency, int $costSequence, array $revisions): array
    {
        $sources = [];
        foreach ($revisions as $revision) {
            $sources[$revision['source_id']][] = $revision;
        }

        $known = null;
        $pending = null;
        $pendingCount = 0;
        $entries = [];
        foreach ($sources as $sourceId => $history) {
            $latest = $history[count($history) - 1];
            $recognised = array_values(array_filter($history, fn (array $r): bool => $r['recognised_at'] !== null));
            $effective = $recognised === [] ? null : $recognised[count($recognised) - 1];
            if ($effective !== null && $effective['kind'] === 'VOID') {
                $effective = null;
            }
            $open = $latest['recognised_at'] === null;
            $status = match (true) {
                ! $open => $latest['kind'] === 'VOID' ? 'VOIDED' : 'RECOGNISED',
                $latest['kind'] === 'VOID' => 'VOID_PENDING',
                $effective !== null => 'CORRECTION_PENDING',
                default => 'PENDING',
            };
            if ($effective !== null) {
                $known = bcadd($known ?? '0', $effective['amount'], 4);
            }
            if ($open) {
                $pendingCount++;
                if ($latest['kind'] !== 'VOID') {
                    $pending = bcadd($pending ?? '0', $latest['amount'], 4);
                }
            }
            $dated = array_values(array_filter($history, fn (array $r): bool => $r['occurred_from'] !== null));
            $entries[] = [
                'sort' => [$dated[count($dated) - 1]['occurred_from'], $history[0]['source_no']],
                'id' => (int) $sourceId,
                'source_no' => (int) $history[0]['source_no'],
                'status' => $status,
                'effective_amount' => $effective['amount'] ?? null,
                'effective_revision_no' => $effective === null ? null : (int) $effective['revision_no'],
                'revisions' => array_map(fn (array $r): array => [
                    'revision_no' => (int) $r['revision_no'], 'fingerprint' => $r['fingerprint'], 'kind' => $r['kind'], 'amount' => $r['amount'],
                    'occurred_from' => $r['occurred_from'], 'occurred_to' => $r['occurred_to'], 'basis' => $r['basis'], 'source_reference' => $r['source_reference'],
                    'reason' => $r['reason'], 'recorded_at' => $this->time($r['recorded_at']), 'recorded_by' => $r['recorded_by'],
                    'recognised_at' => $this->time($r['recognised_at']), 'recognised_by' => $r['recognised_by'], 'adjustment' => $r['adjustment'],
                ], $history),
            ];
        }
        usort($entries, fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return [
            'job_id' => $jobId, 'currency' => $currency, 'cost_sequence' => $costSequence, 'coverage' => 'UNASSESSED',
            'known_actual' => $known, 'pending_subtotal' => $pending, 'pending_count' => $pendingCount,
            'entries' => array_map(fn (array $entry): array => array_diff_key($entry, ['sort' => true]), $entries),
        ];
    }

    private function time(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toISOString();
    }
}
