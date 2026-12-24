<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · CAI Mahindra UDO</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <script src="{{ asset('js/ui.js') }}" defer></script>
</head>
<body>
    <a href="#main-content" class="skip-link">Skip to content</a>
    @auth
        <div class="app-shell">
            <aside class="staff-sidebar">
                <a class="brand" href="{{ route('dashboard') }}">CAI Mahindra<span>UDO</span></a>
                <nav class="side-nav" aria-label="Main navigation">
                    <a href="{{ route('dashboard') }}" @if(request()->routeIs('dashboard')) aria-current="page" @endif>
                        <x-ui.icon name="home" /> Overview
                    </a>
                    <a href="{{ route('notifications.index') }}" @if(request()->routeIs('notifications.*')) aria-current="page" @endif>
                        <x-ui.icon name="tune" /> Notifications
                    </a>
                    @can('manage-master-data')
                        @foreach([
                            ['admin.stands', 'Auto stands', 'stand'],
                            ['admin.showrooms', 'Showrooms', 'building'],
                            ['admin.users', 'Users', 'users'],
                        ] as [$route, $label, $icon])
                            <a href="{{ route($route.'.index') }}" @if(request()->routeIs($route.'.*')) aria-current="page" @endif>
                                <x-ui.icon :name="$icon" /> {{ $label }}
                            </a>
                        @endforeach
                        <a href="{{ route('admin.stand-thresholds.show') }}" @if(request()->routeIs('admin.stand-thresholds.*')) aria-current="page" @endif>
                            <x-ui.icon name="tune" /> Thresholds
                        </a>
                        <a href="{{ route('admin.models.index') }}" @if(request()->routeIs('admin.models.*')) aria-current="page" @endif>
                            <x-ui.icon name="check" /> Models &amp; catalog
                        </a>
                        <a href="{{ route('admin.settings.show') }}" @if(request()->routeIs('admin.settings.*')) aria-current="page" @endif>
                            <x-ui.icon name="tune" /> Settings
                        </a>
                    @endcan
                    @can('view-team-leads-reports')
                        @cannot('manage-master-data')
                            <a href="{{ route('admin.settings.targets.show') }}" @if(request()->routeIs('admin.settings.targets.*')) aria-current="page" @endif><x-ui.icon name="tune" /> Targets &amp; rules</a>
                        @endcannot
                        <a href="{{ route('admin.customers.index') }}" @if(request()->routeIs('admin.customers.*', 'admin.customer-imports.*', 'admin.customer-visits.*')) aria-current="page" @endif><x-ui.icon name="users" /> Customers</a>
                        <a href="{{ route('admin.field-coverage') }}" @if(request()->routeIs('admin.field-coverage')) aria-current="page" @endif><x-ui.icon name="check" /> Field coverage</a>
                        <a href="{{ route('admin.field-work') }}" @if(request()->routeIs('admin.field-work', 'admin.travel-claims.*')) aria-current="page" @endif><x-ui.icon name="building" /> Attendance &amp; travel</a>
                        <a href="{{ route('admin.tasks.index') }}" @if(request()->routeIs('admin.tasks.*')) aria-current="page" @endif><x-ui.icon name="check" /> Tasks</a>
                        <a href="{{ route('admin.leads.index') }}" @if(request()->routeIs('admin.leads.index')) aria-current="page" @endif><x-ui.icon name="users" /> Leads</a>
                        @can('view-all-leads-reports')
                            <a href="{{ route('admin.campaigns.index') }}" @if(request()->routeIs('admin.campaigns.*')) aria-current="page" @endif><x-ui.icon name="check" /> Campaigns</a>
                        @endcan
                        <a href="{{ route('admin.analytics') }}" @if(request()->routeIs('admin.analytics', 'admin.funnel', 'admin.performance')) aria-current="page" @endif><x-ui.icon name="tune" /> Analytics</a>
                    @endcan
                    @canany(['view-all-leads-reports', 'manage-bonuses'])
                        <a href="{{ route(auth()->user()->can('view-all-leads-reports') ? 'admin.referrals.tree' : 'admin.bonuses.index') }}" @if(request()->routeIs('admin.referrals.*', 'admin.bonuses.*')) aria-current="page" @endif>
                            <x-ui.icon name="users" /> Referrals
                        </a>
                    @endcanany
                    @can('manage-test-drives')
                        <a href="{{ route('admin.test-drives.index') }}" @if(request()->routeIs('admin.test-drives.*')) aria-current="page" @endif>
                            <x-ui.icon name="stand" /> Test drives
                        </a>
                    @endcan
                </nav>
            </aside>
            <div class="app-body">
                <header class="workspace-header">
                    <span class="workspace-label">{{ auth()->user()->role->label() }}</span>
                    <div class="workspace-actions">
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button class="btn btn-outline" type="submit"><x-ui.icon name="logout" /> Sign out</button>
                        </form>
                    </div>
                </header>
    @else
        <div class="guest-shell">
            <header class="guest-header">
                <a class="brand" href="{{ route('dashboard') }}">CAI Mahindra<span>UDO</span></a>
            </header>
    @endauth
    <main class="main-content" id="main-content" tabindex="-1">
        <x-ui.feedback id="offline-notice" hidden>
            <strong>Connection unavailable.</strong> Reconnect, then try again.
        </x-ui.feedback>
        @if(session('success'))
            <x-ui.feedback type="success"><strong>{{ session('success') }}</strong></x-ui.feedback>
        @endif
        @if(isset($errors) && $errors->any() && ! request()->routeIs('login'))
            <x-ui.feedback type="error">
                <strong>Review the highlighted fields.</strong>
                <ul>
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-ui.feedback>
        @endif
        @yield('content')
    </main>
    @auth </div> @endauth
    </div>
</body>
</html>
