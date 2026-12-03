@extends('layouts.publicLayout')

@section('title', 'Thank you')

@section('content')
    <section class="card public-card" aria-labelledby="qr-success-heading">
        <x-ui.feedback type="success">
            <strong>Details submitted.</strong>
        </x-ui.feedback>
        <h1 id="qr-success-heading">Thank you for your interest in Mahindra UDO</h1>
        <p>
            Your enquiry has been received by CAI Mahindra{{ $standName ? ' from '.$standName : '' }}.
            A WhatsApp message will arrive shortly.
        </p>
    </section>
@endsection
