@extends('layouts.publicLayout')

@section('title', 'Thank you')

@section('content')
    @include('public.language')
    <section class="card public-card" aria-labelledby="qr-success-heading">
        <x-ui.feedback type="success">
            <strong><span data-driver-copy>Details submitted.</span></strong>
        </x-ui.feedback>
        <h1 id="qr-success-heading"><span data-driver-copy>Thank you for your interest in Mahindra UDO</span></h1>
        <p data-driver-copy>
            <span data-driver-copy>Your enquiry has been received by CAI Mahindra</span>@if($standName) · {{ $standName }}@endif.
            <span data-driver-copy>{{ $message }}</span>
        </p>
    </section>
@endsection
