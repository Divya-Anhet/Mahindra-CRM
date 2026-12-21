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

    <div class="settings-overview">
        <section class="card" aria-labelledby="business-settings-title">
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

                <div class="actions">
                    <button class="btn" type="submit">Save business settings</button>
                </div>
            </form>
        </section>

        <section class="card" id="whatsapp-status" aria-labelledby="whatsapp-status-title">
            <div class="settings-section-heading">
                <h2 id="whatsapp-status-title">WhatsApp</h2>
                @if($testMode)
                    <x-ui.badge>Test mode</x-ui.badge>
                @elseif($senderConfigured)
                    <x-ui.badge tone="positive">Sender configured</x-ui.badge>
                @else
                    <x-ui.badge tone="warm">Sender setup required</x-ui.badge>
                @endif
            </div>
            <p class="muted">QR welcome message by the customer’s selected language.</p>

            <dl class="settings-status-list">
                @foreach($languages as $code => $language)
                    @php
                        [$status, $tone] = match ($reviewStatuses[$code] ?? null) {
                            'APPROVED' => ['Approved by Meta', 'positive'],
                            'PENDING', 'IN_APPEAL' => ['Awaiting Meta review', 'warm'],
                            'REJECTED' => ['Rejected by Meta', 'hot'],
                            'PAUSED', 'DISABLED' => ['Unavailable to send', 'hot'],
                            'NOT_FOUND' => ['Template not found in Meta', 'warm'],
                            'UNAVAILABLE' => ['Could not check Meta', 'neutral'],
                            null => isset($welcomes[$code]) ? ['Template mapped', 'neutral'] : ['Setup required', 'warm'],
                            default => ['Check in WhatsApp Manager', 'neutral'],
                        };
                    @endphp
                    <div>
                        <dt>{{ $language }}</dt>
                        <dd><x-ui.badge :tone="$tone">{{ $status }}</x-ui.badge></dd>
                    </div>
                @endforeach
            </dl>

            @if($senderConfigured && $welcomes !== [])
                <a class="btn btn-outline" href="{{ route('admin.settings.show', ['check_whatsapp' => 1]) }}#whatsapp-status">Check Meta approval</a>
            @endif
        </section>
    </div>

    <details class="card settings-advanced" @if(old('templates') !== null || $errors->has('whatsapp_waba_ids') || $errors->has('whatsapp_waba_ids.*')) open @endif>
        <summary>Advanced WhatsApp setup</summary>
        <form method="POST" action="{{ route('admin.settings.update') }}" class="settings-form" data-busy-label="Saving…">
            @csrf
            @method('PATCH')

            <x-ui.input
                name="whatsapp_waba_ids"
                label="WhatsApp Business Account IDs (reference)"
                :value="implode(', ', $settings->whatsapp_waba_ids ?? [])"
                help="Separate IDs with commas. The active sender is configured on the server."
            />

            <h2>Template name mapping</h2>
            <p class="muted">Use the exact name and language shown in WhatsApp Manager for each message.</p>
            @php
                $labels = [
                    'first_contact' => 'Welcome after QR registration',
                    'first_contact_referral' => 'Welcome after referral registration',
                    'catalog' => 'Vehicle catalogue (default)',
                    'catalog_pdf' => 'Vehicle catalogue (PDF)',
                    'catalog_image' => 'Vehicle catalogue (image)',
                    'test_drive_question' => 'Test drive invitation',
                    'test_drive_confirmation' => 'Test drive booking confirmation',
                    'purchase_interest' => 'Purchase interest question',
                    'purchase_interest_question' => 'Purchase interest question (client journey)',
                    'purchase_interest_thanks' => 'Purchase interest thank-you',
                    'finance_assistance' => 'Finance assistance question',
                    'finance_question' => 'Finance assistance question (client journey)',
                    'test_drive_feedback' => 'Test drive feedback request',
                    'test_drive_feedback_question' => 'Test drive feedback request (client journey)',
                    'purchase_update' => 'Purchase update',
                    'decline_thanks' => 'Thank-you and referral invitation after a decline',
                    'booking_referral' => 'Referral invitation after booking',
                    'referral_accepted' => 'Referral acceptance notice',
                    'bonus_attendance' => 'Referral reward for test drive attendance',
                    'bonus_purchase' => 'Referral reward for purchase',
                    'bonus_payout_update' => 'Referral payout status update',
                    'vehicle_booking_question' => 'Vehicle booking question',
                    'advance_payment_received' => 'Advance payment confirmation',
                    'order_confirmed' => 'Vehicle order confirmation',
                    'vehicle_purchased' => 'Vehicle purchase confirmation',
                    'bulk_campaign' => 'Bulk campaign message',
                ];
                $submittedTemplates = old('templates', []);
            @endphp
            @foreach($languages as $code => $language)
                <details class="settings-language" @if($errors->any() && $submittedTemplates !== []) open @endif>
                    <summary>{{ $language }} templates</summary>
                    @foreach($logicalTemplates as $logicalName)
                        @php
                            $key = $code === 'en' ? $logicalName : $logicalName.':'.$code;
                            $mapped = array_replace($settings->template_map[$key] ?? [], (array) ($submittedTemplates[$key] ?? []));
                            $label = $labels[$logicalName] ?? \Illuminate\Support\Str::headline($logicalName);
                        @endphp
                        <div @class(['form-grid' => $code === 'en'])>
                            <x-ui.input :name="'templates['.$key.'][name]'" :label="$label"
                                :value="is_string($mapped['name'] ?? null) ? $mapped['name'] : ''" maxlength="120" />
                            @if($code === 'en')
                                <x-ui.input :name="'templates['.$key.'][language]'" :label="$label.' language code'"
                                    :value="is_string($mapped['language'] ?? null) ? $mapped['language'] : 'en'" maxlength="16" />
                            @else
                                <input type="hidden" name="templates[{{ $key }}][language]" value="{{ $code }}">
                            @endif
                        </div>
                    @endforeach
                </details>
            @endforeach
            <div class="actions">
                <button class="btn" type="submit">Save WhatsApp setup</button>
            </div>
        </form>
    </details>
@endsection
