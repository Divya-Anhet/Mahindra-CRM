@extends('layouts.contentNavbarLayout')

@section('title', 'Campaign #'.$campaign->id)

@section('content')
    <div class="page-heading">
        <div>
            <h1>WhatsApp campaign #{{ $campaign->id }}</h1>
            <p>Created {{ \App\Support\DisplayTime::format($campaign->created_at) }} (IST) by {{ $campaign->creator?->name ?? '—' }}</p>
        </div>
        <a class="btn btn-outline" href="{{ route('admin.campaigns.index') }}">All campaigns</a>
    </div>

    <section class="card" style="margin-block-end: var(--s4);" aria-labelledby="campaign-summary-heading">
        <h2 id="campaign-summary-heading">Campaign summary</h2>
        <dl class="profile">
            <div>
                <dt>Message type</dt>
                <dd>{{ $summary['mode'] ?? (($campaign->body !== null || $campaign->attachment_type !== null) ? 'Custom message' : 'Approved bulk template') }}</dd>
            </div>
            <div>
                <dt>Attachment</dt>
                <dd>{{ $campaign->attachmentLabel() ?? 'None' }}</dd>
            </div>
            <div>
                <dt>Delivery counts</dt>
                <dd>{{ $summary['total'] }} total · {{ $summary['queued'] }} queued · {{ $summary['sent'] }} sent · {{ $summary['delivered'] }} delivered · {{ $summary['read'] }} read · {{ $summary['failed'] }} failed</dd>
            </div>
            @if(filled($campaign->body))
                <div>
                    <dt>Message content</dt>
                    <dd>{{ $campaign->body }}</dd>
                </div>
            @endif
        </dl>
    </section>

    <section class="card table-responsive" aria-labelledby="campaign-recipients-heading">
        <h2 id="campaign-recipients-heading">Recipient delivery status</h2>
        <table class="resource-table" aria-label="Campaign recipients">
            <thead>
                <tr>
                    <th scope="col">Driver</th>
                    <th scope="col">Template / Mode</th>
                    <th scope="col">Status</th>
                    <th scope="col">Timestamps (IST)</th>
                    <th scope="col">Failure details</th>
                </tr>
            </thead>
            <tbody>
                @forelse($logs as $log)
                    <tr>
                        <td data-label="Driver">
                            @if($log->lead)
                                <a href="{{ route('admin.leads.show', $log->lead) }}">{{ $log->lead->name }}</a><br>
                                {{ \App\Support\MobileNumber::mask($log->lead->wa_number) }}
                            @else
                                Archived lead
                            @endif
                        </td>
                        <td data-label="Template / Mode">
                            {{ $log->message_type === 'campaign_session' ? 'Custom message' : $log->template_name }}
                        </td>
                        <td data-label="Status">
                            {{ ucfirst(str_replace('_', ' ', $log->status)) }}
                        </td>
                        <td data-label="Timestamps (IST)">
                            Sent {{ $log->sent_at ? \App\Support\DisplayTime::format($log->sent_at) : '—' }}
                            @if($log->provider_delivered_at)
                                <br>Delivered {{ \App\Support\DisplayTime::format(\Carbon\CarbonImmutable::createFromTimestampUTC($log->provider_delivered_at)) }}
                            @endif
                        </td>
                        <td data-label="Failure details">
                            @if($log->error_code || $log->error)
                                {{ trim(($log->error_code ? '['.$log->error_code.'] ' : '').($log->error ?? '')) }}
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="empty-cell">
                            <x-ui.empty-state>No recipient delivery logs recorded for this campaign.</x-ui.empty-state>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </section>

    {{ $logs->links() }}
@endsection
