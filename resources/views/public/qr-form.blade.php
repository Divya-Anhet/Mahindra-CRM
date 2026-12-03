@extends('layouts.publicLayout')

@section('title', 'Mahindra UDO Enquiry')

@section('content')
    <section class="card public-card" aria-labelledby="qr-form-heading">
        <h1 id="qr-form-heading">Mahindra UDO details</h1>
        <p>
            CAI Mahindra
            @if($stand)
                · {{ $stand->name }} ({{ $stand->locality }})
            @endif
        </p>

        <form method="POST" action="{{ route('public.qr.store', ['token' => $token]) }}" data-busy-label="Submitting…">
            @csrf
            <input type="hidden" name="submission_key" value="{{ old('submission_key', $submissionKey) }}">

            <x-ui.input name="name" label="Your full name" maxlength="150" autocomplete="name" required />

            <x-ui.input
                name="wa_number"
                type="tel"
                label="WhatsApp mobile number"
                maxlength="25"
                autocomplete="tel"
                inputmode="tel"
                help="Enter your 10-digit Indian mobile number or include +91."
                required
            />

            <div class="consent-box">
                <div class="consent-meta">
                    <strong>Data controller:</strong> {{ $consentText->controller_name }}<br>
                    <strong>Purpose:</strong> {{ $consentText->purpose }}
                </div>
                <p>{{ $consentText->body }}</p>
                <div class="field" style="margin-block-end: 0;">
                    <label class="checkbox-row" for="consent">
                        <input
                            id="consent"
                            name="consent"
                            type="checkbox"
                            value="1"
                            @checked(old('consent'))
                            @error('consent') aria-invalid="true" aria-describedby="consent-error" @enderror
                            required
                        >
                        <span>I agree to receive Mahindra UDO details on WhatsApp.</span>
                    </label>
                    <x-ui.field-error name="consent" />
                </div>
                <small>Consent version: {{ $consentText->version }}</small>
            </div>

            <div class="actions">
                <button class="btn" type="submit">Submit details <x-ui.icon name="right" /></button>
            </div>
        </form>
    </section>
@endsection
