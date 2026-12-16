<?php

namespace App\Http\Requests;

use App\Enums\StaffRole;
use App\Rules\LocalPassword;
use App\Services\StaffAuthentication;
use App\Support\MobileNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StaffRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('mobile'))) {
            $this->merge(['mobile' => MobileNumber::normalize($this->input('mobile'))]);
        }
    }

    public function rules(): array
    {
        $presence = $this->route('user') ? 'sometimes' : 'required';

        return [
            'name' => [$presence, 'required', 'string', 'max:150'],
            'mobile' => [$presence, 'required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D', Rule::unique('users')->ignore($this->route('user'))],
            'role' => [$presence, 'required', Rule::enum(StaffRole::class)->only(StaffRole::assignable())],
            'showroom_id' => ['nullable', 'integer', Rule::exists('showrooms', 'id')],
            'manager_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('active', true)->whereIn('role', [StaffRole::Manager->value, StaffRole::Admin->value])],
            'active' => [$presence, 'required', 'boolean'],
            'password' => StaffAuthentication::localPasswordsEnabled()
                ? ['bail', 'nullable', 'string', 'confirmed', new LocalPassword(forProvisioning: true)]
                : ['prohibited'],
        ];
    }
}
