@extends('layouts.contentNavbarLayout')

@section('title', 'Lead funnel')

@section('content')
    <div class="page-heading"><div><h1>Lead funnel</h1><p>Current status of leads created in the selected period.</p></div></div>
    @include('master.reports.filters')
    <section class="card">
        <h2>{{ $counts->sum() }} leads</h2>
        <div class="table-responsive">
            <table class="resource-table" aria-label="Lead status counts">
                <thead><tr><th scope="col">Status</th><th scope="col">Leads</th><th scope="col">Share</th></tr></thead>
                <tbody>
                    @foreach($counts as $status => $total)
                        <tr>
                            <td data-label="Status"><a href="{{ route('admin.leads.index', array_merge(request()->only(['from', 'to', 'salesperson_id', 'stand_id']), ['status' => $status])) }}">{{ ucfirst(str_replace('_', ' ', $status)) }}</a></td>
                            <td data-label="Leads">{{ $total }}</td>
                            <td data-label="Share"><meter min="0" max="{{ max(1, $counts->sum()) }}" value="{{ $total }}" aria-label="{{ $total }} of {{ $counts->sum() }} leads"></meter></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
