<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VehicleModelRequest extends FormRequest
{
    public function rules(): array
    {
        $model = $this->route('model');

        return [
            'code' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9_-]+\z/', Rule::unique('vehicle_models', 'code')->ignore($model?->id)],
            'display_name' => ['required', 'string', 'max:150'],
            'active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
