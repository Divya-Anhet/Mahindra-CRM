<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · CAI Mahindra UDO</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <script src="{{ asset('js/ui.js') }}?v={{ filemtime(public_path('js/ui.js')) }}" defer></script>
</head>
<body>
    <a href="#main-content" class="skip-link">Skip to content</a>
    <div class="guest-shell">
        <header class="guest-header">
            <span class="brand">CAI Mahindra<span>UDO</span></span>
            @if((config('udo.sales_contact') || config('udo.service_contact') || config('udo.website_sales_assignee_id')) && ! request()->routeIs('public.assistance'))
                <a href="{{ route('public.assistance') }}">Sales and service help</a>
            @endif
        </header>
        <main class="main-content" id="main-content" tabindex="-1">
            <x-ui.feedback id="offline-notice" hidden>
                <strong>Connection unavailable.</strong> Reconnect, then try again.
            </x-ui.feedback>
            @if(isset($errors) && $errors->any())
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
    </div>
</body>
</html>
