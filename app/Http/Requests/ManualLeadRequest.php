<?php

namespace App\Http\Requests;

use App\Support\LeadIntakeFields;
use App\Support\MobileNumber;
use App\Support\UdoLanguage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManualLeadRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(LeadIntakeFields::normalizeInput($this->all()));
    }

    public function rules(): array
    {
        if ($this->isMethod('PATCH')) {
            return [
                ...LeadIntakeFields::rules(),
                'language' => ['sometimes', 'required', 'string', Rule::in(array_keys(UdoLanguage::NAMES))],
                'name' => ['sometimes', 'required', 'string', 'max:150'],
                'stand_id' => ['sometimes', 'nullable', 'integer', Rule::exists('auto_stands', 'id')->where('active', true)],
                'phone_follow_up_status' => ['sometimes', 'required', Rule::in(['pending', 'contacted', 'no_answer'])],
            ];
        }

        return [
            ...LeadIntakeFields::rules(),
            'language' => ['sometimes', 'required', 'string', Rule::in(array_keys(UdoLanguage::SELECTABLE))],
            'name' => ['required', 'string', 'max:150'],
            'wa_number' => ['bail', 'required', 'string', 'max:25', function ($attribute, $value, $fail): void {
                if (! MobileNumber::isValidDriver($value)) {
                    $fail('Enter a valid Indian mobile number.');
                }
            }],
            'stand_id' => ['nullable', 'integer', Rule::exists('auto_stands', 'id')->where('active', true)],
            'submission_key' => ['required', 'uuid'],
        ];
    }
}
