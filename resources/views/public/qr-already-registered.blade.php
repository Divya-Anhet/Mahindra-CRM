@extends('layouts.publicLayout')

@section('title', 'Already registered')

@section('content')
    @include('public.language')
    <section class="card public-card" aria-labelledby="qr-duplicate-heading">
        <x-ui.feedback type="notice">
            <strong><span data-driver-copy>Already registered.</span></strong>
        </x-ui.feedback>
        <h1 id="qr-duplicate-heading"><span data-driver-copy>Number already registered</span></h1>
        <p data-driver-copy>This WhatsApp number is already registered with CAI Mahindra. No duplicate entry was created.</p>
    </section>
@endsection
