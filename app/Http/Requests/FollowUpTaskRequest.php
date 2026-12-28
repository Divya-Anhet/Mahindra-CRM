<?php

namespace App\Http\Requests;

use App\Enums\StaffRole;
use App\Models\FollowUpTask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FollowUpTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->isMethod('POST')
            ? $this->user()->can('view-team-leads-reports')
            : ($this->user()->can('field-capture') || $this->user()->can('view-team-leads-reports'));
    }

    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return [
                'subject' => ['required', 'string', 'max:120'],
                'due_at' => ['required', 'date_format:Y-m-d\TH:i'],
                'manager_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('active', true)->whereIn('role', [StaffRole::Admin->value, StaffRole::Manager->value])],
                'test_drive_id' => ['nullable', 'integer', Rule::exists('test_drives', 'id')->where('lead_id', $this->route('lead')?->id)],
            ];
        }

        $task = $this->route('task');
        $requiresOutcome = $task instanceof FollowUpTask
            && $task->isCustomerRequest()
            && $this->input('status') === 'completed';

        return [
            'status' => ['required', Rule::in(FollowUpTask::STATUSES)],
            'due_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'remarks' => $requiresOutcome
                ? ['required', 'string', 'max:2000', 'regex:/\S/']
                : ['nullable', 'required_if:status,pending,delayed', 'required_if:escalate,1', 'string', 'max:2000'],
            'escalate' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'remarks.required' => 'Record the follow-up outcome before closing this task.',
            'remarks.regex' => 'Record the follow-up outcome before closing this task.',
        ];
    }
}
