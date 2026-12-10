<?php

declare(strict_types=1);

namespace App\Modules\Jobs\Http\Requests;

use App\Modules\Jobs\Support\JobAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The shared guard and fields of the three labour cost commands: every duty the command needs, by name, before anything is looked up. */
abstract class JobLabourCostRequest extends FormRequest
{
    /** @return list<string> */
    abstract protected function duties(): array;

    /** @return array<string, mixed> */
    abstract public function rules(): array;

    public function authorize(): bool
    {
        return JobAccess::mayAll($this->user(), ...$this->duties());
    }

    /** @return array<string, mixed> */
    protected function commandRules(): array
    {
        return [
            'request_key' => ['required', 'string', 'max:85', 'regex:/\S/u'],
            'command_identity' => ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/'],
        ];
    }

    /** @return array<string, mixed> */
    protected function expectedRules(): array
    {
        return [
            'expected_revision_no' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'revision_fingerprint' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ];
    }

    protected function passedValidation(): void
    {
        foreach (['job', 'source'] as $parameter) {
            if ($this->route($parameter) !== null && filter_var($this->route($parameter), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                abort(404, 'The Job was not found.');
            }
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $key) {
                $validator->errors()->add($key, 'This field is not accepted.');
            }
        });
    }
}
