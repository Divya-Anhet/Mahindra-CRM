<?php

namespace App\Http\Requests;

use App\Enums\LeadStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OperationsReportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('from'), 'after_or_equal:from')],
            'salesperson_id' => ['nullable', 'integer', 'exists:users,id'],
            'stand_id' => ['nullable', 'integer', 'exists:auto_stands,id'],
            'status' => ['nullable', Rule::enum(LeadStatus::class)],
            'source' => ['nullable', Rule::in(['qr', 'referral'])],
            'query' => ['nullable', 'string', 'max:100'],
        ];
    }
}
