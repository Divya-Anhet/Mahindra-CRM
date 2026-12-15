<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LeadOrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return config('udo.order_status_source') === 'staff' && $this->user()->can('view-all-leads-reports');
    }

    public function rules(): array
    {
        return ['event' => ['required', Rule::in(['advance_payment_received', 'order_confirmed'])]];
    }
}
