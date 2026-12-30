<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Policy-compliant server-side geocoding proxy with application-wide rate limiting and shared caching.
 */
class MapGeocoder
{
    public const GLOBAL_RATE_SLOT_KEY = 'udo:map:geocode:global-slot';

    /**
     * @return array{results: list<array{lat: float, lon: float, display_name: string}>, cached: bool}
     */
    public function search(string $query): array
    {
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $query)));

        if (mb_strlen($normalized) < 2) {
            throw ValidationException::withMessages([
                'q' => 'Enter at least 2 characters for a showroom, street or city name.',
            ]);
        }

        if ($this->containsPersonalData($normalized)) {
            throw ValidationException::withMessages([
                'q' => 'Enter only a public place, showroom, road or city name. Do not include phone numbers or email addresses.',
            ]);
        }

        $endpoint = trim((string) config('udo.map.geocoder_url', ''));
        if (! config('udo.map.geocoder_enabled', false) || $endpoint === '') {
            throw new HttpException(503, 'Address search is disabled by server configuration. Click on the map or paste Google Maps coordinates instead.');
        }

        $country = trim((string) config('udo.map.geocoder_country', 'in'));
        $cacheKey = 'udo:map:geocode:'.hash('sha256', $endpoint.'|'.$country.'|'.$normalized);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['results' => $cached, 'cached' => true];
        }

        // Enforce <= 1 outbound request per second across the entire application (all sessions & workers).
        if (! Cache::add(self::GLOBAL_RATE_SLOT_KEY, 1, 2)) {
            throw new HttpException(429, 'Map search is limited to one request per second across the CRM. Wait a moment and try again.');
        }

        $userAgent = trim((string) config('udo.map.geocoder_user_agent', 'CAI-Mahindra-UDO-CRM/1.0'));
        if ($userAgent === '') {
            $userAgent = 'CAI-Mahindra-UDO-CRM/1.0';
        }

        $params = [
            'format' => 'jsonv2',
            'limit' => 5,
            'q' => $normalized,
        ];
        if ($country !== '') {
            $params['countrycodes'] = $country;
        }

        try {
            $response = Http::timeout(8)
                ->withHeaders([
                    'User-Agent' => $userAgent,
                    'Accept' => 'application/json',
                    'Accept-Language' => 'en',
                ])
                ->get($endpoint, $params);
        } catch (ConnectionException) {
            throw new HttpException(503, 'Place search is unavailable right now. Click directly on the map or paste coordinates from Google Maps.');
        }

        if (! $response->successful()) {
            throw new HttpException(503, 'Place search is unavailable right now. Click directly on the map or paste coordinates from Google Maps.');
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new HttpException(503, 'Place search returned an unexpected response. Click directly on the map or paste coordinates from Google Maps.');
        }

        $results = [];
        foreach (array_slice($payload, 0, 5) as $item) {
            if (! is_array($item) || ! isset($item['lat'], $item['lon'])) {
                continue;
            }
            if (! is_numeric($item['lat']) || ! is_numeric($item['lon'])) {
                continue;
            }
            $lat = (float) $item['lat'];
            $lon = (float) $item['lon'];
            if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
                continue;
            }
            $displayName = trim((string) ($item['display_name'] ?? ''));
            $results[] = [
                'lat' => round($lat, 7),
                'lon' => round($lon, 7),
                'display_name' => $displayName !== '' ? mb_substr($displayName, 0, 250) : sprintf('%.6f, %.6f', $lat, $lon),
            ];
        }

        $ttl = max(300, (int) config('udo.map.geocoder_cache_seconds', 604800));
        Cache::put($cacheKey, $results, $ttl);

        return ['results' => $results, 'cached' => false];
    }

    private function containsPersonalData(string $query): bool
    {
        if (str_contains($query, '@')) {
            return true;
        }

        $digitsOnly = preg_replace('/\D+/', '', $query) ?? '';
        if (strlen($digitsOnly) >= 10) {
            return true;
        }

        return false;
    }
}
