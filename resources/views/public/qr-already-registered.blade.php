@extends('layouts.publicLayout')

@section('title', 'Already registered')

@section('content')
    <section class="card public-card" aria-labelledby="qr-duplicate-heading">
        <x-ui.feedback type="notice">
            <strong>Already registered.</strong>
        </x-ui.feedback>
        <h1 id="qr-duplicate-heading">Number already registered</h1>
        <p>This WhatsApp number is already registered with CAI Mahindra. No duplicate entry was created.</p>
    </section>
@endsection
