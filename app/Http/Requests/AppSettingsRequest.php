<?php

namespace App\Http\Requests;

use App\Services\TemplateRegistry;
use App\Support\UdoLanguage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AppSettingsRequest extends FormRequest
{
    private bool $invalidWabaJson = false;

    protected function prepareForValidation(): void
    {
        $updates = [];

        if ($this->has('whatsapp_waba_ids') && is_string($this->input('whatsapp_waba_ids'))) {
            $raw = trim($this->input('whatsapp_waba_ids'));
            if ($raw === '') {
                $updates['whatsapp_waba_ids'] = null;
            } else {
                $decoded = json_decode($raw, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $updates['whatsapp_waba_ids'] = array_values($decoded);
                } elseif (! str_starts_with($raw, '[') && ! str_starts_with($raw, '{')) {
                    $updates['whatsapp_waba_ids'] = array_values(array_filter(array_map('trim', explode(',', $raw)), fn (string $v): bool => $v !== ''));
                } else {
                    $this->invalidWabaJson = true;
                }
            }
        }

        if ($this->has('vehicle_brands') && is_string($this->input('vehicle_brands'))) {
            $rawBrands = trim($this->input('vehicle_brands'));
            if ($rawBrands === '') {
                $updates['vehicle_brands'] = null;
            } else {
                $decoded = json_decode($rawBrands, true);
                $items = json_last_error() === JSON_ERROR_NONE && is_array($decoded)
                    ? $decoded
                    : explode(',', $rawBrands);
                $updates['vehicle_brands'] = array_values(array_unique(array_filter(
                    array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $items),
                    static fn (string $v): bool => $v !== '',
                )));
            }
        }

        if ($this->has('templates') && is_array($this->input('templates')) && ! $this->has('template_map')) {
            $map = [];
            foreach ($this->input('templates') as $logical => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $name = isset($entry['name']) && is_string($entry['name']) ? trim($entry['name']) : '';
                $language = isset($entry['language']) && is_string($entry['language']) && trim($entry['language']) !== ''
                    ? trim($entry['language'])
                    : 'en';
                if ($name !== '') {
                    $map[$logical] = ['name' => $name, 'language' => $language];
                }
            }
            $updates['template_map'] = $map;
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'whatsapp_waba_ids' => ['nullable', 'array'],
            'whatsapp_waba_ids.*' => ['required', 'string', 'max:64'],
            'template_map' => ['nullable', 'array'],
            'template_map.*.name' => ['required', 'string', 'max:120'],
            'template_map.*.language' => ['nullable', 'string', 'max:16'],
            'bonus_test_drive_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'bonus_purchase_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'retention_days' => ['nullable', 'integer', 'between:1,36500'],
            'vehicle_brands' => ['nullable', 'array'],
            'vehicle_brands.*' => ['required', 'string', 'max:100'],
            'closing_message_ta' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->invalidWabaJson) {
                    $validator->errors()->add('whatsapp_waba_ids', 'Enter valid JSON array or comma-separated WABA IDs.');
                }

                $map = $this->input('template_map');
                if (is_array($map)) {
                    $allowed = TemplateRegistry::logicalNames();
                    foreach (array_keys($map) as $key) {
                        if (! is_array($map[$key])) {
                            $validator->errors()->add('template_map', "Invalid template mapping for {$key}.");

                            continue;
                        }
                        [$purpose, $locale] = array_pad(explode(':', (string) $key, 2), 2, null);
                        $expectedLocale = $locale ?? 'en';
                        $providedLang = is_string($map[$key]['language'] ?? null) ? $map[$key]['language'] : 'en';
                        if (! in_array($purpose, $allowed, true)
                            || ($locale !== null && ! in_array($locale, ['kn', 'ta', 'hi'], true))
                            || UdoLanguage::base($providedLang) !== $expectedLocale) {
                            $validator->errors()->add('template_map', "Unknown logical template key: {$key}.");
                        }
                    }
                }
            },
        ];
    }
}
