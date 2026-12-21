@extends('layouts.contentNavbarLayout')

@section('title', 'Message template mapping')

@section('content')
    <a class="back-link" href="{{ route('admin.settings.show') }}">Back to workspace settings</a>
    <div class="page-heading">
        <div>
            <h1>Message template mapping</h1>
            <p>Use the template name and language shown in WhatsApp Manager.</p>
        </div>
    </div>

    <section class="card narrow" aria-label="WhatsApp message templates">
        <form method="POST" action="{{ route('admin.settings.update') }}" data-busy-label="Saving…">
            @csrf
            @method('PATCH')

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
                $submittedTemplates = (array) old('templates', []);
            @endphp
            @foreach($languages as $code => $language)
                <details class="settings-language" @if($errors->any() && $submittedTemplates !== []) open @endif>
                    <summary>{{ $language }} templates</summary>
                    @foreach($logicalTemplates as $logicalName)
                        @php
                            $key = $code === 'en' ? $logicalName : $logicalName.':'.$code;
                            $mapped = array_replace($templateMap[$key] ?? [], (array) ($submittedTemplates[$key] ?? []));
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
                <button class="btn" type="submit">Save template mapping</button>
            </div>
        </form>
    </section>
@endsection
