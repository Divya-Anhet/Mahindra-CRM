<?php

namespace App\Http\Requests;

use App\Rules\LocalPassword;
use App\Support\MobileNumber;
use Illuminate\Foundation\Http\FormRequest;

class StaffLoginRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('mobile'))) {
            $this->merge(['mobile' => MobileNumber::normalize($this->input('mobile'))]);
        }
    }

    public function rules(): array
    {
        return [
            'mobile' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
            'password' => ['bail', 'required', 'string', new LocalPassword],
        ];
    }
}
