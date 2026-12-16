<?php

namespace App\Http\Requests;

use App\Support\LeadIntakeFields;
use App\Support\MobileNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class PublicQrLeadRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(LeadIntakeFields::normalizeInput($this->all()));
    }

    public function rules(): array
    {
        return [
            ...LeadIntakeFields::rules(),
            'name' => ['required', 'string', 'max:150'],
            'stand_id' => ['nullable', 'integer', 'min:1'],
            'wa_number' => [
                'required',
                'string',
                'max:25',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! MobileNumber::isValidDriver($value)) {
                        $fail('Enter a valid 10-digit Indian WhatsApp number.');
                    }
                },
            ],
            'consent' => ['required', 'accepted'],
            'submission_key' => ['required', 'uuid'],
        ];
    }
}
