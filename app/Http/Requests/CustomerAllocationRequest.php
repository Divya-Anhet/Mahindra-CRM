<?php

namespace App\Http\Requests;

use App\Enums\StaffRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerAllocationRequest extends FormRequest
{
    public function rules(): array
    {
        $today = CarbonImmutable::today((string) config('udo.display_timezone', 'Asia/Kolkata'))->toDateString();

        return [
            'to_salesperson_id' => ['required', 'integer',
                Rule::exists('users', 'id')->where('role', StaffRole::Salesperson->value)->where('active', true)],
            'allocated_for' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'customer_ids' => ['required_without:next_count', 'array', 'max:500'],
            'customer_ids.*' => ['integer', 'distinct'],
            'next_count' => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'customer_ids.required_without' => 'Select customers in the list, or enter how many to allocate.',
            'allocated_for.after_or_equal' => 'Choose today or a later date.',
        ];
    }

    public function attributes(): array
    {
        return ['to_salesperson_id' => 'salesperson', 'allocated_for' => 'date', 'next_count' => 'number of customers'];
    }

    public function allocatedFor(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->validated('allocated_for'), (string) config('udo.display_timezone', 'Asia/Kolkata'));
    }
}
