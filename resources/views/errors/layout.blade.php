@extends('layouts.contentNavbarLayout')

@section('content')
    <section class="card error-page">
        <h1>@yield('title')</h1>
        <p>@yield('message')</p>
        <a class="btn btn-outline" href="{{ route('dashboard') }}">Return to workspace</a>
    </section>
@endsection
