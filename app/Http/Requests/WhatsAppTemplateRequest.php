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
        $merged = [];
        if ($this->has('title') && is_string($this->input('title'))) {
            $merged['title'] = trim($this->input('title'));
        }
        if ($this->has('body') && is_string($this->input('body'))) {
            $merged['body'] = trim($this->input('body'));
        }
        if ($this->has('header_text') && is_string($this->input('header_text'))) {
            $merged['header_text'] = trim($this->input('header_text'));
        }
        if ($this->has('footer') && is_string($this->input('footer'))) {
            $merged['footer'] = trim($this->input('footer'));
        }
        if ($this->has('buttons') && is_string($this->input('buttons'))) {
            $merged['buttons'] = array_values(array_filter(
                array_map('trim', explode(',', $this->input('buttons'))),
                static fn (string $value): bool => $value !== '',
            ));
        }
        if ($merged !== []) {
            $this->merge($merged);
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
            'title' => [$isUpdate ? 'nullable' : 'required', 'string', 'min:2', 'max:80'],
            'purpose' => ['nullable', 'string', Rule::in($allowedPurposes)],
            'language' => [$isUpdate ? 'nullable' : 'required', 'string', Rule::in(array_keys(MetaTemplateManager::SELECTABLE_META_LANGUAGES))],
            'category' => ['required', 'string', Rule::in(['MARKETING', 'UTILITY'])],
            'header_type' => ['nullable', 'string', Rule::in(['none', 'text', 'document', 'image'])],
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
                $body = trim((string) $this->input('body', ''));
                $headerText = trim((string) $this->input('header_text', ''));
                $buttons = is_array($this->input('buttons')) ? $this->input('buttons') : [];

                if ($headerText !== '' && preg_match('/\{\{[^{}]*\}\}/', $headerText) === 1) {
                    $validator->errors()->add('header_text', 'Heading text cannot contain template variables ({{...}}).');
                }

                if ($buttons !== []) {
                    $scalarButtons = array_values(array_filter($buttons, static fn ($b): bool => is_scalar($b)));
                    if (count($scalarButtons) === count($buttons)) {
                        $normalizedButtons = array_map(static fn ($b): string => mb_strtolower(trim((string) $b)), $scalarButtons);
                        if (count($normalizedButtons) !== count(array_unique($normalizedButtons))) {
                            $validator->errors()->add('buttons', 'Quick-reply button labels must be unique.');
                        }
                    }
                }

                if ($body === '') {
                    return;
                }

                if (preg_match('/\{\{\s*\}\}/', $body) === 1) {
                    $validator->errors()->add('body', 'Remove empty variable braces ({{}}) from the message body.');
                }

                // Meta rejects templates whose body starts/ends with a variable or places variables back-to-back.
                if (preg_match('/\A\{\{[^{}]+\}\}/', $body) === 1) {
                    $validator->errors()->add('body', 'Meta requires text before the first variable (do not start the message with {{...}}).');
                }
                if (preg_match('/\{\{[^{}]+\}\}\z/', $body) === 1) {
                    $validator->errors()->add('body', 'Meta requires text or punctuation after the last variable (do not end with {{...}}).');
                }
                if (preg_match('/\{\{[^{}]+\}\}\s*\{\{[^{}]+\}\}/', $body) === 1) {
                    $validator->errors()->add('body', 'Add at least one word or punctuation mark between adjacent variables.');
                }

                preg_match_all('/\{\{([^{}]+)\}\}/', $body, $matches);
                $foundTokens = array_values(array_unique($matches[0] ?? []));
                $foundInner = array_values(array_unique($matches[1] ?? []));

                $purpose = $this->input('purpose');
                $spec = is_string($purpose) && $purpose !== '' && $purpose !== 'custom'
                    ? (MetaTemplateManager::purposeSpecs()[$purpose] ?? null)
                    : null;

                if ($spec !== null) {
                    $expectedTokens = array_column($spec['placeholders'], 'token');
                    foreach ($spec['placeholders'] as $placeholder) {
                        if (! in_array($placeholder['token'], $foundTokens, true)) {
                            $validator->errors()->add(
                                'body',
                                "Include {$placeholder['token']} ({$placeholder['label']}) in the message body for \"{$spec['label']}\".",
                            );
                        }
                    }

                    $unexpected = array_values(array_diff($foundTokens, $expectedTokens));
                    if ($unexpected !== []) {
                        $extra = implode(', ', $unexpected);
                        $validator->errors()->add(
                            'body',
                            $expectedTokens === []
                                ? "\"{$spec['label']}\" does not accept variables — remove {$extra}."
                                : "Unexpected variable(s) {$extra} for \"{$spec['label']}\". Only ".implode(', ', $expectedTokens).' are allowed.',
                        );
                    }

                    return;
                }

                // Custom template (or unmapped edit): validate placeholder syntax cleanly.
                if ($foundInner !== []) {
                    $allDigits = collect($foundInner)->every(static fn (string $t): bool => preg_match('/\A[1-9]\d*\z/', $t) === 1);
                    $allNamed = collect($foundInner)->every(static fn (string $t): bool => preg_match('/\A[a-z][a-z0-9_]*\z/', $t) === 1);

                    if ($allDigits) {
                        $nums = array_map('intval', $foundInner);
                        sort($nums);
                        $expectedSeq = range(1, count($nums));
                        if ($nums !== $expectedSeq) {
                            $validator->errors()->add('body', 'Positional variables must be numbered sequentially starting at {{1}} (e.g. {{1}}, {{2}}).');
                        }
                    } elseif (! $allNamed) {
                        $validator->errors()->add('body', 'Variables must be numbered ({{1}}, {{2}}) or lowercase_snake_case ({{driver_name}}).');
                    }
                }
            },
        ];
    }
}
