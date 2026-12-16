@extends('layouts.contentNavbarLayout')

@section('title', 'WhatsApp campaigns')

@section('content')
    <div class="page-heading">
        <div>
            <h1>WhatsApp campaigns</h1>
            <p>Read-only history of bulk WhatsApp campaigns and recipient delivery counts.</p>
        </div>
        <a class="btn btn-outline" href="{{ route('admin.leads.index') }}">Back to leads</a>
    </div>

    <section class="card table-responsive" aria-label="WhatsApp campaign history">
        <table class="resource-table" aria-label="WhatsApp campaigns">
            <thead>
                <tr>
                    <th scope="col">Campaign</th>
                    <th scope="col">Created (IST)</th>
                    <th scope="col">Sent by</th>
                    <th scope="col">Type</th>
                    <th scope="col">Recipients</th>
                    <th scope="col">Queued</th>
                    <th scope="col">Sent</th>
                    <th scope="col">Delivered</th>
                    <th scope="col">Read</th>
                    <th scope="col">Failed</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($campaigns as $campaign)
                    @php
                        $summary = $stats[$campaign->id] ?? ['mode' => null, 'total' => 0, 'queued' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0];
                        $modeLabel = $summary['mode'] ?? (($campaign->body !== null || $campaign->attachment_type !== null) ? 'Custom message' : 'Approved bulk template');
                    @endphp
                    <tr>
                        <th scope="row" data-label="Campaign">#{{ $campaign->id }}</th>
                        <td data-label="Created (IST)">{{ \App\Support\DisplayTime::format($campaign->created_at) }}</td>
                        <td data-label="Sent by">{{ $campaign->creator?->name ?? '—' }}</td>
                        <td data-label="Type">
                            {{ $modeLabel }}
                            @if($campaign->attachmentLabel())
                                <br>{{ $campaign->attachmentLabel() }}
                            @endif
                        </td>
                        <td data-label="Recipients">{{ $summary['total'] }}</td>
                        <td data-label="Queued">{{ $summary['queued'] }}</td>
                        <td data-label="Sent">{{ $summary['sent'] }}</td>
                        <td data-label="Delivered">{{ $summary['delivered'] }}</td>
                        <td data-label="Read">{{ $summary['read'] }}</td>
                        <td data-label="Failed">{{ $summary['failed'] }}</td>
                        <td data-label="Actions">
                            <a class="btn btn-outline" href="{{ route('admin.campaigns.show', $campaign) }}">View recipients</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="empty-cell">
                            <x-ui.empty-state>No WhatsApp campaigns have been queued yet.</x-ui.empty-state>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </section>

    {{ $campaigns->links() }}
@endsection
