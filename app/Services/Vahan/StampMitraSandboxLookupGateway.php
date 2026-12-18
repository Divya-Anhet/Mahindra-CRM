<?php

namespace App\Services\Vahan;

use App\Contracts\VahanLookupGateway;
use App\Support\LeadIntakeFields;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class StampMitraSandboxLookupGateway implements VahanLookupGateway
{
    private const URL = 'https://api-b2b.stampmitra.in/v1/verify/rc';

    private const COOLDOWN_KEY = 'vahan:stampmitra:provider-cooldown';

    private const DOCUMENTED_FIXTURES = [
        'SB00SA0001', 'SB00SA0002', 'SB00SA0004', 'SB00SA0005', 'SB00SA0006', 'SB00SA0007', 'SB00SA0008',
    ];

    public function allowsRegistration(string $registration): bool
    {
        return app()->environment('local', 'testing')
            && in_array($registration, self::DOCUMENTED_FIXTURES, true)
            && in_array($registration, array_map(
                LeadIntakeFields::normalizeRegistrationNumber(...),
                config('udo.vahan.stampmitra.sandbox_registrations', []),
            ), true);
    }

    public function lookup(string $registrationNumber, int $timeoutSeconds): VahanLookupResult
    {
        $registration = LeadIntakeFields::normalizeRegistrationNumber($registrationNumber);
        if ($registration === null || ! preg_match('/\A[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}\z/', $registration)) {
            return VahanLookupResult::invalidPlate();
        }

        if (! $this->allowsRegistration($registration)) {
            return VahanLookupResult::disabled();
        }
        $key = (string) config('udo.vahan.stampmitra.api_key');
        if (! str_starts_with($key, 'sk_test_') || strlen($key) <= strlen('sk_test_')) {
            return new VahanLookupResult(VahanLookupResult::STATUS_AUTHENTICATION_FAILED);
        }
        if (Cache::has(self::COOLDOWN_KEY)) {
            return VahanLookupResult::rateLimited();
        }

        $timeout = max(1, min(15, $timeoutSeconds));
        try {
            $response = Http::asJson()->acceptJson()->withoutRedirecting()->withToken($key)
                ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
                ->timeout($timeout)->connectTimeout(min(2, $timeout))
                ->post(self::URL, ['vehicleNumber' => $registration]);
        } catch (ConnectionException) {
            return VahanLookupResult::unavailable();
        }

        if ($response->status() === 429) {
            $retryAfter = $response->header('Retry-After');
            $delay = ctype_digit($retryAfter ?? '') ? max(1, min(86400, (int) $retryAfter)) : 60;
            Cache::put(self::COOLDOWN_KEY, true, $delay);

            return VahanLookupResult::rateLimited();
        }
        if (in_array($response->status(), [401, 403], true)) {
            return new VahanLookupResult(VahanLookupResult::STATUS_AUTHENTICATION_FAILED);
        }
        if ($response->status() === 400 && $response->json('error.code') === 'BAD_REQUEST') {
            return VahanLookupResult::invalidPlate();
        }
        if (! $response->successful()) {
            return VahanLookupResult::unavailable();
        }

        $data = $response->json();
        if (! is_array($data) || ($data['sandbox'] ?? null) !== true) {
            return VahanLookupResult::unavailable();
        }
        if (($data['registrationStatus'] ?? null) === 'INVALID'
            || ($data['found'] ?? null) === false || ($data['valid'] ?? null) === false) {
            return VahanLookupResult::notFound();
        }
        if (($data['registrationStatus'] ?? null) !== 'VALID'
            || ! is_string($data['regNo'] ?? null)
            || LeadIntakeFields::normalizeRegistrationNumber($data['regNo']) !== $registration) {
            return VahanLookupResult::unavailable();
        }

        $fields = [];
        if (is_string($data['vehicleManufacturerName'] ?? null) && trim($data['vehicleManufacturerName']) !== '') {
            $fields['brand'] = mb_substr(trim($data['vehicleManufacturerName']), 0, 100);
        }
        $class = is_string($data['vehicleClass'] ?? null) ? $data['vehicleClass'] : '';
        $passenger = preg_match('/\bpassengers?\b/i', $class);
        $cargo = preg_match('/\b(?:goods|cargo)\b/i', $class);
        if ($passenger && ! $cargo) {
            $fields['usage'] = 'passenger';
        } elseif ($cargo && ! $passenger) {
            $fields['usage'] = 'cargo';
        }

        // The published RC response has no fuel or manufacturing date. Leave these editable fields manual.
        // Registration date cannot establish actual vehicle age.
        return $fields === []
            ? VahanLookupResult::notFound()
            : new VahanLookupResult(VahanLookupResult::STATUS_SANDBOX_FOUND, $fields);
    }
}
