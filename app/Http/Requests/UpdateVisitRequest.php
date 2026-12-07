<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateVisitRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'ended_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'observed_count' => [config('udo.visit_observed_count_enabled') ? 'nullable' : 'prohibited', 'integer', 'min:0', 'max:1000000'],
        ];
    }
}
