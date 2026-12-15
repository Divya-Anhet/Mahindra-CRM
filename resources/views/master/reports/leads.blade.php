@extends('layouts.contentNavbarLayout')

@section('title', 'Leads')

@section('content')
    <div class="page-heading"><h1>Leads</h1></div>
    @include('master.reports.filters')
    <section class="card table-responsive">
        <table class="resource-table" aria-label="Leads">
            <thead><tr><th scope="col">Driver</th><th scope="col">Source</th><th scope="col">Staff</th><th scope="col">Vehicle and status</th><th scope="col">Dates (IST)</th></tr></thead>
            <tbody>
                @forelse($leads as $lead)
                    <tr>
                        <td data-label="Driver"><a href="{{ route('admin.leads.show', $lead) }}">{{ $lead->name }}</a><br>{{ $lead->visibleWhatsAppNumber(auth()->user()) }}</td>
                        <td data-label="Source">{{ $lead->source === 'qr' ? 'Visit QR' : 'Referral' }}<br>{{ $lead->stand?->name ?? $lead->referrer?->name ?? '—' }}</td>
                        <td data-label="Staff">{{ $lead->salesperson?->name ?? '—' }}</td>
                        <td data-label="Vehicle and status">{{ $lead->model?->display_name ?? '—' }}<br>{{ ucfirst(str_replace('_', ' ', $lead->status->value)) }}</td>
                        <td data-label="Dates (IST)">Created {{ \App\Support\DisplayTime::format($lead->created_at) }}<br>Activity {{ \App\Support\DisplayTime::format($lead->last_activity_at) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty-cell"><x-ui.empty-state>No leads match these filters.</x-ui.empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
    {{ $leads->links() }}
@endsection
