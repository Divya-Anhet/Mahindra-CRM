@extends('layouts.contentNavbarLayout')

@section('title', $stand->exists ? 'Edit auto stand' : 'Add auto stand')

@section('content')
    <a class="back-link" href="{{ route('admin.stands.index') }}"><x-ui.icon name="left" /> Auto stands</a>
    <div class="page-heading"><h1>@yield('title')</h1></div>
    <section class="card">
        @if($stand->exists && $stand->created_at)
            <p class="record-meta">Created {{ \App\Support\DisplayTime::format($stand->created_at) }}@if($stand->updated_at) · Updated {{ \App\Support\DisplayTime::format($stand->updated_at) }}@endif</p>
        @endif
        <form method="POST" action="{{ $stand->exists ? route('admin.stands.update', $stand) : route('admin.stands.store') }}" data-busy-label="Saving…">
            @csrf
            @if($stand->exists)
                @method('PATCH')
            @endif
            <div class="form-grid">
                <x-ui.input name="name" label="Name" :value="$stand->name" maxlength="150" required />
                <x-ui.input name="locality" label="Locality" :value="$stand->locality" maxlength="150" required />
                <x-ui.input name="auto_count" label="Auto count" type="number" min="0" max="4294967295" :value="$stand->auto_count" required />
                @include('master.status', ['active' => $stand->active])
                <x-ui.geofence-picker
                    :lat="old('lat', $stand->lat)"
                    :lng="old('lng', $stand->lng)"
                    :radius-metres="isset($nearMeRadiusKm) && is_numeric($nearMeRadiusKm) ? (float) $nearMeRadiusKm * 1000 : null"
                    radius-label="Near me filter radius"
                    entity-label="auto stand"
                    :targets-url="route('admin.settings.targets.show').'#distances'"
                    search-placeholder="Search auto stand, road or locality"
                />
                <x-ui.input name="lat" label="Latitude (map pin)" type="number" step="0.0000001" min="-90" max="90" :value="$stand->lat" help="Auto-filled from the map pin above, or enter manually (-90 to 90)." />
                <x-ui.input name="lng" label="Longitude (map pin)" type="number" step="0.0000001" min="-180" max="180" :value="$stand->lng" help="Auto-filled from the map pin above, or enter manually (-180 to 180)." />
                <x-ui.input name="notes" label="Notes" type="textarea" :value="$stand->notes" maxlength="2000" span />
            </div>
            <div class="actions">
                <button class="btn" type="submit">Save auto stand</button>
                <a href="{{ route('admin.stands.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
