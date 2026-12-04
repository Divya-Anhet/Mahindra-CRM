@extends('layouts.contentNavbarLayout')

@section('title', 'Test drives')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Test drives</h1>
            <p>Assign showrooms and slots, record explicit attendance or no-show, and manage reschedules.</p>
        </div>
    </div>

    <section class="card" aria-label="Test drive records">
        <div class="table-responsive">
            <table class="resource-table" role="table" aria-label="Test drives">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col">Lead</th>
                        <th scope="col">Showroom</th>
                        <th scope="col">Date &amp; slot</th>
                        <th scope="col">Attendance</th>
                        <th scope="col">Recorder</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @forelse($drives as $drive)
                        <tr role="row">
                            <td data-label="Lead">
                                <a href="{{ route('admin.leads.show', $drive->lead_id) }}">{{ $drive->lead?->name ?? 'Lead #'.$drive->lead_id }}</a>
                                <br><small>{{ $drive->lead?->status?->label() }}</small>
                            </td>
                            <td data-label="Showroom">{{ $drive->showroom?->name ?? 'Unassigned' }}</td>
                            <td data-label="Date &amp; slot">
                                @if($drive->date && $drive->time_slot)
                                    {{ $drive->date->format('Y-m-d') }} · {{ $drive->time_slot }}
                                @else
                                    <span class="muted">Pending assignment</span>
                                @endif
                                <br><small>Booked {{ \App\Support\DisplayTime::format($drive->booked_at) }}</small>
                            </td>
                            <td data-label="Attendance">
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
                            </td>
                            <td data-label="Recorder">{{ $drive->recordedBy?->name ?? '—' }}</td>
                            <td data-label="Actions">
                                @if($drive->attendance === null || $drive->attendance === 'no_show')
                                    <form method="POST" action="{{ route('admin.test-drives.update', $drive) }}" style="margin-bottom: var(--s2);" data-busy-label="Saving…">
                                        @csrf
                                        @method('PATCH')
                                        <div style="display: grid; gap: var(--s1); min-width: 14rem;">
                                            <select name="showroom_id" aria-label="Showroom" required>
                                                <option value="">Select showroom</option>
                                                @foreach($showrooms as $showroom)
                                                    <option value="{{ $showroom->id }}" @selected($drive->showroom_id === $showroom->id)>{{ $showroom->name }}</option>
                                                @endforeach
                                            </select>
                                            <input name="date" type="date" aria-label="Test drive date" value="{{ $drive->date?->format('Y-m-d') }}" required>
                                            <input name="time_slot" type="text" aria-label="Time slot" placeholder="10:00 AM - 11:00 AM" value="{{ $drive->time_slot }}" required>
                                            <button class="btn btn-outline" type="submit">
                                                {{ $drive->attendance === 'no_show' ? 'Reschedule' : 'Assign / confirm' }}
                                            </button>
                                        </div>
                                    </form>
                                @endif

                                @if($drive->attendance === null && $drive->showroom_id && $drive->date && $drive->time_slot)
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
                            </td>
                        </tr>
                    @empty
                        <tr role="row">
                            <td colspan="6" class="empty-cell">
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
