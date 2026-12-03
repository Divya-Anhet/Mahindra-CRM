@extends('layouts.contentNavbarLayout')

@section('title', $stand->exists ? 'Edit auto stand' : 'Add auto stand')

@section('content')
    <a class="back-link" href="{{ route('admin.stands.index') }}"><x-ui.icon name="left" /> Auto stands</a>
    <div class="page-heading"><h1>@yield('title')</h1></div>
    <section class="card narrow">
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
                <x-ui.input name="lat" label="Latitude (optional)" type="number" step="0.0000001" min="-90" max="90" :value="$stand->lat" help="Optional until map features are approved." />
                <x-ui.input name="lng" label="Longitude (optional)" type="number" step="0.0000001" min="-180" max="180" :value="$stand->lng" help="Provide with latitude when recording coordinates." />
                <x-ui.input name="notes" label="Notes" type="textarea" :value="$stand->notes" maxlength="2000" span />
            </div>
            <div class="actions">
                <button class="btn" type="submit">Save auto stand</button>
                <a href="{{ route('admin.stands.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
