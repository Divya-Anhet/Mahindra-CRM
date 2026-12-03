<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StandThresholdRequest extends FormRequest
{
    public function rules(): array
    {
        $warmRules = config('udo.warm_category_enabled')
            ? ['nullable', 'integer', 'gt:weak_max', 'lt:hot_min']
            : [
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value !== null && $value !== '') {
                        $fail('Warm stand classification requires approval before it can be enabled.');
                    }
                },
            ];

        return [
            'weak_max' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'warm_max' => $warmRules,
            'hot_min' => ['required', 'integer', 'gt:weak_max', 'max:4294967295'],
        ];
    }
}
