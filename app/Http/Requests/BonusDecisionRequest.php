<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BonusDecisionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['approved', 'on_hold', 'rejected', 'paid'])],
            'notes' => ['required_if:status,on_hold,rejected', 'nullable', 'string', 'max:1000'],
            'payment_ref' => ['required_if:status,paid', 'nullable', 'string', 'max:120'],
        ];
    }
}
