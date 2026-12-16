<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdminReferralRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('view-all-leads-reports') ?? false;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'referrer_lead_id' => ['required', 'integer', 'exists:leads,id'],
            'name' => ['required', 'string', 'max:150'],
            'wa_number' => ['required', 'string', 'max:32'],
            'submission_key' => ['required', 'uuid'],
        ];
    }
}
