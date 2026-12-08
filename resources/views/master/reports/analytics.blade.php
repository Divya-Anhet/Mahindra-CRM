@extends('layouts.contentNavbarLayout')

@section('title', 'Analytics')

@section('content')
    <div class="page-heading"><h1>Analytics</h1></div>
    @include('master.reports.filters')
    @include('master.reports.funnel')
    <div class="module-section">
        @include('master.reports.performance')
    </div>
@endsection
