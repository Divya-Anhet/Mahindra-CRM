@props([
    'lat' => null,
    'lng' => null,
    'radiusMetres' => null,
    'radiusLabel' => 'Attendance geofence radius',
    'entityLabel' => 'showroom',
    'targetsUrl' => null,
    'searchPlaceholder' => 'Search place, showroom or road (e.g. CAI Mahindra Coimbatore)',
])
@php
    $hasCoords = $lat !== null && $lat !== '' && $lng !== null && $lng !== '';
    $radiusValue = is_numeric($radiusMetres) && (float) $radiusMetres > 0 ? (float) $radiusMetres : 0;
    $formattedRadius = $radiusValue >= 1000
        ? rtrim(rtrim(number_format($radiusValue / 1000, 2, '.', ''), '0'), '.').' km'
        : ($radiusValue > 0 ? round($radiusValue).' m' : null);
    $tileUrl = trim((string) config('udo.map.tile_url', ''));
    $attribution = trim((string) config('udo.map.attribution', '© OpenStreetMap contributors'));
    $attributionUrl = trim((string) config('udo.map.attribution_url', 'https://www.openstreetmap.org/copyright'));
    $geocodeEnabled = (bool) config('udo.map.geocoder_enabled', false)
        && trim((string) config('udo.map.geocoder_url', '')) !== '';
    $geocodeUrl = $geocodeEnabled ? route('admin.map.geocode') : '';
@endphp

<div class="geo-picker span-all"
    data-geofence-picker
    data-radius-metres="{{ $radiusValue }}"
    data-entity-label="{{ $entityLabel }}"
    data-tile-url="{{ $tileUrl }}"
    data-geocode-url="{{ $geocodeUrl }}">
    <div class="geo-picker__header">
        <div>
            <h3>Geofence map pin</h3>
            <p class="muted">
                @if($geocodeEnabled)
                    Search for the {{ $entityLabel }} address, paste a Google Maps link or coordinates, or click directly on the map building to place the pin — works on any laptop without GPS.
                @else
                    Paste a Google Maps link or coordinates, or click directly on the map building to place the {{ $entityLabel }} pin — works on any laptop without GPS.
                @endif
            </p>
        </div>
        <div class="geo-picker__radius-chip">
            @if($formattedRadius)
                <x-ui.badge tone="positive">{{ $radiusLabel }}: {{ $formattedRadius }}</x-ui.badge>
            @else
                <x-ui.badge tone="warning">{{ $radiusLabel }}: Not set</x-ui.badge>
            @endif
            @if($targetsUrl)
                <a class="geo-picker__radius-link" href="{{ $targetsUrl }}">Change radius</a>
            @endif
        </div>
    </div>

    <div class="geo-picker__tools">
        @if($geocodeEnabled)
            <div class="geo-picker__tool-row">
                <label class="skip-link" for="geo-search-{{ $entityLabel }}">Search place or address</label>
                <input id="geo-search-{{ $entityLabel }}"
                    type="search"
                    data-geo-search-input
                    placeholder="{{ $searchPlaceholder }}"
                    autocomplete="off">
                <button class="btn btn-outline" type="button" data-geo-search-btn>Search map</button>
            </div>
            <ul class="geo-results" data-geo-results hidden aria-label="Map search matches"></ul>
        @endif

        <div class="geo-picker__tool-row">
            <label class="skip-link" for="geo-paste-{{ $entityLabel }}">Paste Google Maps link or coordinates</label>
            <input id="geo-paste-{{ $entityLabel }}"
                type="text"
                data-geo-paste-input
                placeholder="Paste Google Maps link or lat, lng (e.g. 11.016842, 76.955814)"
                autocomplete="off">
            <button class="btn btn-outline" type="button" data-geo-paste-btn>Apply</button>
        </div>
    </div>

    @if($tileUrl !== '')
        <div class="geo-map" data-geo-map tabindex="0" role="application" aria-label="Interactive {{ $entityLabel }} geofence map. Drag or use arrow keys to pan, click or press Enter to drop pin, press plus or minus to zoom.">
            <div class="geo-map__tiles" data-geo-tiles></div>
            <div class="geo-map__crosshair" aria-hidden="true"></div>
            <div class="geo-map__circle" data-geo-circle hidden aria-hidden="true"></div>
            <div class="geo-map__pin" data-geo-pin hidden aria-hidden="true">
                <svg viewBox="0 0 28 36" width="28" height="36" focusable="false">
                    <path d="M14 1C6.82 1 1 6.82 1 14c0 9.75 13 21 13 21s13-11.25 13-21C27 6.82 21.18 1 14 1z" fill="#bd1732" stroke="#ffffff" stroke-width="2"/>
                    <circle cx="14" cy="14" r="5" fill="#ffffff"/>
                </svg>
            </div>
            <div class="geo-map__controls">
                <button type="button" class="geo-map__ctrl-btn" data-geo-zoom-in aria-label="Zoom in" title="Zoom in">+</button>
                <button type="button" class="geo-map__ctrl-btn" data-geo-zoom-out aria-label="Zoom out" title="Zoom out">&minus;</button>
                <button type="button" class="geo-map__ctrl-btn" data-geo-center-pin aria-label="Center on pin" title="Center on pin" @disabled(! $hasCoords)>&#9678;</button>
            </div>
            <div class="geo-map__hud" data-geo-hud>
                @if($hasCoords)
                    Pin: {{ number_format((float) $lat, 6, '.', '') }}, {{ number_format((float) $lng, 6, '.', '') }}@if($formattedRadius) &middot; Geofence radius: {{ $formattedRadius }}@endif
                @else
                    Click anywhere on the map or paste coordinates above to drop the {{ $entityLabel }} pin.
                @endif
            </div>
            @if($attribution !== '')
                <div class="geo-map__attrib">
                    @if($attributionUrl !== '')
                        <a href="{{ $attributionUrl }}" target="_blank" rel="noopener noreferrer">{{ $attribution }}</a>
                    @else
                        {{ $attribution }}
                    @endif
                </div>
            @endif
        </div>
    @else
        <p class="muted">Map tiles are disabled in server configuration. Paste Google Maps coordinates or enter Latitude and Longitude below.</p>
    @endif

    <p class="geo-picker__status" data-geo-status role="status" aria-live="polite" hidden></p>

    <div class="geo-picker__actions">
        <button class="btn btn-outline" type="button" data-geo-locate-btn>Use my current location</button>
        <a class="btn btn-outline"
            data-geo-open-maps
            href="{{ $hasCoords ? 'https://www.google.com/maps/search/?api=1&query='.urlencode($lat.','.$lng) : '#' }}"
            target="_blank"
            rel="noopener noreferrer"
            @if(! $hasCoords) hidden @endif>Verify on Google Maps</a>
        <button class="btn btn-outline" type="button" data-geo-clear-btn @if(! $hasCoords) hidden @endif>Clear pin</button>
    </div>
</div>
@once
    <script src="{{ asset('js/geofence-picker.js') }}" defer></script>
@endonce
