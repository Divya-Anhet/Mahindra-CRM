@props(['name'])

<svg {{ $attributes->class('icon') }} aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
    @switch($name)
        @case('home')
            <path d="m3 10 9-7 9 7v10H3zM9 20v-7h6v7"/>
            @break
        @case('users')
            <circle cx="10" cy="8" r="3"/><path d="M4 20v-2a6 6 0 0 1 12 0v2m0-15a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 4v2"/>
            @break
        @case('building')
            <path d="M4 21V8l8-5 8 5v13H4Zm5 0v-5h6v5M8 11h1m3 0h1m3 0h1"/>
            @break
        @case('stand')
            <path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/>
            @break
        @case('tune')
            <path d="M3 6h3m4 0h11M3 12h11m4 0h3M3 18h6m4 0h8"/><circle cx="8" cy="6" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="11" cy="18" r="2"/>
            @break
        @case('logout')
            <path d="M10 4H4v16h6M8 12h12m-4-4 4 4-4 4"/>
            @break
        @case('plus')
            <path d="M12 5v14M5 12h14"/>
            @break
        @case('right')
            <path d="M4 12h16m-6-6 6 6-6 6"/>
            @break
        @case('left')
            <path d="M20 12H4m6-6-6 6 6 6"/>
            @break
        @case('check')
            <circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>
            @break
        @case('search')
            <circle cx="10" cy="10" r="5.5"/><path d="m14 14 5 5"/>
            @break
        @default
            <circle cx="12" cy="12" r="9"/><path d="M12 7v5m0 4h.01"/>
    @endswitch
</svg>
