<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TestDriveUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'showroom_id' => ['required', 'integer', 'exists:showrooms,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time_slot' => ['required', 'string', 'max:64'],
            'assigned_staff_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
