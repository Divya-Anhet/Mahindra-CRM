@extends('layouts.contentNavbarLayout')

@section('title', 'Follow-up tasks')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Follow-up tasks</h1>
            <p>Track driver follow-ups, remarks, D+1 reminders, and escalations.</p>
        </div>
    </div>

    <div class="kpi-grid kpi-grid--tasks" aria-label="Task summary">
        <div class="kpi-card kpi-card--amber">
            <span class="kpi-icon"><x-ui.icon name="tune" /></span>
            <div class="kpi-body">
                <span class="kpi-label">Pending</span>
                <span class="kpi-value">{{ $taskSummary['pending'] }}</span>
            </div>
        </div>
        <div class="kpi-card kpi-card--rose">
            <span class="kpi-icon"><x-ui.icon name="stand" /></span>
            <div class="kpi-body">
                <span class="kpi-label">Delayed</span>
                <span class="kpi-value">{{ $taskSummary['delayed'] }}</span>
            </div>
        </div>
        <div class="kpi-card kpi-card--purple">
            <span class="kpi-icon"><x-ui.icon name="users" /></span>
            <div class="kpi-body">
                <span class="kpi-label">Escalated</span>
                <span class="kpi-value">{{ $taskSummary['escalated'] }}</span>
            </div>
        </div>
        <div class="kpi-card kpi-card--green">
            <span class="kpi-icon"><x-ui.icon name="check" /></span>
            <div class="kpi-body">
                <span class="kpi-label">Completed</span>
                <span class="kpi-value">{{ $taskSummary['completed'] }}</span>
            </div>
        </div>
    </div>

    <form method="GET" action="{{ route('admin.tasks.index') }}" class="card filter-grid filter-grid--3" style="margin-block-end: var(--s4);">
        @foreach($leadAndDateFilters as $field => $value)
            @if($value !== null)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endif
        @endforeach
        <x-ui.select name="status" label="Task status">
            <option value="">All tasks</option>
            @foreach(['today' => 'Due today', 'open' => 'Open', 'pending' => 'Pending', 'delayed' => 'Delayed', 'completed' => 'Completed', 'overdue' => 'Overdue', 'd1' => 'D+1 reminded', 'd2' => 'D+2 escalated', 'escalated' => 'All escalations'] as $value => $label)
                <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="salesperson_id" label="Salesperson">
            <option value="">All salespeople</option>
            @foreach($salespeople as $person)
                <option value="{{ $person->id }}" @selected((string) $person->id === request('salesperson_id'))>{{ $person->name }}</option>
            @endforeach
        </x-ui.select>
        <div class="actions">
            <button class="btn" type="submit">Apply filters</button>
            @if($leadAndDateFilters)
                <a class="btn btn-outline" href="{{ route('admin.tasks.index') }}">Clear filters</a>
            @endif
        </div>
    </form>

    <section class="card table-responsive" aria-label="Follow-up tasks list">
        <table class="resource-table" aria-label="Follow-up tasks">
            <thead>
                <tr>
                    <th scope="col">Task &amp; lead</th>
                    <th scope="col">Salesperson</th>
                    <th scope="col">Due (IST)</th>
                    <th scope="col">Status</th>
                    <th scope="col">Remarks</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($tasks as $task)
                    @php
                        $statusTone = match ($task->status) {
                            'completed' => 'positive',
                            'delayed' => 'hot',
                            default => 'warm',
                        };
                    @endphp
                    <tr>
                        <td data-label="Task &amp; lead">
                            <div>{{ $task->subject }}</div>
                            <small class="muted">
                                Lead: <a href="{{ route('admin.leads.show', $task->lead) }}">{{ $task->lead->name }}</a>
                            </small>
                        </td>
                        <td data-label="Salesperson">{{ $task->salesperson->name }}</td>
                        <td data-label="Due (IST)">{{ $task->due_at ? \App\Support\DisplayTime::format($task->due_at) : 'No due date' }}</td>
                        <td data-label="Status">
                            <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                                <x-ui.badge :tone="$statusTone">{{ ucfirst($task->status) }}</x-ui.badge>
                                @if($task->reminded_at)
                                    <x-ui.badge tone="neutral">D+1</x-ui.badge>
                                @endif
                                @if($task->escalated_at)
                                    <x-ui.badge tone="hot">Escalated</x-ui.badge>
                                @endif
                            </div>
                        </td>
                        <td data-label="Remarks">
                            <span class="muted">{{ $task->remarks ? \Illuminate\Support\Str::limit($task->remarks, 60) : '—' }}</span>
                        </td>
                        <td data-label="Action">
                            @php($canComplete = ! $task->isCustomerRequest() || $task->canRecordCustomerOutcome(auth()->user()))
                            @if(! $canComplete && $task->status === 'completed')
                                <span class="muted">—</span>
                            @else
                            <button
                                type="button"
                                class="btn btn-outline"
                                onclick="document.getElementById('task-dialog-{{ $task->id }}').showModal()"
                            >
                                Update
                            </button>

                            <dialog id="task-dialog-{{ $task->id }}" class="dialog" aria-labelledby="dialog-title-{{ $task->id }}">
                                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: var(--s3);">
                                    <div>
                                        <h2 id="dialog-title-{{ $task->id }}">{{ $task->subject }}</h2>
                                        <p class="muted" style="margin-top: 2px;">{{ $task->lead->name }} · {{ $task->salesperson->name }}</p>
                                    </div>
                                    <button type="button" class="btn btn-outline" onclick="this.closest('dialog').close()" aria-label="Close">Close</button>
                                </div>
                                <form method="POST" action="{{ route('admin.tasks.update', $task) }}" data-busy-label="Saving…">
                                    @csrf
                                    @method('PATCH')
                                    <x-ui.select name="status" label="Status" :id="'status-'.$task->id" required>
                                        @foreach(\App\Models\FollowUpTask::STATUSES as $status)
                                            @if($status !== 'completed' || $canComplete)
                                                <option value="{{ $status }}" @selected($task->status === $status)>{{ ucfirst($status) }}</option>
                                            @endif
                                        @endforeach
                                    </x-ui.select>
                                    <x-ui.input name="remarks" :label="$task->isCustomerRequest() ? 'Outcome / remarks' : 'Remarks'" :id="'remarks-'.$task->id" :value="$task->remarks"
                                        type="textarea" rows="3" maxlength="2000"
                                        :help="$task->isCustomerRequest() ? 'Required to close this customer follow-up request and for pending, delayed, or escalated tasks.' : 'Required for pending, delayed, and escalated tasks.'" />
                                    <x-ui.input name="due_at" label="Due date and time (IST)" :id="'due-'.$task->id"
                                        :value="$task->due_at?->copy()->timezone('Asia/Kolkata')->format('Y-m-d\TH:i')" type="datetime-local" />
                                    @if(isset($escalationRecipients[$task->id]) && $task->status !== 'completed')
                                        <label class="checkbox-row" style="margin-bottom: var(--s3);">
                                            <input type="checkbox" name="escalate" value="1"> Escalate to {{ $escalationRecipients[$task->id]->name }}
                                        </label>
                                    @endif
                                    <div class="actions" style="justify-content: flex-end;">
                                        <button type="button" class="btn btn-outline" onclick="this.closest('dialog').close()">Cancel</button>
                                        <button class="btn" type="submit">Save task</button>
                                    </div>
                                </form>
                            </dialog>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="empty-cell">
                            <x-ui.empty-state>No follow-up tasks match these filters.</x-ui.empty-state>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </section>

    {{ $tasks->links(data: ['label' => 'Follow-up tasks pagination']) }}

    <section class="card table-responsive" style="margin-block-start: var(--s5);" aria-labelledby="whatsapp-followups-heading">
        <h2 id="whatsapp-followups-heading">WhatsApp journey follow-ups</h2>
        <table class="resource-table" aria-label="WhatsApp journey follow-ups">
            <thead>
                <tr>
                    <th scope="col">Purpose &amp; lead</th>
                    <th scope="col">Salesperson</th>
                    <th scope="col">Scope</th>
                    <th scope="col">Status</th>
                    <th scope="col">Updated (IST)</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($whatsappTasks as $waTask)
                    <tr>
                        <td data-label="Purpose &amp; lead">
                            <div>{{ $waTask->purposeLabel() }}</div>
                            <small class="muted">
                                Lead: <a href="{{ route('admin.leads.show', $waTask->lead) }}">{{ $waTask->lead->name }}</a>
                            </small>
                        </td>
                        <td data-label="Salesperson">{{ $waTask->assignedStaff?->name ?? 'Unassigned' }}</td>
                        <td data-label="Scope">{{ $waTask->journey_scope > 0 ? 'Re-enrollment #'.$waTask->journey_scope : 'Initial consent' }}</td>
                        <td data-label="Status">
                            <x-ui.badge :tone="$waTask->status === 'completed' ? 'positive' : 'warm'">{{ ucfirst($waTask->status) }}</x-ui.badge>
                        </td>
                        <td data-label="Updated (IST)">{{ \App\Support\DisplayTime::format($waTask->updated_at ?? $waTask->created_at) }}</td>
                        <td data-label="Action">
                            @if($waTask->status === 'pending')
                                <form method="POST" action="{{ route('admin.whatsapp-follow-ups.complete', $waTask->id) }}" data-busy-label="Completing…">
                                    @csrf
                                    <button class="btn btn-outline" type="submit">Mark complete</button>
                                </form>
                            @else
                                <span class="muted">Completed</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="empty-cell">
                            <x-ui.empty-state>No WhatsApp follow-ups match these filters.</x-ui.empty-state>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </section>

    {{ $whatsappTasks->links(data: ['label' => 'WhatsApp tasks pagination']) }}
@endsection
