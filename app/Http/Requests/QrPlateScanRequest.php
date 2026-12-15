<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class QrPlateScanRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:4096', 'dimensions:max_width=4800,max_height=4800'],
        ];
    }
}
