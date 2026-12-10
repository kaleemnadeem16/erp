<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Http\Requests\ServiceAcceptance;

use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceAccess;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use Illuminate\Foundation\Http\FormRequest;

class DecideServiceAcceptanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ServiceAcceptanceAccess::may($this->user(), ServiceAcceptanceDutyManifest::DECIDE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $qty = ['required', 'string', 'regex:/^\d{1,15}(\.\d{1,4})?$/'];

        return [
            // The whole performed quantity, split: accepted + disputed + rejected must equal it.
            'accepted_qty' => $qty,
            'disputed_qty' => $qty,
            'rejected_qty' => $qty,
            // Required for a dispute, a rejection or a correction.
            'reason' => ['nullable', 'string', 'max:2000'],
            // The record's current decision as the caller saw it (null when none): a correction supersedes exactly that one, else 409 STALE_DECISION.
            'expected_head_decision_id' => ['present', 'nullable', 'integer', 'min:1'],
            'request_key' => ['required', 'string', 'max:85'],
        ];
    }
}
