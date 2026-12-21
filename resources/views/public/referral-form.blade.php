@extends('layouts.publicLayout')

@section('title', 'Mahindra UDO referral')

@section('content')
    <section class="card public-card" aria-labelledby="referral-heading">
        <h1 id="referral-heading">Mahindra UDO referral</h1>
        <p data-inviter="{{ $firstName }}">{{ $firstName }} invited you to learn about Mahindra UDO. Enter your own details to receive WhatsApp updates.</p>
        <form method="POST" action="{{ $formAction }}" data-referral-check data-busy-label="Submitting…">
            @csrf
            @include('public.language')
            <input type="hidden" name="submission_key" value="{{ old('submission_key', $submissionKey) }}">
            <x-ui.input name="name" label="Full name" autocomplete="name" maxlength="150" required />
            <x-ui.input name="wa_number" label="WhatsApp mobile number" type="tel" autocomplete="tel" maxlength="32" required />
            <p class="field-error" data-referral-error role="alert" hidden></p>
            <div data-consent-notice="{{ json_encode($consentNotices, JSON_THROW_ON_ERROR) }}">
                <input type="hidden" name="consent_text_id" value="{{ $consentText['id'] }}">
                <p><strong data-consent-controller>{{ $consentText['controller_name'] }}</strong> · <span data-consent-purpose lang="{{ $consentText['language'] }}">{{ $consentText['purpose'] }}</span></p>
                <p id="referral-consent" data-consent-body lang="{{ $consentText['language'] }}">{{ $consentText['body'] }}</p>
            </div>
            <label class="checkbox-row">
                <input type="checkbox" name="consent" value="1" aria-describedby="referral-consent" required>
                I agree to receive these WhatsApp updates.
            </label>
            <x-ui.field-error name="consent" />
            <div class="actions"><button class="btn" type="submit">Submit details</button></div>
        </form>
    </section>
@endsection
