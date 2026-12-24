<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CustomerImportRequest extends FormRequest
{
    public function rules(): array
    {
        return ['file' => ['bail', 'required', 'file', 'extensions:csv,txt', 'mimetypes:text/csv,text/plain,application/csv', 'max:10240']];
    }

    public function messages(): array
    {
        $csv = 'Upload a CSV file. In Excel, choose Save As, then "CSV UTF-8".';

        return ['file.extensions' => $csv, 'file.mimetypes' => $csv];
    }
}
