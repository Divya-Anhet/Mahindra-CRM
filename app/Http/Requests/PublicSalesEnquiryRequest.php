<?php

namespace App\Http\Requests;

use App\Support\MobileNumber;
use Illuminate\Foundation\Http\FormRequest;

class PublicSalesEnquiryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'wa_number' => ['bail', 'required', 'string', 'max:25', function ($attribute, $value, $fail): void {
                if (! MobileNumber::isValidDriver($value)) {
                    $fail('Enter a valid Indian mobile number.');
                }
            }],
            'submission_key' => ['required', 'uuid'],
            'phone_contact_requested' => ['required', 'accepted'],
        ];
    }
}
