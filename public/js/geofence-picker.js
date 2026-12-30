(function (root) {
    'use strict';

    var TILE_SIZE = 256;
    var MIN_ZOOM = 5;
    var MAX_ZOOM = 19;
    var DEFAULT_CENTER = { lat: 11.1271, lng: 78.6569, zoom: 7 }; // Tamil Nadu overview
    var SEARCH_MIN_INTERVAL_MS = 1100; // Nominatim usage policy: max 1 req/s
    var SEARCH_TIMEOUT_MS = 10000;
    var SEARCH_CACHE_KEY = 'udo_geofence_search_cache_v1';
    var SEARCH_CACHE_MAX = 40;
    var lastSearchRequestAt = 0;
    var memorySearchCache = new Map();

    function readSearchCache(normalizedQuery) {
        if (memorySearchCache.has(normalizedQuery)) {
            return memorySearchCache.get(normalizedQuery);
        }
        try {
            if (typeof sessionStorage !== 'undefined') {
                var raw = sessionStorage.getItem(SEARCH_CACHE_KEY);
                if (raw) {
                    var parsed = JSON.parse(raw);
                    if (parsed && Array.isArray(parsed[normalizedQuery])) {
                        memorySearchCache.set(normalizedQuery, parsed[normalizedQuery]);
                        return parsed[normalizedQuery];
                    }
                }
            }
        } catch (_err) {
            // Ignore storage quota or private-browsing errors.
        }
        return null;
    }

    function writeSearchCache(normalizedQuery, items) {
        memorySearchCache.set(normalizedQuery, items);
        try {
            if (typeof sessionStorage !== 'undefined') {
                var raw = sessionStorage.getItem(SEARCH_CACHE_KEY);
                var store = raw ? JSON.parse(raw) : {};
                if (!store || typeof store !== 'object') {
                    store = {};
                }
                var keys = Object.keys(store);
                while (keys.length >= SEARCH_CACHE_MAX) {
                    delete store[keys.shift()];
                }
                store[normalizedQuery] = items;
                sessionStorage.setItem(SEARCH_CACHE_KEY, JSON.stringify(store));
            }
        } catch (_err) {
            // Ignore storage quota or private-browsing errors.
        }
    }

    function clampLat(lat) {
        return Math.max(-85.05112878, Math.min(85.05112878, lat));
    }

    function normalizeLng(lng) {
        var wrapped = ((lng + 180) % 360 + 360) % 360 - 180;
        return wrapped === -180 && lng > 0 ? 180 : wrapped;
    }

    function latLngToWorld(lat, lng, zoom) {
        var scale = TILE_SIZE * Math.pow(2, zoom);
        var clamped = clampLat(lat);
        var sinLat = Math.sin((clamped * Math.PI) / 180);
        var x = ((lng + 180) / 360) * scale;
        var y = (0.5 - Math.log((1 + sinLat) / (1 - sinLat)) / (4 * Math.PI)) * scale;
        return { x: x, y: y };
    }

    function worldToLatLng(x, y, zoom) {
        var scale = TILE_SIZE * Math.pow(2, zoom);
        var lng = normalizeLng((x / scale) * 360 - 180);
        var n = Math.PI - (2 * Math.PI * y) / scale;
        var lat = (180 / Math.PI) * Math.atan(0.5 * (Math.exp(n) - Math.exp(-n)));
        return { lat: clampLat(lat), lng: lng };
    }

    function metresPerPixel(lat, zoom) {
        return (156543.03392 * Math.cos((clampLat(lat) * Math.PI) / 180)) / Math.pow(2, zoom);
    }

    function geofenceRadiusPx(radiusMetres, lat, zoom) {
        if (!Number.isFinite(radiusMetres) || radiusMetres <= 0) {
            return 0;
        }
        var mpp = metresPerPixel(lat, zoom);
        return mpp > 0 ? radiusMetres / mpp : 0;
    }

    function isValidPair(lat, lng) {
        return (
            Number.isFinite(lat) &&
            Number.isFinite(lng) &&
            lat >= -90 &&
            lat <= 90 &&
            lng >= -180 &&
            lng <= 180
        );
    }

    /**
     * Parses raw "lat, lng" strings or Google Maps URLs into { lat, lng }.
     * Prioritizes exact place pin (!3d...!4d...) over viewport (@lat,lng).
     */
    function parseCoordinates(raw) {
        if (typeof raw !== 'string') {
            return null;
        }
        var text = raw.trim();
        if (!text) {
            return null;
        }
        var decoded = text;
        try {
            decoded = decodeURIComponent(text);
        } catch (_err) {
            decoded = text;
        }
        // Strip optional enclosing parentheses like "(11.0168, 76.9558)".
        var stripped = decoded.replace(/^\(\s*/, '').replace(/\s*\)$/, '');

        var patterns = [
            /!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/,
            /[?&](?:q|ll|query|destination)=(?:loc:)?(-?\d+(?:\.\d+)?)[,\s+]+(-?\d+(?:\.\d+)?)/i,
            /@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/,
            /^\s*(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)\s*$/
        ];

        for (var i = 0; i < patterns.length; i += 1) {
            var match = stripped.match(patterns[i]);
            if (match) {
                var lat = parseFloat(match[1]);
                var lng = parseFloat(match[2]);
                if (isValidPair(lat, lng)) {
                    return {
                        lat: Number(lat.toFixed(7)),
                        lng: Number(lng.toFixed(7))
                    };
                }
            }
        }

        return null;
    }

    function formatRadius(metres) {
        if (!Number.isFinite(metres) || metres <= 0) {
            return '';
        }
        if (metres >= 1000) {
            var km = metres / 1000;
            return (km % 1 === 0 ? km.toFixed(0) : km.toFixed(2).replace(/0+$/, '').replace(/\.$/, '')) + ' km';
        }
        return Math.round(metres) + ' m';
    }

    function mountPicker(container) {
        var form = container.closest('form') || document;
        var latInput = form.querySelector('input[name="lat"]');
        var lngInput = form.querySelector('input[name="lng"]');
        if (!latInput || !lngInput) {
            return;
        }

        var radiusMetres = parseFloat(container.getAttribute('data-radius-metres') || '0');
        if (!Number.isFinite(radiusMetres) || radiusMetres <= 0) {
            radiusMetres = 0;
        }
        var entityLabel = container.getAttribute('data-entity-label') || 'location';
        var tileUrlTemplate = (container.getAttribute('data-tile-url') || '').trim();
        var geocodeUrl = (container.getAttribute('data-geocode-url') || '').trim();

        var mapEl = container.querySelector('[data-geo-map]');
        var tilesEl = container.querySelector('[data-geo-tiles]');
        var circleEl = container.querySelector('[data-geo-circle]');
        var pinEl = container.querySelector('[data-geo-pin]');
        var hudEl = container.querySelector('[data-geo-hud]');
        var statusEl = container.querySelector('[data-geo-status]');
        var searchInput = container.querySelector('[data-geo-search-input]');
        var searchBtn = container.querySelector('[data-geo-search-btn]');
        var resultsEl = container.querySelector('[data-geo-results]');
        var pasteInput = container.querySelector('[data-geo-paste-input]');
        var pasteBtn = container.querySelector('[data-geo-paste-btn]');
        var locateBtn = container.querySelector('[data-geo-locate-btn]');
        var openMapsLink = container.querySelector('[data-geo-open-maps]');
        var clearBtn = container.querySelector('[data-geo-clear-btn]');
        var zoomInBtn = container.querySelector('[data-geo-zoom-in]');
        var zoomOutBtn = container.querySelector('[data-geo-zoom-out]');
        var centerPinBtn = container.querySelector('[data-geo-center-pin]');

        var state = {
            centerLat: DEFAULT_CENTER.lat,
            centerLng: DEFAULT_CENTER.lng,
            zoom: DEFAULT_CENTER.zoom,
            pin: null
        };

        var tileCache = new Map();
        var tileErrorShown = false;

        function setStatus(message, isError) {
            if (!statusEl) {
                return;
            }
            if (!message) {
                statusEl.textContent = '';
                statusEl.hidden = true;
                statusEl.classList.remove('geo-picker__status--error');
                return;
            }
            statusEl.textContent = message;
            statusEl.hidden = false;
            statusEl.classList.toggle('geo-picker__status--error', Boolean(isError));
        }

        function readInputs() {
            var latRaw = latInput.value.trim();
            var lngRaw = lngInput.value.trim();
            if (!latRaw || !lngRaw) {
                return null;
            }
            var lat = parseFloat(latRaw);
            var lng = parseFloat(lngRaw);
            return isValidPair(lat, lng) ? { lat: lat, lng: lng } : null;
        }

        function writeInputs(pin) {
            if (pin) {
                latInput.value = pin.lat.toFixed(7);
                lngInput.value = pin.lng.toFixed(7);
            } else {
                latInput.value = '';
                lngInput.value = '';
            }
            latInput.dispatchEvent(new Event('change', { bubbles: true }));
            lngInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        function updateControls() {
            if (openMapsLink) {
                if (state.pin) {
                    openMapsLink.href =
                        'https://www.google.com/maps/search/?api=1&query=' +
                        encodeURIComponent(state.pin.lat.toFixed(7) + ',' + state.pin.lng.toFixed(7));
                    openMapsLink.hidden = false;
                } else {
                    openMapsLink.hidden = true;
                }
            }
            if (clearBtn) {
                clearBtn.hidden = !state.pin;
            }
            if (centerPinBtn) {
                centerPinBtn.disabled = !state.pin;
            }
            if (zoomInBtn) {
                zoomInBtn.disabled = state.zoom >= MAX_ZOOM;
            }
            if (zoomOutBtn) {
                zoomOutBtn.disabled = state.zoom <= MIN_ZOOM;
            }
            if (hudEl) {
                if (!state.pin) {
                    hudEl.textContent = 'Click anywhere on the map or search above to drop the ' + entityLabel + ' pin.';
                } else if (radiusMetres > 0) {
                    hudEl.textContent =
                        'Pin: ' +
                        state.pin.lat.toFixed(6) +
                        ', ' +
                        state.pin.lng.toFixed(6) +
                        ' · Geofence radius: ' +
                        formatRadius(radiusMetres);
                } else {
                    hudEl.textContent =
                        'Pin: ' +
                        state.pin.lat.toFixed(6) +
                        ', ' +
                        state.pin.lng.toFixed(6) +
                        ' · Radius not set yet';
                }
            }
        }

        function render() {
            if (!mapEl || !tilesEl) {
                return;
            }
            var width = mapEl.clientWidth || 640;
            var height = mapEl.clientHeight || 340;
            var centerWorld = latLngToWorld(state.centerLat, state.centerLng, state.zoom);
            var topLeftX = centerWorld.x - width / 2;
            var topLeftY = centerWorld.y - height / 2;

            var minTileX = Math.floor(topLeftX / TILE_SIZE);
            var maxTileX = Math.floor((topLeftX + width) / TILE_SIZE);
            var minTileY = Math.floor(topLeftY / TILE_SIZE);
            var maxTileY = Math.floor((topLeftY + height) / TILE_SIZE);
            var tileCount = Math.pow(2, state.zoom);

            var activeKeys = new Set();
            for (var tx = minTileX; tx <= maxTileX; tx += 1) {
                for (var ty = minTileY; ty <= maxTileY; ty += 1) {
                    if (ty < 0 || ty >= tileCount) {
                        continue;
                    }
                    var wrappedX = ((tx % tileCount) + tileCount) % tileCount;
                    var key = state.zoom + '/' + wrappedX + '/' + ty + ':' + tx;
                    activeKeys.add(key);

                    var img = tileCache.get(key);
                    if (!img && tileUrlTemplate) {
                        img = document.createElement('img');
                        img.className = 'geo-map__tile';
                        img.alt = '';
                        img.decoding = 'async';
                        img.draggable = false;
                        img.referrerPolicy = 'origin';
                        img.src = tileUrlTemplate
                            .replace('{z}', String(state.zoom))
                            .replace('{x}', String(wrappedX))
                            .replace('{y}', String(ty));
                        img.addEventListener('load', function () {
                            if (tileErrorShown) {
                                tileErrorShown = false;
                                setStatus('', false);
                            }
                        });
                        img.addEventListener('error', function () {
                            if (!tileErrorShown) {
                                tileErrorShown = true;
                                setStatus(
                                    'Map tiles could not load right now. You can still paste Google Maps coordinates or enter Latitude and Longitude below.',
                                    true
                                );
                            }
                        });
                        tileCache.set(key, img);
                        tilesEl.appendChild(img);
                    }
            if (img) {
                        img.style.transform =
                            'translate(' +
                            Math.round(tx * TILE_SIZE - topLeftX) +
                            'px, ' +
                            Math.round(ty * TILE_SIZE - topLeftY) +
                            'px)';
                    }
                }
            }

            tileCache.forEach(function (img, key) {
                if (!activeKeys.has(key)) {
                    img.remove();
                    tileCache.delete(key);
                }
            });

            if (state.pin) {
                var pinWorld = latLngToWorld(state.pin.lat, state.pin.lng, state.zoom);
                var pinX = pinWorld.x - topLeftX;
                var pinY = pinWorld.y - topLeftY;
                if (pinEl) {
                    pinEl.hidden = false;
                    pinEl.style.transform = 'translate(' + pinX + 'px, ' + pinY + 'px)';
                }
                if (circleEl) {
                    var pxRadius = geofenceRadiusPx(radiusMetres, state.pin.lat, state.zoom);
                    if (pxRadius >= 2 && pxRadius <= 4000) {
                        circleEl.hidden = false;
                        circleEl.style.width = pxRadius * 2 + 'px';
                        circleEl.style.height = pxRadius * 2 + 'px';
                        circleEl.style.transform =
                            'translate(' + (pinX - pxRadius) + 'px, ' + (pinY - pxRadius) + 'px)';
                    } else {
                        circleEl.hidden = true;
                    }
                }
            } else {
                if (pinEl) {
                    pinEl.hidden = true;
                }
                if (circleEl) {
                    circleEl.hidden = true;
                }
            }

            updateControls();
        }

        function setPin(lat, lng, options) {
            var opts = options || {};
            state.pin = { lat: Number(lat.toFixed(7)), lng: Number(lng.toFixed(7)) };
            if (opts.center !== false) {
                state.centerLat = state.pin.lat;
                state.centerLng = state.pin.lng;
            }
            if (typeof opts.zoom === 'number') {
                state.zoom = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, opts.zoom));
            }
            if (opts.updateInputs !== false) {
                writeInputs(state.pin);
            }
            render();
        }

        function setZoom(nextZoom, anchorPxX, anchorPxY) {
            var clamped = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, nextZoom));
            if (clamped === state.zoom) {
                return;
            }
            if (typeof anchorPxX === 'number' && typeof anchorPxY === 'number' && mapEl) {
                var width = mapEl.clientWidth || 640;
                var height = mapEl.clientHeight || 340;
                var centerWorld = latLngToWorld(state.centerLat, state.centerLng, state.zoom);
                var anchorWorldX = centerWorld.x - width / 2 + anchorPxX;
                var anchorWorldY = centerWorld.y - height / 2 + anchorPxY;
                var anchorLatLng = worldToLatLng(anchorWorldX, anchorWorldY, state.zoom);
                state.zoom = clamped;
                var newAnchorWorld = latLngToWorld(anchorLatLng.lat, anchorLatLng.lng, state.zoom);
                var newCenterWorldX = newAnchorWorld.x - anchorPxX + width / 2;
                var newCenterWorldY = newAnchorWorld.y - anchorPxY + height / 2;
                var newCenter = worldToLatLng(newCenterWorldX, newCenterWorldY, state.zoom);
                state.centerLat = newCenter.lat;
                state.centerLng = newCenter.lng;
            } else {
                state.zoom = clamped;
            }
            render();
        }

        // Pointer drag-to-pan and click-to-drop-pin
        var drag = null;
        if (mapEl) {
            mapEl.addEventListener('pointerdown', function (event) {
                if (event.button !== 0 || event.target.closest('button')) {
                    return;
                }
                mapEl.setPointerCapture(event.pointerId);
                drag = {
                    pointerId: event.pointerId,
                    startX: event.clientX,
                    startY: event.clientY,
                    startCenter: latLngToWorld(state.centerLat, state.centerLng, state.zoom),
                    moved: false
                };
                mapEl.classList.add('geo-map--dragging');
            });

            mapEl.addEventListener('pointermove', function (event) {
                if (!drag || event.pointerId !== drag.pointerId) {
                    return;
                }
                var dx = event.clientX - drag.startX;
                var dy = event.clientY - drag.startY;
                if (Math.hypot(dx, dy) > 5) {
                    drag.moved = true;
                }
                if (drag.moved) {
                    var nextCenter = worldToLatLng(
                        drag.startCenter.x - dx,
                        drag.startCenter.y - dy,
                        state.zoom
                    );
                    state.centerLat = nextCenter.lat;
                    state.centerLng = nextCenter.lng;
                    render();
                }
            });

            var endPointer = function (event) {
                if (!drag || event.pointerId !== drag.pointerId) {
                    return;
                }
                var wasDrag = drag.moved;
                drag = null;
                mapEl.classList.remove('geo-map--dragging');
                if (mapEl.hasPointerCapture(event.pointerId)) {
                    mapEl.releasePointerCapture(event.pointerId);
                }
                if (!wasDrag && event.type === 'pointerup') {
                    var rect = mapEl.getBoundingClientRect();
                    var pxX = event.clientX - rect.left;
                    var pxY = event.clientY - rect.top;
                    var centerWorld = latLngToWorld(state.centerLat, state.centerLng, state.zoom);
                    var worldX = centerWorld.x - rect.width / 2 + pxX;
                    var worldY = centerWorld.y - rect.height / 2 + pxY;
                    var point = worldToLatLng(worldX, worldY, state.zoom);
                    setPin(point.lat, point.lng, { center: false });
                    setStatus(
                        'Pin placed at ' +
                            point.lat.toFixed(6) +
                            ', ' +
                            point.lng.toFixed(6) +
                            '. Click Save to apply.',
                        false
                    );
                }
            };

            mapEl.addEventListener('pointerup', endPointer);
            mapEl.addEventListener('pointercancel', endPointer);

            mapEl.addEventListener(
                'wheel',
                function (event) {
                    if (!event.ctrlKey && document.activeElement !== mapEl) {
                        return;
                    }
                    event.preventDefault();
                    var rect = mapEl.getBoundingClientRect();
                    setZoom(
                        state.zoom + (event.deltaY < 0 ? 1 : -1),
                        event.clientX - rect.left,
                        event.clientY - rect.top
                    );
                },
                { passive: false }
            );

            mapEl.addEventListener('keydown', function (event) {
                var panStep = 48;
                if (event.key === '+' || event.key === '=') {
                    event.preventDefault();
                    setZoom(state.zoom + 1);
                } else if (event.key === '-' || event.key === '_') {
                    event.preventDefault();
                    setZoom(state.zoom - 1);
                } else if (
                    event.key === 'ArrowUp' ||
                    event.key === 'ArrowDown' ||
                    event.key === 'ArrowLeft' ||
                    event.key === 'ArrowRight'
                ) {
                    event.preventDefault();
                    var world = latLngToWorld(state.centerLat, state.centerLng, state.zoom);
                    var dx = event.key === 'ArrowRight' ? panStep : event.key === 'ArrowLeft' ? -panStep : 0;
                    var dy = event.key === 'ArrowDown' ? panStep : event.key === 'ArrowUp' ? -panStep : 0;
                    var next = worldToLatLng(world.x + dx, world.y + dy, state.zoom);
                    state.centerLat = next.lat;
                    state.centerLng = next.lng;
                    render();
                } else if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    setPin(state.centerLat, state.centerLng, { center: false });
                    setStatus(
                        'Pin placed at ' +
                            state.centerLat.toFixed(6) +
                            ', ' +
                            state.centerLng.toFixed(6) +
                            '. Click Save to apply.',
                        false
                    );
                }
            });
        }

        if (zoomInBtn) {
            zoomInBtn.addEventListener('click', function () {
                setZoom(state.zoom + 1);
            });
        }
        if (zoomOutBtn) {
            zoomOutBtn.addEventListener('click', function () {
                setZoom(state.zoom - 1);
            });
        }
        if (centerPinBtn) {
            centerPinBtn.addEventListener('click', function () {
                if (state.pin) {
                    state.centerLat = state.pin.lat;
                    state.centerLng = state.pin.lng;
                    if (state.zoom < 16) {
                        state.zoom = 17;
                    }
                    render();
                }
            });
        }

        function renderSearchResults(query, items) {
            if (!Array.isArray(items) || items.length === 0) {
                setStatus(
                    'No places found for "' +
                        query +
                        '". Try a broader road/city name or paste coordinates from Google Maps.',
                    true
                );
                return;
            }
            setStatus('Select a match below to place the pin, then fine-tune by clicking on the building.', false);
            items.forEach(function (item) {
                var lat = parseFloat(item.lat);
                var lng = parseFloat(item.lon);
                if (!isValidPair(lat, lng)) {
                    return;
                }
                var li = document.createElement('li');
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'geo-results__btn';
                btn.textContent = item.display_name || lat.toFixed(6) + ', ' + lng.toFixed(6);
                btn.addEventListener('click', function () {
                    resultsEl.hidden = true;
                    resultsEl.innerHTML = '';
                    setPin(lat, lng, { zoom: 17 });
                    setStatus(
                        'Pin placed at ' +
                            lat.toFixed(6) +
                            ', ' +
                            lng.toFixed(6) +
                            '. Click directly on the building to fine-tune, then click Save.',
                        false
                    );
                });
                li.appendChild(btn);
                resultsEl.appendChild(li);
            });
            resultsEl.hidden = resultsEl.children.length === 0;
        }

        // Place search via server-side Laravel geocoding proxy (application-wide rate limit & shared cache)
        function runSearch() {
            if (!searchInput || !resultsEl || !geocodeUrl) {
                return;
            }
            var query = searchInput.value.trim();
            if (!query) {
                setStatus('Enter a showroom name, street, city or pincode to search.', true);
                return;
            }
            // If the user typed or pasted coordinates directly into the search bar, apply immediately.
            var parsed = parseCoordinates(query);
            if (parsed) {
                resultsEl.hidden = true;
                resultsEl.innerHTML = '';
                setPin(parsed.lat, parsed.lng, { zoom: 17 });
                setStatus('Pin moved to ' + parsed.lat.toFixed(6) + ', ' + parsed.lng.toFixed(6) + '.', false);
                return;
            }

            resultsEl.hidden = true;
            resultsEl.innerHTML = '';

            var normalizedQuery = query.toLowerCase().replace(/\s+/g, ' ');
            var cached = readSearchCache(normalizedQuery);
            if (cached !== null) {
                renderSearchResults(query, cached);
                return;
            }

            var now = Date.now();
            if (now - lastSearchRequestAt < SEARCH_MIN_INTERVAL_MS) {
                setStatus('Please wait a moment before running another map search.', true);
                return;
            }
            lastSearchRequestAt = now;

            if (searchBtn) {
                searchBtn.disabled = true;
            }
            setStatus('Searching map locations…', false);

            var separator = geocodeUrl.indexOf('?') === -1 ? '?' : '&';
            var url = geocodeUrl + separator + 'q=' + encodeURIComponent(query);

            var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            var timeoutId = controller
                ? setTimeout(function () {
                      controller.abort();
                  }, SEARCH_TIMEOUT_MS)
                : null;

            fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller ? controller.signal : undefined
            })
                .then(function (response) {
                    return response
                        .json()
                        .catch(function () {
                            return null;
                        })
                        .then(function (body) {
                            if (!response.ok) {
                                var serverMessage =
                                    (body &&
                                        body.errors &&
                                        body.errors.q &&
                                        body.errors.q[0]) ||
                                    (body && body.message) ||
                                    'Place search is unavailable right now. Click directly on the map or paste coordinates from Google Maps.';
                                throw new Error(serverMessage);
                            }
                            return body && Array.isArray(body.data) ? body.data : [];
                        });
                })
                .then(function (items) {
                    var safeItems = items.map(function (item) {
                        return {
                            lat: item.lat,
                            lon: item.lon,
                            display_name: item.display_name
                        };
                    });
                    writeSearchCache(normalizedQuery, safeItems);
                    renderSearchResults(query, safeItems);
                })
                .catch(function (err) {
                    var message =
                        err && err.name !== 'AbortError' && err.message
                            ? err.message
                            : 'Place search is unavailable right now. Click directly on the map or paste coordinates from Google Maps.';
                    setStatus(message, true);
                })
                .finally(function () {
                    if (timeoutId !== null) {
                        clearTimeout(timeoutId);
                    }
                    if (searchBtn) {
                        searchBtn.disabled = false;
                    }
                });
        }

        if (searchBtn) {
            searchBtn.addEventListener('click', runSearch);
        }
        if (searchInput) {
            searchInput.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    runSearch();
                }
            });
        }

        // Paste Google Maps link or lat, lng
        function applyPaste() {
            if (!pasteInput) {
                return;
            }
            var parsed = parseCoordinates(pasteInput.value);
            if (!parsed) {
                setStatus(
                    'Could not read coordinates. Paste a Google Maps URL or "latitude, longitude" such as 11.016842, 76.955814.',
                    true
                );
                return;
            }
            setPin(parsed.lat, parsed.lng, { zoom: 17 });
            setStatus(
                'Coordinates applied (' +
                    parsed.lat.toFixed(6) +
                    ', ' +
                    parsed.lng.toFixed(6) +
                    '). Verify the red pin on the map, then click Save.',
                false
            );
        }

        if (pasteBtn) {
            pasteBtn.addEventListener('click', applyPaste);
        }
        if (pasteInput) {
            pasteInput.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    applyPaste();
                }
            });
            pasteInput.addEventListener('paste', function () {
                setTimeout(function () {
                    if (parseCoordinates(pasteInput.value)) {
                        applyPaste();
                    }
                }, 0);
            });
        }

        // Current device location (best used on phone at showroom; warns on rough laptop Wi-Fi fix)
        if (locateBtn) {
            locateBtn.addEventListener('click', function () {
                if (!navigator.geolocation) {
                    setStatus('This browser does not support location lookup. Search or click on the map instead.', true);
                    return;
                }
                locateBtn.disabled = true;
                setStatus('Reading device location…', false);
                navigator.geolocation.getCurrentPosition(
                    function (position) {
                        locateBtn.disabled = false;
                        var lat = position.coords.latitude;
                        var lng = position.coords.longitude;
                        var acc = Math.round(position.coords.accuracy || 0);
                        setPin(lat, lng, { zoom: acc > 500 ? 15 : 17 });
                        if (acc > 150) {
                            setStatus(
                                'Browser returned a rough location (±' +
                                    acc +
                                    ' m, typical on laptops without GPS). Click directly on the exact building on the map to adjust the pin.',
                                false
                            );
                        } else {
                            setStatus(
                                'Pin placed at your current location (±' + acc + ' m). Click Save to apply.',
                                false
                            );
                        }
                    },
                    function (err) {
                        locateBtn.disabled = false;
                        var reason =
                            err && err.code === 1
                                ? 'Location permission was denied.'
                                : 'Could not get a device location fix.';
                        setStatus(reason + ' Search for the address or click directly on the map instead.', true);
                    },
                    { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
                );
            });
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                state.pin = null;
                writeInputs(null);
                render();
                setStatus('Pin cleared. Click Save to remove the saved coordinates.', false);
            });
        }

        // Sync manual edits in Latitude / Longitude fields back to map
        var onManualInput = function () {
            var latRaw = latInput.value.trim();
            var lngRaw = lngInput.value.trim();
            var pair = readInputs();
            if (pair) {
                state.pin = pair;
                state.centerLat = pair.lat;
                state.centerLng = pair.lng;
                if (state.zoom < 14) {
                    state.zoom = 17;
                }
                setStatus('', false);
            } else {
                state.pin = null;
                if (latRaw !== '' && lngRaw !== '') {
                    setStatus('Latitude must be between -90 and 90 and Longitude between -180 and 180.', true);
                }
            }
            render();
        };
        latInput.addEventListener('change', onManualInput);
        lngInput.addEventListener('change', onManualInput);

        // Initialize from existing form values
        var initial = readInputs();
        if (initial) {
            state.pin = initial;
            state.centerLat = initial.lat;
            state.centerLng = initial.lng;
            state.zoom = radiusMetres >= 1500 ? 14 : 17;
        }
        render();

        if (typeof ResizeObserver !== 'undefined' && mapEl) {
            new ResizeObserver(function () {
                render();
            }).observe(mapEl);
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-geofence-picker]').forEach(mountPicker);
        });
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            parseCoordinates: parseCoordinates,
            latLngToWorld: latLngToWorld,
            worldToLatLng: worldToLatLng,
            metresPerPixel: metresPerPixel,
            geofenceRadiusPx: geofenceRadiusPx,
            formatRadius: formatRadius
        };
    } else {
        root.UdoGeofencePicker = {
            parseCoordinates: parseCoordinates,
            latLngToWorld: latLngToWorld,
            worldToLatLng: worldToLatLng,
            metresPerPixel: metresPerPixel,
            geofenceRadiusPx: geofenceRadiusPx
        };
    }
})(typeof window !== 'undefined' ? window : globalThis);
