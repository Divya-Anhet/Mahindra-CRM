<?php

namespace App\Services\Vahan;

use App\Contracts\VahanLookupGateway;
use App\Models\AuditLog;
use App\Models\QrCode;
use App\Support\LeadIntakeFields;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class VahanLookupService
{
    public function __construct(private readonly VahanLookupGateway $gateway) {}

    public function lookupForQr(string $rawRegistrationNumber, QrCode $qrCode, ?string $ip = null): VahanLookupResult
    {
        $normalized = LeadIntakeFields::normalizeRegistrationNumber($rawRegistrationNumber);
        if ($normalized === null || preg_match('/\A(?:[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}|\d{2}BH\d{4}[A-Z]{1,2})\z/', $normalized) !== 1) {
            return VahanLookupResult::invalidPlate();
        }

        if (! config('udo.vahan.enabled', false) || config('udo.vahan.driver', 'disabled') === 'disabled') {
            return VahanLookupResult::disabled();
        }

        $rateLimit = max(1, (int) config('udo.vahan.rate_per_minute', 30));
        $bucket = 'vahan-lookup:'.hash_hmac('sha256', (string) ($ip ?? 'cli'), (string) config('app.key'));

        if (RateLimiter::tooManyAttempts($bucket, $rateLimit)) {
            $this->audit($qrCode, $ip, VahanLookupResult::STATUS_RATE_LIMITED, []);

            return VahanLookupResult::rateLimited();
        }
        RateLimiter::hit($bucket, 60);

        $timeout = max(1, min(15, (int) config('udo.vahan.timeout_seconds', 5)));

        try {
            $result = $this->gateway->lookup($normalized, $timeout);
        } catch (Throwable) {
            $this->audit($qrCode, $ip, VahanLookupResult::STATUS_UNAVAILABLE, []);

            return VahanLookupResult::unavailable();
        }

        $sanitized = $result->status === VahanLookupResult::STATUS_FOUND
            ? $this->sanitizeFields($result->vehicleFields)
            : [];

        $finalResult = $result->status === VahanLookupResult::STATUS_FOUND && $sanitized !== []
            ? VahanLookupResult::found($sanitized)
            : ($result->status === VahanLookupResult::STATUS_FOUND ? VahanLookupResult::notFound() : $result);

        $this->audit($qrCode, $ip, $finalResult->status, array_keys($sanitized));

        return $finalResult;
    }

    /**
     * Restrict provider-returned fields strictly to documented vehicle attributes.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, int|string>
     */
    private function sanitizeFields(array $raw): array
    {
        $clean = [];

        if (isset($raw['brand']) && is_string($raw['brand'])) {
            $brand = mb_substr(trim($raw['brand']), 0, 100);
            if ($brand !== '') {
                $clean['brand'] = $brand;
            }
        }

        if (isset($raw['fuel_type']) && is_string($raw['fuel_type'])
            && array_key_exists($raw['fuel_type'], LeadIntakeFields::OPTIONS['fuel_type'])) {
            $clean['fuel_type'] = $raw['fuel_type'];
        }

        if (isset($raw['usage']) && is_string($raw['usage'])
            && array_key_exists($raw['usage'], LeadIntakeFields::OPTIONS['usage'])) {
            $clean['usage'] = $raw['usage'];
        }

        if (isset($raw['vehicle_age']) && is_numeric($raw['vehicle_age'])) {
            $age = (int) $raw['vehicle_age'];
            if ($age >= 0 && $age <= 50) {
                $clean['vehicle_age'] = $age;
            }
        }

        return $clean;
    }

    /**
     * Record lookup telemetry without persisting credentials or full plate numbers.
     *
     * @param  list<string>  $populatedFields
     */
    private function audit(QrCode $qrCode, ?string $ip, string $status, array $populatedFields): void
    {
        AuditLog::record(null, $qrCode, null, [
            'status' => $status,
            'populated_fields' => $populatedFields,
        ], $ip, action: 'vahan.lookup');
    }
}
