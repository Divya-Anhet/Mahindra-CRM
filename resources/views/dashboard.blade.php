@extends('layouts.contentNavbarLayout')

@section('title', 'Staff dashboard')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Staff dashboard</h1>
            <p>Welcome, {{ auth()->user()->name }}.</p>
        </div>
    </div>
    <div class="dashboard-grid">
        <section class="card" aria-labelledby="profile-heading">
            <h2 id="profile-heading">Profile</h2>
            <dl class="profile">
                <div><dt>Name</dt><dd>{{ auth()->user()->name }}</dd></div>
                <div><dt>Mobile number</dt><dd>{{ auth()->user()->mobile }}</dd></div>
                <div><dt>Role</dt><dd>{{ auth()->user()->role->label() }}</dd></div>
                @if(auth()->user()->created_at)
                    <div><dt>Member since</dt><dd>{{ \App\Support\DisplayTime::format(auth()->user()->created_at) }}</dd></div>
                @endif
            </dl>
        </section>
        @can('manage-master-data')
            <section class="card" aria-labelledby="workspace-heading">
                <h2 id="workspace-heading">Manage workspace</h2>
                <ul class="workspace-links">
                    @foreach([
                        ['admin.stands.index', 'Auto stands', 'stand'],
                        ['admin.showrooms.index', 'Showrooms', 'building'],
                        ['admin.users.index', 'Staff users', 'users'],
                        ['admin.stand-thresholds.show', 'Stand thresholds', 'tune'],
                    ] as [$route, $label, $icon])
                        <li><a href="{{ route($route) }}"><x-ui.icon :name="$icon" /><span>{{ $label }}</span><x-ui.icon name="right" /></a></li>
                    @endforeach
                </ul>
            </section>
        @endcan
    </div>
@endsection
