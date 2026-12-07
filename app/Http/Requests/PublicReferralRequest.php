<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublicReferralRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'wa_number' => ['required', 'string', 'max:32'],
            'consent' => ['required', 'accepted'],
            'consent_text_id' => ['required', 'integer', 'min:1'],
            'submission_key' => ['required', 'uuid'],
        ];
    }
}
