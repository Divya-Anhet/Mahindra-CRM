<?php

namespace App\Http\Requests;

use App\Support\LeadIntakeFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class LeadLocationRequest extends FormRequest
{
    public function rules(): array
    {
        return Arr::only(LeadIntakeFields::rules(), ['latitude', 'longitude', 'location_description']);
    }
}
