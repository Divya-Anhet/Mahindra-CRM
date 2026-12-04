<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TestDriveAttendanceRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'attendance' => ['required', Rule::in(['attended', 'no_show'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
