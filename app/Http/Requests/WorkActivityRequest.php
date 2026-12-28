<?php

namespace App\Http\Requests;

use App\Models\WorkActivity;
use App\Services\TargetRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WorkActivityRequest extends FormRequest
{
    public function rules(): array
    {
        // Final v1.0 permits staff location recording only at attendance, customer visits, and test drives.
        $location = app(TargetRules::class)->visitLocationEnabled() && $this->input('type') === 'test_drive'
            ? 'nullable'
            : 'prohibited';

        return [
            'submission_key' => ['required', 'uuid'],
            'type' => ['required', Rule::in(array_keys(WorkActivity::TYPES))],
            'transport' => ['nullable', 'required_if:type,showroom,test_drive', 'string', 'max:40'],
            'customer_id' => ['nullable', 'integer'],
            'km_entered' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999.99'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lat' => [$location, 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => [$location, 'required_with:lat', 'numeric', 'between:-180,180'],
        ];
    }

    public function messages(): array
    {
        return ['transport.required_if' => 'Choose the mode of transport.'];
    }
}
