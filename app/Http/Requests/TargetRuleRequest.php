<?php

namespace App\Http\Requests;

use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TargetRuleRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach ($this->group()->fields() as $key => $field) {
            if ($field['type'] === 'list' && is_string($this->input($key))) {
                $this->merge([$key => array_values(array_filter(array_map('trim', explode(',', $this->input($key))), 'strlen'))]);
            }
        }
    }

    public function rules(): array
    {
        $group = $this->group();
        $today = CarbonImmutable::today((string) config('udo.display_timezone', 'Asia/Kolkata'));
        $nextMonth = $today->startOfMonth()->addMonth()->format('Y-m');

        $startsOnRule = match (true) {
            $group->startsMonthly() => ['bail', 'required', 'date_format:Y-m', 'after_or_equal:'.$nextMonth],
            $group->startsOnDate() => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.$today->toDateString()],
            default => ['prohibited'],
        };

        return [
            ...$group->rules(),
            'starts_on' => $startsOnRule,
            'salesperson_id' => $group->allowsOverrides()
                ? ['nullable', 'integer', Rule::exists('users', 'id')->where('role', StaffRole::Salesperson->value)]
                : ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'starts_on.after_or_equal' => $this->group()->startsMonthly()
                ? 'Monthly rules can start from next month onwards so a month in progress never changes.'
                : 'Start date must be today or a future date so past trip rules stay unchanged.',
            'required_with' => 'Choose :attribute before saving a rate per kilometre.',
            'salesperson_id.prohibited' => 'This rule applies to everyone.',
        ];
    }

    public function attributes(): array
    {
        return [
            'starts_on' => $this->group()->startsMonthly() ? 'start month' : 'start date',
            'salesperson_id' => 'salesperson',
            ...array_map(fn (array $field): string => mb_strtolower($field['label']), $this->group()->fields()),
        ];
    }

    public function group(): TargetRuleGroup
    {
        return $this->route('group');
    }

    public function startsOn(): CarbonImmutable
    {
        $timezone = (string) config('udo.display_timezone', 'Asia/Kolkata');

        return match (true) {
            $this->group()->startsMonthly() => CarbonImmutable::createFromFormat('!Y-m', $this->validated('starts_on'), $timezone),
            $this->group()->startsOnDate() => CarbonImmutable::createFromFormat('!Y-m-d', $this->validated('starts_on'), $timezone),
            default => CarbonImmutable::today($timezone),
        };
    }

    public function salesperson(): ?User
    {
        $id = $this->validated('salesperson_id');

        return $id === null ? null : User::findOrFail($id);
    }
}
