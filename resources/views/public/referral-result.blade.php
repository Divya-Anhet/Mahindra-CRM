@extends('layouts.publicLayout')

@section('title', 'Mahindra UDO referral')

@section('content')
    @include('public.language')
    <section class="card public-card" aria-labelledby="referral-result">
        <h1 id="referral-result"><span data-driver-copy>{{ $success ? 'Referral received' : 'Referral unavailable' }}</span></h1>
        <p data-driver-copy>{{ $message }}</p>
    </section>
@endsection
