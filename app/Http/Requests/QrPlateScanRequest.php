<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class QrPlateScanRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=8192,max_height=8192'],
        ];
    }
}
