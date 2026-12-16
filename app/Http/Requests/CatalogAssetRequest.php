<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class CatalogAssetRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $file = $this->file('file');

        if ($this->routeIs('admin.models.assets.store') && $this->missing('file_type') && $file instanceof UploadedFile && $file->isValid()) {
            $this->merge(['file_type' => $file->getMimeType() === 'application/pdf' ? 'pdf' : 'image']);
        }
    }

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
