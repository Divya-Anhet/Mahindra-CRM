<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreVisitRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:2000'],
            'observed_count' => [config('udo.visit_observed_count_enabled') ? 'nullable' : 'prohibited', 'integer', 'min:0', 'max:1000000'],
            'lat' => [config('udo.visit_gps_enabled') ? 'nullable' : 'prohibited', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => [config('udo.visit_gps_enabled') ? 'nullable' : 'prohibited', 'required_with:lat', 'numeric', 'between:-180,180'],
        ];
    }
}
