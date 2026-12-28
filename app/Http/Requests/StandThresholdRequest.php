<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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

    /**
     * Prevent unintended unclassified gaps when Warm stand classification is enabled.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! config('udo.warm_category_enabled') || $validator->errors()->isNotEmpty()) {
                    return;
                }
                $weak = (int) $this->input('weak_max');
                $hot = (int) $this->input('hot_min');
                if ($hot <= $weak + 1) {
                    return;
                }
                $expectedWarmMax = $hot - 1;
                $warm = $this->input('warm_max');
                if ($warm === null || $warm === '' || (int) $warm !== $expectedWarmMax) {
                    $validator->errors()->add(
                        'warm_max',
                        "Set Warm maximum to {$expectedWarmMax} so stands between Weak and Hot are not left unclassified.",
                    );
                }
            },
        ];
    }
}
