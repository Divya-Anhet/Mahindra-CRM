@extends('layouts.contentNavbarLayout')

@section('title', 'Workspace settings')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Workspace settings</h1>
            @if($settings->updated_at)
                <p>Last updated {{ \App\Support\DisplayTime::format($settings->updated_at) }}@if($settings->updatedBy) by {{ $settings->updatedBy->name }}@endif</p>
            @endif
        </div>
    </div>

    <section class="card narrow" aria-labelledby="business-settings-title">
        <h2 id="business-settings-title">Business settings</h2>
        <form method="POST" action="{{ route('admin.settings.update') }}" class="settings-form" data-busy-label="Saving…">
            @csrf
            @method('PATCH')

            <fieldset class="settings-fields">
                <legend>Referral rewards</legend>
                <p class="muted">Rewards go to the person who made the referral. Use the amounts approved by the dealership.</p>
                <div class="form-grid">
                    <x-ui.input name="bonus_test_drive_amount" label="Test drive attended (₹)" :value="$settings->bonus_test_drive_amount"
                        type="number" min="0" max="9999999999.99" step="0.01" />
                    <x-ui.input name="bonus_purchase_amount" label="Vehicle purchase verified (₹)" :value="$settings->bonus_purchase_amount"
                        type="number" min="0" max="9999999999.99" step="0.01" />
                </div>
            </fieldset>

            <fieldset class="settings-fields">
                <legend>Lead records</legend>
                <x-ui.input name="retention_days" label="Review inactive leads after (days)" :value="$settings->retention_days"
                    type="number" min="1" max="36500" step="1" help="Use the approved retention period. An admin reviews eligible records before anonymization." />
                <x-ui.input
                    name="vehicle_brands"
                    label="Current vehicle brand options"
                    :value="implode(', ', $settings->vehicle_brands ?? [])"
                    help="Enter brand names separated by commas. Drivers and salespeople can also enter an unlisted brand."
                />
            </fieldset>

            <fieldset class="settings-fields">
                <legend>WhatsApp closing message</legend>
                <p class="muted">Sent once after the last automated message of a QR enquiry.</p>
                <p class="muted"><strong>English:</strong> &ldquo;{{ \App\Services\WhatsAppJourney::DEFAULT_CLOSING_TEXT }}&rdquo;<br><strong>Tamil (default):</strong> &ldquo;{{ \App\Services\WhatsAppJourney::DEFAULT_CLOSING_TEXT_TA }}&rdquo;</p>
                <x-ui.input name="closing_message_ta" label="Custom Tamil closing message (optional)" :value="$settings->closing_message_ta" maxlength="1000"
                    help="Leave blank to send the default Tamil closing message above, or enter custom Tamil wording to override it." />
            </fieldset>

            <div class="actions">
                <button class="btn" type="submit">Save business settings</button>
            </div>
        </form>
    </section>

    <section class="card narrow module-section" aria-labelledby="targets-link-title">
        <h2 id="targets-link-title">Targets &amp; rules</h2>
        <p class="muted">Allocation limits, sales and visit targets, counting rules, distances and travel claims.</p>
        <div class="actions"><a class="btn btn-outline" href="{{ route('admin.settings.targets.show') }}">Open Targets &amp; rules</a></div>
    </section>

    <section class="card narrow module-section" aria-labelledby="message-templates-link-title">
        <h2 id="message-templates-link-title">Message template mapping</h2>
        <p class="muted">Create, preview, edit, sync and assign English and Tamil WhatsApp templates with Meta.</p>
        <div class="actions"><a class="btn btn-outline" href="{{ route('admin.settings.message-templates') }}">Open Message template mapping</a></div>
    </section>
@endsection
