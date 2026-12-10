<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Http\Requests\ServiceAcceptance;

use App\Modules\Purchasing\Support\ServiceAcceptance\ServiceAcceptanceAccess;
use Illuminate\Foundation\Http\FormRequest;

class ShowServiceAcceptanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ServiceAcceptanceAccess::mayAny($this->user(), ...ServiceAcceptanceAccess::READ_DUTIES);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
