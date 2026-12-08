<?php

declare(strict_types=1);

namespace App\Modules\Sales\Support\CustomerDecision;

use App\Exceptions\DomainInvariantException;

/** Refusals of the customer-decision intake Actions: fixed text, never a figure, an identity of another case or any evidence content. */
final class CustomerDecisionRefusal
{
    public const REQUEST_KEY_REQUIRED = 'REQUEST_KEY_REQUIRED';

    public const REQUEST_KEY_REUSED = 'REQUEST_KEY_REUSED';

    public const INVALID_INPUT = 'INVALID_INPUT';

    public const CASE_NOT_FOUND = 'DECISION_CASE_NOT_FOUND';

    public const CASE_STALE = 'DECISION_CASE_STALE';

    public const INTAKE_IDENTITY_EXISTS = 'INTAKE_IDENTITY_EXISTS';

    public const EVIDENCE_PREDECESSOR_INVALID = 'EVIDENCE_PREDECESSOR_INVALID';

    public const ACCEPTANCE_NOT_ELIGIBLE = 'ACCEPTANCE_NOT_ELIGIBLE';

    public const SCOPE_ALREADY_CLAIMED = 'SCOPE_ALREADY_CLAIMED';

    public const CHOICE_ALREADY_SELECTED = 'CHOICE_ALREADY_SELECTED';

    public const PREVIEW_TOKEN_STALE = 'PREVIEW_TOKEN_STALE';

    public const ACCEPTANCE_NOT_FOUND = 'ACCEPTANCE_NOT_FOUND';

    public const DECISION_INTENT_CONFLICT = 'DECISION_INTENT_CONFLICT';

    public const QUOTATION_NOT_AVAILABLE = 'QUOTATION_NOT_AVAILABLE';

    public const HANDOVER_PATH_UNSUPPORTED = 'HANDOVER_PATH_UNSUPPORTED';

    public const HANDOVER_NOT_READY = 'HANDOVER_NOT_READY';

    public const COMPLETION_BASIS_MISSING = 'COMPLETION_BASIS_MISSING';

    public const RELEASE_RECEIVER_UNAVAILABLE = 'RELEASE_RECEIVER_UNAVAILABLE';

    public const RELEASE_ALREADY_RECORDED = 'RELEASE_ALREADY_RECORDED';

    /** A bounded lock wait under the company access fence expired (SQLSTATE 55P03) because another operation held the records; nothing was written, the same request may be retried. */
    public const LOCK_WAIT_TIMEOUT = 'LOCK_WAIT_TIMEOUT';

    public static function make(string $code, string $message, ?string $field = null): DomainInvariantException
    {
        return new DomainInvariantException($message, $field, $code);
    }
}
