<?php

namespace App\Services\Vahan;

use App\Contracts\VahanLookupGateway;
use App\Support\LeadIntakeFields;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CashfreeVahanLookupGateway implements VahanLookupGateway
{
    private const SANDBOX_URL = 'https://sandbox.cashfree.com/verification/vehicle-rc';

    private const PRODUCTION_URL = 'https://api.cashfree.com/verification/vehicle-rc';

    private const COOLDOWN_KEY = 'vahan:cashfree:provider-cooldown';

    public function lookup(string $registrationNumber, int $timeoutSeconds): VahanLookupResult
    {
        $registration = LeadIntakeFields::normalizeRegistrationNumber($registrationNumber);
        if ($registration === null || ! preg_match('/\A(?:[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}|\d{2}BH\d{4}[A-Z]{1,2})\z/', $registration)) {
            return VahanLookupResult::invalidPlate();
        }

        $settings = config('udo.vahan.cashfree');
        $environment = $settings['environment'];
        if ($environment === 'sandbox') {
            $testPlates = array_map(LeadIntakeFields::normalizeRegistrationNumber(...), $settings['sandbox_registrations']);
            if (app()->environment('production') || ! in_array($registration, $testPlates, true)) {
                return VahanLookupResult::disabled();
            }
        } elseif ($environment !== 'production' || ! $settings['live_authorized']) {
            return VahanLookupResult::disabled();
        }

        $clientId = (string) $settings['client_id'];
        $clientSecret = (string) $settings['client_secret'];
        if ($clientId === '' || $clientSecret === '') {
            return new VahanLookupResult(VahanLookupResult::STATUS_AUTHENTICATION_FAILED);
        }
        if (Cache::has(self::COOLDOWN_KEY)) {
            return VahanLookupResult::rateLimited();
        }

        $url = $environment === 'sandbox' ? self::SANDBOX_URL : self::PRODUCTION_URL;
        $verificationId = (string) Str::uuid();
        $deadline = microtime(true) + max(1, min(15, $timeoutSeconds));
        $client = Http::asJson()->acceptJson()->withoutRedirecting()
            ->withHeaders(['x-client-id' => $clientId, 'x-client-secret' => $clientSecret]);

        // Do not replay a possibly billable POST. Reconcile an uncertain request by its original ID.
        try {
            $remaining = $deadline - microtime(true);
            $response = $client->timeout($remaining)->connectTimeout(min(2, $remaining))->post($url, [
                'verification_id' => $verificationId,
                'vehicle_number' => $registration,
            ]);
        } catch (ConnectionException) {
            $response = null;
        }
        if ($response === null || $response->serverError() || in_array($response->status(), [408, 409], true)) {
            $remaining = $deadline - microtime(true);
            if ($remaining < 0.25) {
                return VahanLookupResult::unavailable();
            }
            try {
                $response = $client->timeout($remaining)->connectTimeout(min(2, $remaining))
                    ->get($url, ['verification_id' => $verificationId]);
            } catch (ConnectionException) {
                return VahanLookupResult::unavailable();
            }
        }

        return $this->result($response, $registration, $verificationId, $environment);
    }

    private function result(Response $response, string $registration, string $verificationId, string $environment): VahanLookupResult
    {
        if ($response->status() === 429) {
            $retryAfter = $response->header('Retry-After');
            $delay = ctype_digit($retryAfter ?? '') ? max(1, min(900, (int) $retryAfter)) : 60;
            Cache::put(self::COOLDOWN_KEY, true, $delay);

            return VahanLookupResult::rateLimited();
        }
        if (in_array($response->status(), [401, 403], true)) {
            return new VahanLookupResult(VahanLookupResult::STATUS_AUTHENTICATION_FAILED);
        }
        if (! $response->successful()) {
            return VahanLookupResult::unavailable();
        }
        $data = $response->json();
        if (! is_array($data) || ! is_string($data['status'] ?? null)) {
            return VahanLookupResult::unavailable();
        }
        if (isset($data['verification_id']) && $data['verification_id'] !== $verificationId) {
            return VahanLookupResult::unavailable();
        }
        $status = strtoupper($data['status']);
        $message = is_string($data['message'] ?? null) ? strtoupper(trim($data['message'])) : '';
        if ($status === 'INVALID' || ($status === 'SUCCESS' && $message === 'INVALID')) {
            return VahanLookupResult::notFound();
        }
        if (! in_array($status, ['VALID', 'SUCCESS'], true)) {
            return VahanLookupResult::unavailable();
        }
        $returned = $data['reg_no'] ?? $data['vehicle_number'] ?? null;
        if (! is_string($returned) || LeadIntakeFields::normalizeRegistrationNumber($returned) !== $registration) {
            return VahanLookupResult::unavailable();
        }

        // The provider may return owner identity, address and other sensitive fields. Only map CRM vehicle fields.
        $fields = [];
        if (is_string($data['vehicle_manufacturer_name'] ?? null) && trim($data['vehicle_manufacturer_name']) !== '') {
            $fields['brand'] = mb_substr(trim($data['vehicle_manufacturer_name']), 0, 100);
        }
        $fuel = is_string($data['type'] ?? null) ? strtoupper(trim($data['type'])) : '';
        $mappedFuel = match ($fuel) {
            'PETROL/CNG', 'PETROL+CNG', 'PETROL + CNG', 'CNG/PETROL', 'PETROL AND CNG' => 'petrol_cng',
            'DIESEL' => 'diesel',
            'LPG' => 'lpg',
            'ELECTRIC', 'ELECTRIC(BOV)', 'ELECTRIC (BOV)', 'EV' => 'ev',
            default => null,
        };
        if ($mappedFuel !== null) {
            $fields['fuel_type'] = $mappedFuel;
        }
        $class = is_string($data['class'] ?? null) ? $data['class'] : '';
        $passenger = preg_match('/\bpassengers?\b/i', $class);
        $cargo = preg_match('/\b(?:goods|cargo)\b/i', $class);
        if ($passenger && ! $cargo) {
            $fields['usage'] = 'passenger';
        } elseif ($cargo && ! $passenger) {
            $fields['usage'] = 'cargo';
        }
        $age = $this->vehicleAge($data['vehicle_manufacturing_month_year'] ?? null);
        if ($age !== null) {
            $fields['vehicle_age'] = $age;
        }

        if ($fields === []) {
            return VahanLookupResult::notFound();
        }

        return new VahanLookupResult($environment === 'sandbox' ? VahanLookupResult::STATUS_SANDBOX_FOUND : VahanLookupResult::STATUS_FOUND, $fields);
    }

    private function vehicleAge(mixed $manufactured): ?int
    {
        if (! is_string($manufactured)) {
            return null;
        }
        if (preg_match('/\A(\d{1,2})[\/-](\d{4})\z/', trim($manufactured), $match)) {
            [, $month, $year] = $match;
        } elseif (preg_match('/\A(\d{4})[\/-](\d{1,2})\z/', trim($manufactured), $match)) {
            [, $year, $month] = $match;
        } else {
            return null;
        }
        if (! checkdate((int) $month, 1, (int) $year)) {
            return null;
        }
        $now = CarbonImmutable::now('Asia/Kolkata');
        $months = ($now->year - (int) $year) * 12 + $now->month - (int) $month;
        if ($months < 0 || $months >= 612) {
            return null;
        }

        return intdiv($months, 12);
    }
}
