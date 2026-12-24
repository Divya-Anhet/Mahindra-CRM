@extends('layouts.contentNavbarLayout')

@section('title', 'Leads')

@section('content')
    @php($canQueueWhatsApp = auth()->user()->can('view-all-leads-reports') && config('udo.whatsapp_bulk.enabled'))
    <div class="page-heading">
        <h1>Leads</h1>
        @can('view-all-leads-reports')
            <a class="btn btn-outline" href="{{ route('admin.campaigns.index') }}">Campaign history</a>
        @endcan
    </div>
    @include('master.reports.filters')
    @if($canQueueWhatsApp)
        <form id="lead-whatsapp" class="card lead-message" method="POST" enctype="multipart/form-data"
            action="{{ route('admin.leads.whatsapp') }}" aria-labelledby="lead-message-title" data-busy-label="Queueing…">
            @csrf
            <input type="hidden" name="submission_key" value="{{ old('submission_key', (string) \Illuminate\Support\Str::uuid()) }}">
            <h2 id="lead-message-title">WhatsApp message</h2>
            <div class="lead-message__layout">
                <x-ui.select name="mode" label="Message type" help="Custom messages require an open WhatsApp conversation.">
                    <option value="session" @selected(old('mode', 'session') === 'session')>Custom message</option>
                    <option value="template" @selected(old('mode') === 'template')>Approved template</option>
                </x-ui.select>
                <fieldset class="lead-message__fields" data-custom-message-fields>
                    <x-ui.input name="message" label="Message" type="textarea" maxlength="850" rows="4" />
                    @if(config('udo.whatsapp_bulk.attachment_types') && config('udo.whatsapp_bulk.attachment_max_kb'))
                        <x-ui.input name="attachment" label="Attachment (optional)" type="file" help="You can send an attachment on its own." />
                    @endif
                </fieldset>
            </div>
            <div class="lead-message__footer">
                <p id="lead-message-recipients" role="status">Select recipients in the leads table.</p>
                <button class="btn" type="submit" aria-describedby="lead-message-recipients">Queue WhatsApp messages</button>
            </div>
        </form>
    @endif
    <section class="card table-responsive">
        <table class="resource-table" aria-label="Leads">
            <thead><tr><th scope="col">Driver</th><th scope="col">Source</th><th scope="col">Staff</th><th scope="col">Vehicle and status</th><th scope="col">Dates (IST)</th></tr></thead>
            <tbody>
                @forelse($leads as $lead)
                    <tr>
                        <td data-label="Driver">
                            @if($canQueueWhatsApp)
                                <label class="checkbox-row">
                                    <input type="checkbox" form="lead-whatsapp" name="lead_ids[]" value="{{ $lead->id }}" @checked(in_array((string) $lead->id, (array) old('lead_ids', [])))>
                                    Select {{ $lead->name }}
                                </label>
                            @endif
                            <a href="{{ route('admin.leads.show', $lead) }}">{{ $lead->name }}</a><br>{{ $lead->visibleWhatsAppNumber(auth()->user()) }}
                        </td>
                        <td data-label="Source">{{ $lead->sourceLabel() }}<br>{{ $lead->stand?->name ?? $lead->referrer?->name ?? '—' }}</td>
                        <td data-label="Staff">{{ $lead->salesperson?->name ?? '—' }}</td>
                        <td data-label="Vehicle and status">{{ $lead->model?->display_name ?? '—' }}<br>{{ $lead->classification->label() }} · {{ $lead->status->label() }}
                            @if($lead->exchange_follow_up)
                                <br>Exchange follow-up
                            @endif
                            @if(isset($lead->matching_drive_events_count))
                                <br>{{ $lead->matching_drive_events_count }} {{ \Illuminate\Support\Str::plural('matching test-drive record', $lead->matching_drive_events_count) }}
                            @endif
                        </td>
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
