<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CatalogAssetRequest extends FormRequest
{
    public function rules(): array
    {
        $fileType = $this->input('file_type');
        $mimes = $fileType === 'pdf'
            ? ['mimetypes:application/pdf', 'mimes:pdf']
            : ['mimetypes:image/jpeg,image/png,image/webp', 'mimes:jpg,jpeg,png,webp'];

        return [
            'file_type' => ['required', Rule::in(['pdf', 'image'])],
            'language' => ['required', 'string', 'max:8', 'regex:/\A[a-z]{2}(?:_[A-Z]{2})?\z/'],
            'version' => ['required', 'string', 'max:64'],
            'file' => array_merge(['required', 'file', 'max:10240'], $mimes),
        ];
    }
}
