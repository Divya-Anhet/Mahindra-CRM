@extends('layouts.contentNavbarLayout')

@section('title', 'Test-drive slots')

@section('content')
    <div class="page-heading"><h1>Test-drive slots</h1><a class="btn btn-outline" href="{{ route('admin.test-drives.index') }}">Back to test drives</a></div>
    <form class="card form-grid" method="POST" action="{{ route('admin.test-drive-slots.store') }}">
        @csrf
        <x-ui.select name="showroom_id" label="Showroom" required>
            @foreach($showrooms as $showroom)<option value="{{ $showroom->id }}">{{ $showroom->name }}</option>@endforeach
        </x-ui.select>
        <x-ui.input name="date" type="date" label="Date (IST)" :min="$today" required />
        <x-ui.input name="time_slot" type="time" label="Time (IST)" required />
        <div class="actions"><button class="btn" type="submit">Add available slot</button></div>
    </form>
    <section class="card table-responsive" style="margin-block-start: var(--s4);">
        <table class="resource-table" aria-label="Available and booked test-drive slots">
            <thead><tr><th scope="col">Showroom</th><th scope="col">Date and time (IST)</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
            <tbody>
                @forelse($slots as $slot)
                    <tr>
                        <td data-label="Showroom">{{ $slot->showroom->name }}</td>
                        <td data-label="Date and time">{{ $slot->date->toDateString() }} {{ $slot->time_slot }}</td>
                        <td data-label="Status">{{ $slot->test_drive_id ? 'Booked' : ($slot->active ? 'Available' : 'Inactive') }}</td>
                        <td data-label="Action">
                            @if(!$slot->test_drive_id)
                                <form method="POST" action="{{ route('admin.test-drive-slots.update', $slot) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="active" value="{{ $slot->active ? 0 : 1 }}">
                                    <button class="btn btn-outline" type="submit">{{ $slot->active ? 'Deactivate' : 'Activate' }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty-cell"><x-ui.empty-state>No upcoming slots configured.</x-ui.empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
    {{ $slots->links() }}
@endsection
