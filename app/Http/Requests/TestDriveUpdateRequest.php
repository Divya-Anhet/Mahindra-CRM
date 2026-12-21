<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TestDriveUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'showroom_id' => ['required', 'integer', 'exists:showrooms,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time_slot' => ['required_without:slot_choice', 'nullable', 'string', 'max:64'],
            'slot_choice' => ['required_without:time_slot', 'nullable', Rule::when($this->input('slot_choice') !== 'current', ['integer', 'min:1'])],
            'assigned_staff_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
