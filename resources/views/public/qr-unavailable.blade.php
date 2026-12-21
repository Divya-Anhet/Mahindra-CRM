@extends('layouts.publicLayout')

@section('title', 'Service unavailable')

@section('content')
    @include('public.language')
    <section class="card public-card" aria-labelledby="qr-unavailable-heading">
        <x-ui.feedback type="notice">
            <strong>Temporarily unavailable.</strong>
        </x-ui.feedback>
        <h1 id="qr-unavailable-heading">Lead capture is currently unavailable</h1>
        <p data-driver-copy>This form is not accepting submissions right now because consent terms are not yet active. Please check with the CAI Mahindra representative.</p>
    </section>
@endsection
