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

    public function lookupForQr(string $rawRegistrationNumber, QrCode $qrCode, ?string $ip = null, bool $consent = false): VahanLookupResult
    {
        $normalized = LeadIntakeFields::normalizeRegistrationNumber($rawRegistrationNumber);
        if ($normalized === null || preg_match('/\A(?:[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}|\d{2}BH\d{4}[A-Z]{1,2})\z/', $normalized) !== 1) {
            return VahanLookupResult::invalidPlate();
        }

        if (! config('udo.vahan.enabled', false) || config('udo.vahan.driver', 'disabled') === 'disabled') {
            return VahanLookupResult::disabled();
        }
        if (! $consent) {
            return new VahanLookupResult(VahanLookupResult::STATUS_CONSENT_REQUIRED);
        }
        if ($this->gateway instanceof StampMitraSandboxLookupGateway && ! $this->gateway->allowsRegistration($normalized)) {
            return VahanLookupResult::disabled();
        }

        $rateLimit = max(1, (int) config('udo.vahan.rate_per_minute', 30));
        $bucket = 'vahan-lookup:'.hash_hmac('sha256', (string) ($ip ?? 'cli'), (string) config('app.key'));

        if (RateLimiter::hit($bucket, 60) > $rateLimit
            || RateLimiter::hit('vahan-lookup:global', 60) > max(1, (int) config('udo.vahan.global_rate_per_minute', 60))) {
            $this->audit($qrCode, $ip, VahanLookupResult::STATUS_RATE_LIMITED, []);

            return VahanLookupResult::rateLimited();
        }
        $timeout = max(1, min(15, (int) config('udo.vahan.timeout_seconds', 5)));

        AuditLog::record(null, $qrCode, null, [
            'provider' => config('udo.vahan.driver'),
            'lookup_consent' => true,
            'notice_version' => 'vehicle-details-lookup-v1',
        ], $ip, action: 'vahan.lookup_requested');

        try {
            $result = $this->gateway->lookup($normalized, $timeout);
        } catch (Throwable) {
            $this->audit($qrCode, $ip, VahanLookupResult::STATUS_UNAVAILABLE, []);

            return VahanLookupResult::unavailable();
        }

        $found = in_array($result->status, [VahanLookupResult::STATUS_FOUND, VahanLookupResult::STATUS_SANDBOX_FOUND], true);
        $sanitized = $found
            ? $this->sanitizeFields($result->vehicleFields)
            : [];

        $finalResult = $found && $sanitized === []
            ? VahanLookupResult::notFound()
            : new VahanLookupResult($result->status, $sanitized);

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
            'provider' => config('udo.vahan.driver'),
            'lookup_consent' => true,
            'notice_version' => 'vehicle-details-lookup-v1',
            'populated_fields' => $populatedFields,
        ], $ip, action: 'vahan.lookup');
    }
}
