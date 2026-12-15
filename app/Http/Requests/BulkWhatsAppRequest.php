<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkWhatsAppRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view-all-leads-reports') && config('udo.whatsapp_bulk.enabled');
    }

    public function rules(): array
    {
        $extensions = array_intersect(['pdf', 'jpg', 'jpeg', 'png'], config('udo.whatsapp_bulk.attachment_types', []));
        $size = (int) config('udo.whatsapp_bulk.attachment_max_kb');

        return [
            'submission_key' => ['required', 'uuid'],
            'lead_ids' => ['required', 'array', 'min:1', 'max:100'],
            'lead_ids.*' => ['required', 'integer', 'distinct', 'exists:leads,id'],
            'mode' => ['required', Rule::in(['session', 'template'])],
            'message' => ['exclude_unless:mode,session', 'required_without:attachment', 'nullable', 'string', 'max:850'],
            'attachment' => [
                Rule::prohibitedIf($this->input('mode') !== 'session' || $extensions === [] || $size < 1),
                'nullable',
                'file',
                ...($extensions === [] || $size < 1 ? [] : ['mimes:'.implode(',', $extensions), 'max:'.$size]),
            ],
        ];
    }
}
