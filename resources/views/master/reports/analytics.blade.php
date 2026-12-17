@extends('layouts.contentNavbarLayout')

@section('title', 'Analytics')

@section('content')
    <div class="page-heading"><h1>Analytics</h1></div>
    @include('master.reports.filters')
    @include('master.reports.funnel')
    <div class="module-section">
        @include('master.reports.performance')
    </div>
    <div class="module-section">
        @include('master.reports.stand_performance')
    </div>
    <section class="module-section" id="lead-geography" aria-labelledby="lead-geography-heading">
        <h2 id="lead-geography-heading">Lead locations by source</h2>
        <p class="muted">GPS coordinates are grouped to two decimal places. Leads without GPS use the entered location when available.</p>
        <div class="card table-responsive">
            <table class="resource-table">
                <thead>
                    <tr><th scope="col">Source</th><th scope="col">Location</th><th scope="col">Leads</th><th scope="col">Without an Auto Stand</th></tr>
                </thead>
                <tbody>
                    @forelse($geography as $entry)
                        <tr>
                            <td data-label="Source">{{ $entry->sourceLabel() }}</td>
                            <td data-label="Location">{{ $entry->area ?? 'Unrecorded' }}@if($entry->location_kind === 'gps') <span class="muted">(GPS)</span>@endif</td>
                            <td data-label="Leads">{{ $entry->lead_count }}</td>
                            <td data-label="Without an Auto Stand">{{ $entry->unassigned_count }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">No leads match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $geography->links() }}
    </section>
@endsection
