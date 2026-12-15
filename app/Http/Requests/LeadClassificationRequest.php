<?php

namespace App\Http\Requests;

use App\Enums\LeadClassification;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LeadClassificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view-all-leads-reports');
    }

    public function rules(): array
    {
        return ['classification' => ['required', Rule::enum(LeadClassification::class)]];
    }
}
