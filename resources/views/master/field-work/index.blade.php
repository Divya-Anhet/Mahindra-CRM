@extends('layouts.contentNavbarLayout')

@section('title', 'Attendance and activities')

@section('content')
    <div class="page-heading">
        <div><h1>Attendance and activities</h1><p>{{ $date->format('d M Y') }}</p></div>
        <a class="btn btn-outline" href="{{ route('admin.travel-claims.index') }}">Travel claims</a>
    </div>
    <form class="filters" method="GET" action="{{ route('admin.field-work') }}" data-busy-label="Filtering…">
        <x-ui.input name="date" label="Date" type="date" :value="$date->toDateString()" />
        <x-ui.select name="salesperson_id" label="Salesperson">
            <option value="">Everyone</option>
            @foreach($salespeople as $person)
                <option value="{{ $person->id }}" @selected((int) ($filters['salesperson_id'] ?? 0) === $person->id)>{{ $person->name }}</option>
            @endforeach
        </x-ui.select>
        <button class="btn btn-outline" type="submit"><x-ui.icon name="search" /> Show</button>
    </form>

    <section class="card" aria-labelledby="attendance-title">
        <h2 id="attendance-title">Showroom attendance</h2>
        <div class="table-responsive">
            <table class="resource-table">
                <thead><tr><th scope="col">Salesperson</th><th scope="col">Showroom</th><th scope="col">Attendance</th><th scope="col">Daily km</th></tr></thead>
                <tbody>
                    @forelse($people as $person)
                        @php
                            $mark = $attendance->get($person->id);
                            $kmTotal = $dailyKm->get($person->id);
                        @endphp
                        <tr>
                            <td data-label="Salesperson">{{ $person->name }}</td>
                            <td data-label="Showroom">{{ $mark?->showroom->name ?? $person->showroom?->name ?? 'Not assigned' }}</td>
                            <td data-label="Attendance"><div>
                                @if($mark)
                                    <x-ui.badge tone="positive">Marked</x-ui.badge> {{ \App\Support\DisplayTime::format($mark->marked_at) }}, {{ $mark->distance_metres }} m from the showroom
                                @else
                                    <x-ui.badge tone="neutral">Not marked</x-ui.badge>
                                @endif
                            </div></td>
                            <td data-label="Daily km">{{ $kmTotal !== null ? number_format($kmTotal, 2).' km' : '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-cell"><x-ui.empty-state>No active salespeople found.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card module-section" aria-labelledby="activities-title">
        <h2 id="activities-title">Activities</h2>
        <div class="table-responsive">
            <table class="resource-table">
                <thead><tr><th scope="col">Time (IST)</th><th scope="col">Salesperson</th><th scope="col">Work</th><th scope="col">Transport and km</th><th scope="col">Location</th><th scope="col">Notes</th></tr></thead>
                <tbody>
                    @forelse($activities as $activity)
                        @php
                            $kilometres = $activityKm[$activity->id] ?? null;
                        @endphp
                        <tr>
                            <td data-label="Time (IST)">{{ \App\Support\DisplayTime::format($activity->happened_at) }}</td>
                            <td data-label="Salesperson">{{ $activity->salesperson->name }}</td>
                            <td data-label="Work"><div>{{ \App\Models\WorkActivity::TYPES[$activity->type] }}@if($activity->customer)<br>{{ $activity->customer->name }}@endif</div></td>
                            <td data-label="Transport and km"><div>{{ $activity->transport ?? '—' }}@if($kilometres !== null)<br>{{ number_format($kilometres, 2) }} km @endif</div></td>
                            <td data-label="Location">
                                @if($activity->lat !== null)
                                    <a href="https://www.openstreetmap.org/?mlat={{ $activity->lat }}&amp;mlon={{ $activity->lng }}#map=17/{{ $activity->lat }}/{{ $activity->lng }}" rel="noreferrer">View on map</a>
                                @else
                                    Not recorded
                                @endif
                            </td>
                            <td data-label="Notes">{{ $activity->notes ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty-cell"><x-ui.empty-state>No activities recorded on this date.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    {{ $activities->links() }}
@endsection
