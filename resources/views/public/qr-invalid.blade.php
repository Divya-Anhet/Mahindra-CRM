@extends('layouts.publicLayout')

@section('title', 'QR link unavailable')

@section('content')
    @include('public.language')
    <section class="card public-card" aria-labelledby="qr-invalid-heading">
        <x-ui.feedback type="error">
            <strong>QR link unavailable.</strong>
        </x-ui.feedback>
        <h1 id="qr-invalid-heading">This QR code is no longer active</h1>
        <p data-driver-copy>The link may have expired or been replaced. Please ask the CAI Mahindra representative to show a fresh QR code and scan again.</p>
    </section>
@endsection
