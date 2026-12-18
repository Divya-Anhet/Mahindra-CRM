<?php

namespace App\Http\Requests;

use App\Enums\LeadClassification;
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
            'reached_status' => ['nullable', Rule::enum(LeadStatus::class)],
            'test_drive_stage' => ['nullable', Rule::in(['requested', 'confirmed', 'scheduled', 'pending', 'attended'])],
            'drive_period' => ['nullable', 'boolean'],
            'dashboard_metric' => ['nullable', Rule::in(['vehicle_bookings', 'retail_conversions', 'referral_leads', 'referral_conversions'])],
            'purchase_interest' => ['nullable', Rule::in(['yes', 'no'])],
            'classification' => ['nullable', Rule::enum(LeadClassification::class)],
            'source' => ['nullable', Rule::in(['qr', 'general_qr', 'manual', 'website', 'whatsapp', 'referral'])],
            'referral' => ['nullable', Rule::in(['yes', 'no'])],
            'query' => ['nullable', 'string', 'max:100'],
        ];
    }
}
