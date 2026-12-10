<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Support\ServiceAcceptance;

use App\Support\PermissionRegistry;

/**
 * Supplier service acceptance duties (ADR 0149 first slice, docs/domain/supplier-service-acceptance.md). Each ships STAGED: the Actions, Requests and screen exist,
 * yet nothing is registered and `ServiceAcceptanceAccess` refuses every caller — even a hand-made permission row — until a separately authorised release marks the
 * duty ACTIVE. Activating is never a flag flip alone: it needs reviewed holders and the remaining delivery gates in the design note.
 */
final class ServiceAcceptanceDutyManifest
{
    public const VIEW = 'purchasing.service-acceptance.view';

    public const RECORD = 'purchasing.service-acceptance.record';

    public const DECIDE = 'purchasing.service-acceptance.decide';

    /** @param  array<string, string>  $duties  name => SPECIFIED | STAGED | ACTIVE */
    public function __construct(private readonly array $duties = [self::VIEW => 'STAGED', self::RECORD => 'STAGED', self::DECIDE => 'STAGED']) {}

    /** @return array<string, string> */
    public function statuses(): array
    {
        return $this->duties;
    }

    public function isActive(string $duty): bool
    {
        return ($this->duties[$duty] ?? null) === 'ACTIVE';
    }

    /** Registers only ACTIVE duties and keeps them out of every automatic grant. Today nothing is ACTIVE, so this registers nothing. */
    public function registerWith(PermissionRegistry $registry): void
    {
        $names = array_keys(array_filter($this->duties, static fn (string $status): bool => $status === 'ACTIVE'));
        if ($names === []) {
            return;
        }
        $registry->registerVocabulary('purchasing-service-acceptance', $names);
        $registry->excludeFromAutomaticGrants($names, 'Supplier service acceptance duties are granted only to reviewed explicit holders (ADR 0149).');
    }
}
