<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TravelClaimRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'vehicle_type' => ['required', 'string', 'max:40'],
            'odometer_photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ];
    }
}
