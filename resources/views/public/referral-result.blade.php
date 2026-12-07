@extends('layouts.publicLayout')

@section('title', 'Mahindra UDO referral')

@section('content')
    <section class="card public-card" aria-labelledby="referral-result">
        <h1 id="referral-result">{{ $success ? 'Referral received' : 'Referral unavailable' }}</h1>
        <p>{{ $message }}</p>
    </section>
@endsection
