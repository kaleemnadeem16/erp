<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Http\Requests\ServiceAcceptance;

use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceAccess;
use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceDutyManifest;
use Illuminate\Foundation\Http\FormRequest;

class RecordServicePerformanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ServiceAcceptanceAccess::may($this->user(), ServiceAcceptanceDutyManifest::RECORD);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Quantity in the line's own unit, as a decimal string with at most 4 places.
            'performed_qty' => ['required', 'string', 'regex:/^\d{1,15}(\.\d{1,4})?$/'],
            'performed_from' => ['required', 'date_format:Y-m-d'],
            'performed_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:performed_from'],
            'supplier_reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:2000'],
            // Chosen by the client per distinct request; an exact retry replays, a different request with the same key is 409 REQUEST_KEY_REUSED.
            'request_key' => ['required', 'string', 'max:85'],
        ];
    }
}
