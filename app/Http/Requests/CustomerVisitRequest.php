<?php

namespace App\Http\Requests;

use App\Services\TargetRules;
use Illuminate\Foundation\Http\FormRequest;

class CustomerVisitRequest extends FormRequest
{
    public function rules(): array
    {
        $location = app(TargetRules::class)->visitLocationEnabled() ? 'nullable' : 'prohibited';

        return [
            'submission_key' => ['required', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'transport' => ['nullable', 'string', 'max:40'],
            'km_entered' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999.99'],
            'lat' => [$location, 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => [$location, 'required_with:lat', 'numeric', 'between:-180,180'],
        ];
    }
}
