<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Support\Labour;

use App\Modules\Jobs\Support\Lifecycle\JobLifecycleRefusal;
use DateTimeImmutable;

/**
 * The canonical, versioned intent of one labour command (contract v1). The SEMANTIC hash names the business effect — operation, Job, command identity and the normalised
 * inputs (amount at 4 dp, currency code, dates, basis, reference, kind, reason, expected revision and fingerprint) — and excludes the request key, the actor and server
 * time, so the same command is recognised through a fresh key or another actor. The REQUEST hash adds the actor and key. Inputs are validated and normalised here, so
 * every Action refuses malformed input before it touches the database.
 */
final readonly class JobLabourIntent
{
    public const CONTRACT_VERSION = 1;

    /** @param  array<string, mixed>  $targets  normalised inputs */
    private function __construct(public string $operation, public int $jobId, public string $commandIdentity, public array $targets) {}

    /** RECORD: a new source and its first revision; `recognise` also recognises it in the same commit. */
    public static function record(int $jobId, string $commandIdentity, string $amount, string $currency, string $from, string $to, string $basis, ?string $reference, bool $recognise): self
    {
        return new self($recognise ? 'RECORD_RECOGNISE' : 'RECORD', $jobId, self::identity($commandIdentity), self::money($amount, $currency, $from, $to, $basis, $reference));
    }

    public static function recognise(int $jobId, string $commandIdentity, int $sourceId, int $expectedRevisionNo, string $fingerprint): self
    {
        return new self('RECOGNISE', $jobId, self::identity($commandIdentity), ['source_id' => $sourceId] + self::expected($expectedRevisionNo, $fingerprint));
    }

    /**
     * CORRECT (new money) or VOID (no money); `recognise` also recognises the new revision in the same commit.
     *
     * @param  array{amount: string, currency: string, occurred_from: string, occurred_to: string, basis: string, source_reference: ?string}|null  $money  null for a VOID
     */
    public static function correct(int $jobId, string $commandIdentity, int $sourceId, string $kind, string $reason, ?array $money, int $expectedRevisionNo, string $fingerprint, bool $recognise): self
    {
        if (! in_array($kind, ['CORRECT', 'VOID'], true)) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'A correction is CORRECT or VOID.', 'kind');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'A correction needs a reason of 1 to 1000 characters.', 'reason');
        }
        $targets = ['source_id' => $sourceId, 'kind' => $kind, 'reason' => $reason] + self::expected($expectedRevisionNo, $fingerprint);
        if ($kind === 'CORRECT') {
            if ($money === null) {
                throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'A correction needs the corrected amount, dates and basis.', 'amount');
            }
            $targets += self::money($money['amount'], $money['currency'], $money['occurred_from'], $money['occurred_to'], $money['basis'], $money['source_reference']);
        } elseif ($money !== null) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'A void carries no amount, dates or basis.', 'amount');
        }

        return new self($kind.($recognise ? '_RECOGNISE' : ''), $jobId, self::identity($commandIdentity), $targets);
    }

    public function recognises(): bool
    {
        return in_array($this->operation, ['RECORD_RECOGNISE', 'RECOGNISE', 'CORRECT_RECOGNISE', 'VOID_RECOGNISE'], true);
    }

    /** RECORD, CORRECT or VOID for a command that writes a revision; null for a plain RECOGNISE. */
    public function revisionKind(): ?string
    {
        return $this->operation === 'RECOGNISE' ? null : explode('_', $this->operation)[0];
    }

    /** @return array<string, mixed> */
    public function semantic(): array
    {
        $targets = $this->targets;
        ksort($targets);

        return ['contract_version' => self::CONTRACT_VERSION, 'operation' => $this->operation, 'job_id' => $this->jobId, 'command_identity' => $this->commandIdentity, 'targets' => $targets];
    }

    public function semanticHash(): string
    {
        return hash('sha256', json_encode($this->semantic(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function requestHash(int $actorId, string $requestKey): string
    {
        return hash('sha256', json_encode(['semantic' => $this->semanticHash(), 'actor_id' => $actorId, 'request_key' => $requestKey], JSON_THROW_ON_ERROR));
    }

    private static function identity(string $commandIdentity): string
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $commandIdentity) !== 1) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'A command identity must be a lowercase UUID.', 'command_identity');
        }

        return $commandIdentity;
    }

    /** @return array{expected_revision_no: int, revision_fingerprint: string} */
    private static function expected(int $revisionNo, string $fingerprint): array
    {
        if ($revisionNo < 1) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'The expected revision number is required.', 'expected_revision_no');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $fingerprint) !== 1) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'The revision fingerprint is required.', 'revision_fingerprint');
        }

        return ['expected_revision_no' => $revisionNo, 'revision_fingerprint' => $fingerprint];
    }

    /** @return array<string, mixed> */
    private static function money(string $amount, string $currency, string $from, string $to, string $basis, ?string $reference): array
    {
        $amount = trim($amount);
        if (preg_match('/^\d{1,15}(\.\d{1,4})?$/', $amount) !== 1 || bccomp($amount, '0', 4) <= 0) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'The amount is a positive decimal with at most 4 decimal places.', 'amount');
        }
        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'The currency is a three-letter code.', 'currency');
        }
        $fromDate = self::date($from, 'occurred_from');
        $toDate = self::date($to, 'occurred_to');
        if ($fromDate > $toDate) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'The work cannot end before it starts.', 'occurred_to');
        }
        $basis = trim($basis);
        if ($basis === '' || mb_strlen($basis) > 500) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'The basis is 1 to 500 characters.', 'basis');
        }
        $reference = $reference === null ? null : trim($reference);
        if ($reference !== null && mb_strlen($reference) > 120) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'The source reference is at most 120 characters.', 'source_reference');
        }

        return [
            'amount' => bcadd($amount, '0', 4), 'currency' => $currency, 'occurred_from' => $fromDate, 'occurred_to' => $toDate,
            'basis' => $basis, 'source_reference' => $reference === '' ? null : $reference,
        ];
    }

    private static function date(string $value, string $field): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        if ($date === false || $date->format('Y-m-d') !== trim($value)) {
            throw JobLifecycleRefusal::make(JobLifecycleRefusal::INVALID_INPUT, 'A date is YYYY-MM-DD.', $field);
        }

        return $date->format('Y-m-d');
    }
}
