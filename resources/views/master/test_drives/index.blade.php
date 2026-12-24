@extends('layouts.contentNavbarLayout')

@section('title', 'Test drives')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Test drives</h1>
            <p>Assign showrooms and slots, record explicit attendance or no-show, and manage reschedules.</p>
        </div>
        @can('manage-master-data')
            <a class="btn btn-outline" href="{{ route('admin.test-drive-slots.index') }}">Available slots</a>
        @endcan
    </div>

    @include('master.test_drives.filters')
    <section class="card" aria-label="Test drive records">
        <div class="table-responsive">
            <table class="resource-table test-drive-table" role="table" aria-label="Test drives">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col">Lead</th>
                        <th scope="col">Showroom</th>
                        <th scope="col">Date &amp; slot</th>
                        <th scope="col">Attendance</th>
                        <th scope="col">Assigned staff</th>
                        <th scope="col">Recorder</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @forelse($drives as $drive)
                        <tr role="row">
                            <td data-label="Lead">
                                <div>
                                    <a href="{{ route('admin.leads.show', $drive->lead_id) }}">{{ $drive->lead?->name ?? 'Lead #'.$drive->lead_id }}</a>
                                    <br><small>{{ $drive->lead?->status?->label() }}</small>
                                </div>
                            </td>
                            <td data-label="Showroom">{{ $drive->showroom?->name ?? 'Unassigned' }}</td>
                            <td data-label="Date &amp; slot">
                                <div>
                                    @if($drive->date && $drive->time_slot)
                                        {{ $drive->date->format('Y-m-d') }} · {{ $drive->time_slot }}
                                    @else
                                        <span class="muted">Pending assignment</span>
                                    @endif
                                    @if($drive->confirmationMessage)
                                        <br><small>WhatsApp confirmation: {{ ucfirst($drive->confirmationMessage->status) }}</small>
                                    @elseif($drive->date && $drive->lead?->status === \App\Enums\LeadStatus::TestDriveRequested)
                                        <br><small>WhatsApp confirmation could not be queued.</small>
                                    @endif
                                    <br><small>Booked {{ \App\Support\DisplayTime::format($drive->booked_at) }}</small>
                                </div>
                            </td>
                            <td data-label="Attendance">
                                <div>
                                    @if($drive->attendance === 'attended')
                                        <x-ui.badge tone="positive">Attended</x-ui.badge>
                                    @elseif($drive->attendance === 'no_show')
                                        <x-ui.badge tone="hot">No show</x-ui.badge>
                                    @else
                                        <x-ui.badge tone="neutral">Pending</x-ui.badge>
                                    @endif
                                    @if($drive->attended_at)
                                        <br><small>{{ \App\Support\DisplayTime::format($drive->attended_at) }}</small>
                                    @endif
                                </div>
                            </td>
                            <td data-label="Assigned staff">{{ $drive->assignedStaff?->name ?? 'Unassigned' }}</td>
                            <td data-label="Recorder">
                                {{ $drive->recordedBy?->name ?? '—' }}
                                @if(($driveFeedback = $feedbackByDrive[$drive->id] ?? null) !== null)
                                    @if($driveFeedback['rating'] !== null)
                                        <br><small>Feedback {{ $driveFeedback['rating'] }} / 5</small>
                                    @endif
                                    @if($driveFeedback['comment'])
                                        <br><small>{{ $driveFeedback['comment'] }}</small>
                                    @endif
                                    <br><small>{{ $driveFeedback['timestamp_known'] ? \App\Support\DisplayTime::format($driveFeedback['feedback_at']) : 'Recorded time unavailable' }}@if(! $driveFeedback['timestamp_known'] && $driveFeedback['recorded_at'] !== null) · Processed {{ \App\Support\DisplayTime::format($driveFeedback['recorded_at']) }}@endif</small>
                                @endif
                            </td>
                            <td data-label="Actions">
                                <div>
                                    @if($drive->attendance === null || $drive->attendance === 'no_show')
                                        <form method="POST" action="{{ route('admin.test-drives.update', $drive) }}"
                                            data-drive-slots="{{ route('admin.test-drives.available-slots', $drive) }}"
                                            style="margin-bottom: var(--s2);" data-busy-label="Saving…">
                                            @csrf
                                            @method('PATCH')
                                            <div class="test-drive-slot-form">
                                                <select name="showroom_id" aria-label="Showroom" required>
                                                    <option value="">Select showroom</option>
                                                    @foreach($showrooms as $showroom)
                                                        <option value="{{ $showroom->id }}" @selected($drive->showroom_id === $showroom->id)>{{ $showroom->name }}</option>
                                                    @endforeach
                                                </select>
                                                <input name="date" type="date" aria-label="Test drive date" value="{{ $drive->date?->format('Y-m-d') }}" required>
                                                <select name="slot_choice" aria-label="Available time slots (IST)"
                                                    aria-describedby="drive-slot-status-{{ $drive->id }}"
                                                    data-current-showroom="{{ $drive->showroom_id }}"
                                                    data-current-date="{{ $drive->date?->toDateString() }}"
                                                    data-current-time="{{ $drive->attendance === null ? $drive->time_slot : '' }}" required>
                                                    <option value="">Select an available time</option>
                                                    @if($drive->attendance === null && $drive->showroom_id && $drive->date && $drive->time_slot)
                                                        <option value="current" selected>Keep {{ $drive->time_slot }} (current)</option>
                                                    @endif
                                                </select>
                                                <small id="drive-slot-status-{{ $drive->id }}" data-slot-status role="status"></small>
                                                <button class="btn btn-outline" type="button" data-slot-retry hidden>Retry loading slots</button>
                                                @can('manage-master-data')
                                                    <select name="assigned_staff_id" aria-label="Assigned staff">
                                                        <option value="">Unassigned staff</option>
                                                        @foreach($assignees as $assignee)
                                                            <option value="{{ $assignee->id }}" @selected($drive->assigned_staff_id === $assignee->id)>
                                                                {{ $assignee->name }}{{ $assignee->showroom ? ' · '.$assignee->showroom->name : '' }}
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                @endcan
                                                <button class="btn btn-outline" type="submit">
                                                    {{ $drive->attendance === 'no_show' ? 'Reschedule' : 'Assign / confirm' }}
                                                </button>
                                            </div>
                                        </form>
                                    @endif

                                    @if($drive->attendance === null && $drive->lead?->status === \App\Enums\LeadStatus::TestDriveScheduled && $drive->showroom_id && $drive->date && $drive->time_slot)
                                        <div class="actions" style="margin-top: 0;">
                                            <form method="POST" action="{{ route('admin.test-drives.attendance', $drive) }}" data-busy-label="Saving…">
                                                @csrf
                                                <input type="hidden" name="attendance" value="attended">
                                                <button class="btn" type="submit">Mark attended</button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.test-drives.attendance', $drive) }}" data-busy-label="Saving…">
                                                @csrf
                                                <input type="hidden" name="attendance" value="no_show">
                                                <button class="btn btn-outline" type="submit">No show</button>
                                            </form>
                                        </div>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr role="row">
                            <td colspan="7" class="empty-cell">
                                <x-ui.empty-state>No test drives requested yet.</x-ui.empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $drives->links('pagination::simple-bootstrap-5') }}
    </section>
@endsection
