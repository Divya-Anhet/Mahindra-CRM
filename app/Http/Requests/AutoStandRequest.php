<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AutoStandRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $updates = [];

        foreach (['lat', 'lng'] as $coordinate) {
            if ($this->has($coordinate) && $this->input($coordinate) === '') {
                $updates[$coordinate] = null;
            }
        }

        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        $presence = $this->route('stand') ? 'sometimes' : 'required';

        return [
            'name' => [$presence, 'required', 'string', 'max:150'],
            'locality' => [$presence, 'required', 'string', 'max:150'],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'auto_count' => [$presence, 'required', 'integer', 'min:0', 'max:4294967295'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'active' => [$presence, 'required', 'boolean'],
        ];
    }
}
