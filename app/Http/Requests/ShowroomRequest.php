<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ShowroomRequest extends FormRequest
{
    private bool $invalidHoursJson = false;

    protected function prepareForValidation(): void
    {
        $updates = [];

        foreach (['lat', 'lng'] as $coordinate) {
            if ($this->has($coordinate) && $this->input($coordinate) === '') {
                $updates[$coordinate] = null;
            }
        }

        if ($this->has('hours_json') && is_string($this->input('hours_json'))) {
            $raw = trim($this->input('hours_json'));
            if ($raw === '') {
                $updates['hours_json'] = null;
            } else {
                $decoded = json_decode($raw, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $updates['hours_json'] = $decoded;
                } else {
                    $this->invalidHoursJson = true;
                }
            }
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        $presence = $this->route('showroom') ? 'sometimes' : 'required';

        return [
            'name' => [$presence, 'required', 'string', 'max:150'],
            'address' => [$presence, 'required', 'string', 'max:500'],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'hours_json' => ['nullable', 'array'],
            'active' => [$presence, 'required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->invalidHoursJson) {
                    $validator->errors()->add('hours_json', 'Enter valid JSON for showroom hours.');
                }
            },
        ];
    }
}
