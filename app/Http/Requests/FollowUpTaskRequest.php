<?php

namespace App\Http\Requests;

use App\Models\FollowUpTask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FollowUpTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->isMethod('POST')
            ? $this->user()->can('view-all-leads-reports')
            : $this->user()->can('field-capture');
    }

    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return [
                'subject' => ['required', 'string', 'max:120'],
                'due_at' => ['required', 'date_format:Y-m-d\TH:i'],
                'manager_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('active', true)->where('role', 'admin')],
                'test_drive_id' => ['nullable', 'integer', Rule::exists('test_drives', 'id')->where('lead_id', $this->route('lead')?->id)],
            ];
        }

        return [
            'status' => ['required', Rule::in(FollowUpTask::STATUSES)],
            'remarks' => ['nullable', 'required_if:status,pending,delayed', 'required_if:escalate,1', 'string', 'max:2000'],
            'escalate' => ['sometimes', 'boolean'],
        ];
    }
}
