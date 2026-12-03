<?php

namespace App\Http\Requests;

use App\Support\MobileNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class PublicQrLeadRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'wa_number' => [
                'required',
                'string',
                'max:25',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! MobileNumber::isValidDriver($value)) {
                        $fail('Enter a valid 10-digit Indian WhatsApp number.');
                    }
                },
            ],
            'consent' => ['required', 'accepted'],
            'submission_key' => ['required', 'uuid'],
        ];
    }
}
