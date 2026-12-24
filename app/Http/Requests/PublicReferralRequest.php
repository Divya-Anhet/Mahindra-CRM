<?php

namespace App\Http\Requests;

use App\Support\UdoLanguage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublicReferralRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'language' => ['sometimes', 'required', 'string', Rule::in(array_keys(UdoLanguage::SELECTABLE))],
            'name' => ['required', 'string', 'max:150'],
            'wa_number' => ['required', 'string', 'max:32'],
            'consent' => ['required', 'accepted'],
            'consent_text_id' => ['required', 'integer', 'min:1'],
            'submission_key' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        $language = $this->input('language');
        if (! is_string($language) || $language === 'en' || ! isset(UdoLanguage::NAMES[$language])) {
            return [];
        }

        return array_map(fn (string $message): string => UdoLanguage::text($language, $message), [
            'name.required' => 'Enter your full name.',
            'required' => 'Complete this field.',
            'accepted' => 'Tick the consent checkbox to continue.',
            'string' => 'Enter text in this field.',
            'consent_text_id.integer' => 'The consent wording changed. Open your original referral link again.',
            'consent_text_id.min' => 'The consent wording changed. Open your original referral link again.',
            'max' => 'Enter no more than :max characters.',
            'in' => 'Select one of the available options.',
            'uuid' => 'Reopen the referral link and submit again.',
        ]);
    }
}
