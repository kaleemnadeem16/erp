<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Support\ServiceAcceptance;

use App\Exceptions\DomainInvariantException;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use Throwable;

/** Normalises the Action input of service acceptance so non-HTTP callers get the same checks as the Form Requests. */
final class ServiceAcceptanceInput
{
    public static function requestKey(mixed $key): string
    {
        $key = is_string($key) ? trim($key) : '';
        if ($key === '' || strlen($key) > 85) {
            throw new DomainInvariantException('A request key of 1 to 85 characters is required.', 'request_key');
        }

        return $key;
    }

    public static function quantity(mixed $value, string $field): BigDecimal
    {
        try {
            $qty = BigDecimal::of(is_string($value) || is_int($value) ? (string) $value : '');
        } catch (MathException) {
            throw new DomainInvariantException('Enter a quantity with at most 4 decimal places.', $field);
        }
        if ($qty->isNegative() || $qty->stripTrailingZeros()->getScale() > 4) {
            throw new DomainInvariantException('Enter a quantity of zero or more with at most 4 decimal places.', $field);
        }
        if ($qty->isGreaterThan('999999999999999')) {
            throw new DomainInvariantException('The quantity is too large.', $field);
        }

        return $qty->toScale(4);
    }

    public static function positiveQuantity(mixed $value, string $field): BigDecimal
    {
        $qty = self::quantity($value, $field);
        if (! $qty->isPositive()) {
            throw new DomainInvariantException('The quantity must be more than zero.', $field);
        }

        return $qty;
    }

    /** @return array{string, string|null} */
    public static function period(mixed $from, mixed $to): array
    {
        $fromDate = self::date($from, 'performed_from');
        if ($fromDate === null) {
            throw new DomainInvariantException('The date the work was performed is required.', 'performed_from');
        }
        $toDate = self::date($to, 'performed_to');
        if ($toDate !== null && $toDate < $fromDate) {
            throw new DomainInvariantException('The period cannot end before it starts.', 'performed_to');
        }

        return [$fromDate, $toDate];
    }

    public static function optionalText(mixed $value, int $max, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || mb_strlen($value) > $max) {
            throw new DomainInvariantException("Use at most {$max} characters.", $field);
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private static function date(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $date = is_string($value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value) : null;
        } catch (Throwable) {
            $date = null;
        }
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            throw new DomainInvariantException('Enter a date as YYYY-MM-DD.', $field);
        }

        return $value;
    }
}
