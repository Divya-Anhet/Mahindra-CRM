@extends('layouts.contentNavbarLayout')

@section('title', auth()->user()->role->label())

@section('content')
    <div class="page-heading">
        <div>
            <h1>@yield('title')</h1>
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
                        ['admin.users.index', 'Users', 'users'],
                        ['admin.stand-thresholds.show', 'Stand thresholds', 'tune'],
                        ['admin.models.index', 'Models & catalog', 'check'],
                        ['admin.settings.show', 'WhatsApp settings', 'tune'],
                        ['admin.test-drives.index', 'Test drives', 'stand'],
                    ] as [$route, $label, $icon])
                        <li><a href="{{ route($route) }}"><x-ui.icon :name="$icon" /><span>{{ $label }}</span><x-ui.icon name="right" /></a></li>
                    @endforeach
                </ul>
            </section>
        @elsecan('manage-test-drives')
            <section class="card" aria-labelledby="showroom-workspace-heading">
                <h2 id="showroom-workspace-heading">Showroom operations</h2>
                <ul class="workspace-links">
                    <li><a href="{{ route('admin.test-drives.index') }}"><x-ui.icon name="stand" /><span>Test drives</span><x-ui.icon name="right" /></a></li>
                </ul>
            </section>
        @endcan
    </div>
@endsection
