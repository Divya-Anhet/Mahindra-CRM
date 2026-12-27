@extends('layouts.contentNavbarLayout')

@section('title', 'Showrooms')

@section('content')
    <div class="page-heading">
        <div><h1>Showrooms</h1><p>Manage showroom names, addresses, geofence pins and active status.</p></div>
        <a class="btn" href="{{ route('admin.showrooms.create') }}"><x-ui.icon name="plus" /> Add showroom</a>
    </div>
    <section class="card" aria-label="Showroom records">
        <div class="table-responsive">
            <table class="resource-table" role="table" aria-label="Showrooms">
                <thead role="rowgroup"><tr role="row"><th scope="col">Name</th><th scope="col">Address</th><th scope="col">Geofence</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                <tbody role="rowgroup">
                    @forelse($showrooms as $showroom)
                        @php($hasPin = $showroom->lat !== null && $showroom->lng !== null)
                        <tr role="row">
                            <td data-label="Name">{{ $showroom->name }}</td>
                            <td data-label="Address">{{ $showroom->address }}</td>
                            <td data-label="Geofence">
                                @if($hasPin && $showroom->active && $attendanceRadius !== null)
                                    <x-ui.badge tone="positive">Pin set · {{ number_format($attendanceRadius) }} m</x-ui.badge>
                                @elseif($hasPin)
                                    <x-ui.badge tone="warning">Pin set · {{ $showroom->active ? 'Radius off' : 'Inactive' }}</x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral">Pin not set</x-ui.badge>
                                @endif
                            </td>
                            <td data-label="Status"><x-ui.badge :tone="$showroom->active ? 'positive' : 'neutral'">{{ $showroom->active ? 'Active' : 'Inactive' }}</x-ui.badge></td>
                            <td data-label="Action"><a href="{{ route('admin.showrooms.edit', $showroom) }}" aria-label="Edit {{ $showroom->name }}">Edit <x-ui.icon name="right" /></a></td>
                        </tr>
                    @empty
                        <tr role="row"><td colspan="5" class="empty-cell"><x-ui.empty-state icon="building">No showrooms found.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $showrooms->links('pagination::simple-bootstrap-5') }}
    </section>
@endsection
