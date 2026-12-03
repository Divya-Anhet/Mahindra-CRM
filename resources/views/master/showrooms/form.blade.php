@extends('layouts.contentNavbarLayout')

@section('title', $showroom->exists ? 'Edit showroom' : 'Add showroom')

@section('content')
    <a class="back-link" href="{{ route('admin.showrooms.index') }}"><x-ui.icon name="left" /> Showrooms</a>
    <div class="page-heading"><h1>@yield('title')</h1></div>
    <section class="card narrow">
        @if($showroom->exists && $showroom->created_at)
            <p class="record-meta">Created {{ \App\Support\DisplayTime::format($showroom->created_at) }}@if($showroom->updated_at) · Updated {{ \App\Support\DisplayTime::format($showroom->updated_at) }}@endif</p>
        @endif
        <form method="POST" action="{{ $showroom->exists ? route('admin.showrooms.update', $showroom) : route('admin.showrooms.store') }}" data-busy-label="Saving…">
            @csrf
            @if($showroom->exists)
                @method('PATCH')
            @endif
            <div class="form-grid">
                <x-ui.input name="name" label="Name" :value="$showroom->name" maxlength="150" required />
                @include('master.status', ['active' => $showroom->active])
                <x-ui.input name="address" label="Address" type="textarea" :value="$showroom->address" maxlength="500" required span />
                <x-ui.input name="lat" label="Latitude (optional)" type="number" step="0.0000001" min="-90" max="90" :value="$showroom->lat" help="Optional until map features are approved." />
                <x-ui.input name="lng" label="Longitude (optional)" type="number" step="0.0000001" min="-180" max="180" :value="$showroom->lng" help="Provide with latitude when recording coordinates." />
                @php($hoursValue = is_array($showroom->hours_json) ? json_encode($showroom->hours_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '')
                <x-ui.input name="hours_json" label="Operating hours JSON (optional)" type="textarea" :value="$hoursValue" help="Optional JSON schedule; leave blank until showroom hours are confirmed." span />
            </div>
            <div class="actions">
                <button class="btn" type="submit">Save showroom</button>
                <a href="{{ route('admin.showrooms.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
