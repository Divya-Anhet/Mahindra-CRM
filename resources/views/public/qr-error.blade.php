@extends('layouts.publicLayout')

@section('title', 'Submission conflict')

@section('content')
    @include('public.language')
    <section class="card public-card" aria-labelledby="qr-error-heading">
        <x-ui.feedback type="error">
            <strong>Could not submit form.</strong>
        </x-ui.feedback>
        <h1 id="qr-error-heading">Please scan and try again</h1>
        <p data-driver-copy>{{ $message }}</p>
        <div class="actions">
            <a class="btn btn-outline" href="{{ route('public.qr.show', ['token' => $token]) }}">Start fresh form</a>
        </div>
    </section>
@endsection
