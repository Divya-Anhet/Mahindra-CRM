<?php

namespace App\Http\Requests;

use App\Services\MetaTemplateManager;
use App\Services\TemplateRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class WhatsAppTemplateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('buttons') && is_string($this->input('buttons'))) {
            $buttons = array_values(array_filter(
                array_map('trim', explode(',', (string) $this->input('buttons'))),
                static fn (string $value): bool => $value !== '',
            ));
            $this->merge(['buttons' => $buttons]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isUpdate = $this->isMethod('PATCH');
        $allowedPurposes = ['custom', ...TemplateRegistry::logicalNames()];

        return [
            'title' => [$isUpdate ? 'nullable' : 'required', 'string', 'max:80'],
            'purpose' => ['nullable', 'string', Rule::in($allowedPurposes)],
            'language' => [$isUpdate ? 'nullable' : 'required', 'string', Rule::in(array_keys(MetaTemplateManager::SELECTABLE_META_LANGUAGES))],
            'category' => ['required', 'string', Rule::in(['MARKETING', 'UTILITY'])],
            'header_type' => ['nullable', 'string', Rule::in(['none', 'text', 'document'])],
            'header_text' => ['nullable', 'required_if:header_type,text', 'string', 'max:60'],
            'body' => ['required', 'string', 'min:5', 'max:1024'],
            'footer' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:3'],
            'buttons.*' => ['string', 'max:25'],
            'edit_mode' => [$isUpdate ? 'required' : 'nullable', 'string', Rule::in(['in_place', 'new_version'])],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $body = (string) $this->input('body', '');
                $purpose = $this->input('purpose');
                if (! is_string($purpose) || $purpose === '' || $purpose === 'custom') {
                    return;
                }

                $spec = MetaTemplateManager::purposeSpecs()[$purpose] ?? null;
                if ($spec === null) {
                    return;
                }

                foreach ($spec['placeholders'] as $placeholder) {
                    if (! str_contains($body, $placeholder['token'])) {
                        $validator->errors()->add(
                            'body',
                            "Include {$placeholder['token']} ({$placeholder['label']}) in the message body for \"{$spec['label']}\".",
                        );
                    }
                }
            },
        ];
    }
}
