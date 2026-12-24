<?php

namespace App\Http\Requests;

use App\Support\LeadIntakeFields;
use App\Support\MobileNumber;
use App\Support\UdoLanguage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'language' => ['sometimes', 'required', 'string', Rule::in(array_keys(UdoLanguage::SELECTABLE))],
            'name' => ['required', 'string', 'max:150'],
            'stand_id' => ['nullable', 'integer', 'min:1'],
            'wa_number' => [
                'required',
                'string',
                'max:25',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! MobileNumber::isValidDriver($value)) {
                        $fail(UdoLanguage::text($this->driverLanguage(), 'Enter a valid 10-digit Indian WhatsApp number.'));
                    }
                },
            ],
            'consent' => ['required', 'accepted'],
            'consent_text_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'submission_key' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        $language = $this->driverLanguage();
        if ($language === 'en') {
            return [];
        }

        return array_map(fn (string $message): string => UdoLanguage::text($language, $message), [
            'required' => 'Complete this field.',
            'accepted' => 'Tick the consent checkbox to continue.',
            'array' => 'Check the vehicle details and try again.',
            'string' => 'Enter text in this field.',
            'integer' => 'Enter a whole number.',
            'between' => 'Enter a number between :min and :max.',
            'min' => 'Enter a number of at least :min.',
            'max' => 'Enter no more than :max characters.',
            'in' => 'Select one of the available options.',
            'driver_vehicle_details.driver_age_range.prohibits' => 'Select one of the available options.',
            'regex' => 'Enter the registration number using only letters, numbers, spaces or hyphens.',
            'numeric' => 'Enter a number.',
            'required_with' => 'Capture your location again or enter a location description.',
            'uuid' => 'Reopen the QR link and submit again.',
        ]);
    }

    private function driverLanguage(): string
    {
        $language = $this->input('language');

        return is_string($language) && isset(UdoLanguage::NAMES[$language]) ? $language : 'en';
    }
}
