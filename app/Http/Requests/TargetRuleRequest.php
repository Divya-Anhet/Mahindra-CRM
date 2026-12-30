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
        $group = $this->group();
        $startsOn = $this->input('starts_on');
        if ($group->startsMonthly() && is_string($startsOn) && preg_match('/\A\d{4}-\d{2}\z/', $startsOn)) {
            $this->merge(['starts_on' => $startsOn.'-01']);
        }

        foreach ($group->fields() as $key => $field) {
            if ($field['type'] === 'list' && is_string($this->input($key))) {
                $this->merge([$key => array_values(array_filter(array_map('trim', explode(',', $this->input($key))), 'strlen'))]);
            }
        }
    }

    public function rules(): array
    {
        $group = $this->group();
        $today = CarbonImmutable::today((string) config('udo.display_timezone', 'Asia/Kolkata'));
        $nextMonth = $today->startOfMonth()->addMonth()->toDateString();

        $startsOnRule = match (true) {
            $group->startsMonthly() => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.$nextMonth, 'regex:/-01\z/'],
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
            'starts_on.regex' => 'Choose the first day of a future month.',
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
            'starts_on' => 'start date',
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
        $group = $this->group();

        return $group->startsMonthly() || $group->startsOnDate()
            ? CarbonImmutable::createFromFormat('!Y-m-d', $this->validated('starts_on'), $timezone)
            : CarbonImmutable::today($timezone);
    }

    public function salesperson(): ?User
    {
        $id = $this->validated('salesperson_id');

        return $id === null ? null : User::findOrFail($id);
    }
}
