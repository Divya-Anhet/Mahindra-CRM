<?php

namespace App\Http\Requests;

use App\Support\MobileNumber;
use Illuminate\Foundation\Http\FormRequest;

class StaffOtpRequest extends FormRequest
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
            'otp' => [str_ends_with((string) $this->route()?->getName(), '.verify') ? 'required' : 'prohibited', 'string', 'regex:/^[0-9]{6}$/D'],
        ];
    }
}
